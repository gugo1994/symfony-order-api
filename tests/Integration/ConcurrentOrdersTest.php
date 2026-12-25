<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\DatabaseTestCase;
use Symfony\Component\Process\Process;

final class ConcurrentOrdersTest extends DatabaseTestCase
{
    public function testOverlappingRequestsForOneNewEmailCreateTwoIndependentOrders(): void
    {
        [$first, $second] = $this->overlap(str_replace('john@example.com', ' JOHN@EXAMPLE.COM ', self::EXAMPLE));
        self::assertSame(201, $first['status']);
        self::assertSame(201, $second['status']);
        self::assertNotSame($first['location'], $second['location']);
        self::assertSame(['john@example.com'], $this->db->fetchFirstColumn('SELECT email FROM customers'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(DISTINCT customer_id) FROM orders'));
        self::assertSame([4600, 4600], $this->db->fetchFirstColumn('SELECT total_cents FROM orders'));
        self::assertSame([2, 2], $this->db->fetchFirstColumn('SELECT count(*) FROM order_items GROUP BY order_id'));
    }

    public function testConcurrentReplaysCreateOneOrderAndNotifyOnce(): void
    {
        [$first, $second] = $this->overlap(self::EXAMPLE, 'same-key');

        self::assertSame(201, $first['status']);
        self::assertSame(201, $second['status']);
        self::assertSame('/api/orders/1', $first['location']);
        self::assertSame($first['location'], $second['location']);
        self::assertSame($first['body'], $second['body']);
        self::assertEqualsCanonicalizing([0, 1], [$first['notifications'], $second['notifications']]);
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM customers'));
        self::assertSame(['same-key'], $this->db->fetchFirstColumn('SELECT idempotency_key FROM orders'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM order_items'));
    }

    public function testConcurrentDifferentCustomersWithTheSameKeyHaveOneWinner(): void
    {
        $other = str_replace('john@example.com', 'other@example.com', self::EXAMPLE);
        [$first, $second] = $this->overlap($other, 'shared-key');
        [$winner, $loser] = 201 === $first['status'] ? [$first, $second] : [$second, $first];

        self::assertSame(201, $winner['status']);
        self::assertSame(1, $winner['notifications']);
        self::assertSame(409, $loser['status']);
        self::assertNull($loser['location']);
        self::assertSame(0, $loser['notifications']);
        $email = 201 === $first['status'] ? 'john@example.com' : 'other@example.com';
        self::assertSame([$email], $this->db->fetchFirstColumn('SELECT email FROM customers'));
        self::assertSame(['shared-key'], $this->db->fetchFirstColumn('SELECT idempotency_key FROM orders'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM order_items'));
    }

    /** @return array{array<array-key, mixed>, array<array-key, mixed>} */
    private function overlap(string $other, ?string $key = null): array
    {
        $command = [PHP_BINARY, __DIR__.'/submit-order.php'];
        if (null !== $key) {
            $command[] = $key;
        }
        $first = new Process($command);
        $second = new Process($command);
        $first->setInput(self::EXAMPLE);
        $second->setInput($other);

        $this->db->beginTransaction();
        try {
            // Hold the first request after customer insertion, before its order can commit.
            $this->db->executeStatement('LOCK TABLE orders IN SHARE MODE');
            $first->start();
            $second->start();

            $this->waitForLockChain(null === $key ? 'transactionid' : 'advisory');
        } finally {
            $this->db->rollBack();
        }

        return [$this->readResponse($first), $this->readResponse($second)];
    }

    /** @return array<array-key, mixed> */
    private function readResponse(Process $process): array
    {
        self::assertSame(0, $process->wait(), $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    private function waitForLockChain(string $lockType): void
    {
        $deadline = microtime(true) + 10;
        do {
            $blocked = $this->db->fetchOne(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM pg_locks winner, pg_locks contender
                    WHERE NOT winner.granted AND NOT contender.granted
                      AND pg_backend_pid() = ANY(pg_blocking_pids(winner.pid))
                      AND winner.pid = ANY(pg_blocking_pids(contender.pid))
                      AND contender.locktype = ?
                )
                SQL, [$lockType]);
            if ($blocked) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        self::fail("PostgreSQL never observed the second request waiting for the $lockType lock.");
    }
}
