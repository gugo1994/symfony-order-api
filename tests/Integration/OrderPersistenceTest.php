<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Contract\OrderRepositoryInterface;
use App\Application\NotificationService;
use App\Application\OrderService;
use App\Domain\Entity\Customer;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

final class OrderPersistenceTest extends DatabaseTestCase
{
    public function testOuterTransactionCannotCausePrematureNotification(): void
    {
        $service = self::getContainer()->get(OrderService::class);
        $probe = self::getContainer()->get(CommitProbe::class);
        $this->db->beginTransaction();
        try {
            $service->create(new Customer('john@example.com', 'John'), [
                new OrderItem('A', 1, Money::fromDecimal('1')),
            ]);
            self::fail('Order creation must reject an existing transaction.');
        } catch (\LogicException $error) {
            self::assertSame('Order creation must own the transaction.', $error->getMessage());
            self::assertTrue($this->db->isTransactionActive());
            $this->assertEmptyDatabase();
            self::assertSame(0, $probe->calls);
        } finally {
            $this->db->rollBack();
        }
    }

    public function testCustomerIdentityIsNormalizedAndUniqueInPostgreSql(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $customer = new Customer('  ALEX@Example.com ', ' Alex Rivera ');
        $manager->persist($customer);
        $manager->flush();
        $manager->clear();

        $stored = $manager->find(Customer::class, $customer->id);
        self::assertNotNull($stored);
        self::assertSame('alex@example.com', $stored->email);
        self::assertSame('Alex Rivera', $stored->name);
        self::assertSame('UTC', $stored->createdAt->getTimezone()->getName());
        self::assertSame($customer->createdAt->getTimestamp(), $stored->createdAt->getTimestamp());

        $manager->persist(new Customer(' ALEX@example.com ', 'Another Name'));

        $this->expectException(UniqueConstraintViolationException::class);
        $manager->flush();
    }

    public function testLazyHandlerResolutionAndLoggingFailuresPreserveTheCreatedResponse(): void
    {
        $probe = self::getContainer()->get(CommitProbe::class);
        $handlers = (static function () use ($probe): \Generator {
            yield $probe;
            throw new \RuntimeException('Handler initialization failed');
        })();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->willThrowException(new \RuntimeException('Logger unavailable'));
        self::getContainer()->set(NotificationService::class, new NotificationService($handlers, $logger));

        $response = $this->post();
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', '/api/orders/1');
        self::assertSame('{"id":1,"total":46,"status":"created"}', $response->getContent());
        self::assertSame(2, $probe->visibleItems);
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM orders'));
    }

    public function testCommittedOrderIsVisibleToAFailingHandlerOnAnotherConnection(): void
    {
        $probe = self::getContainer()->get(CommitProbe::class);
        $probe->simulateFailure = true;
        $this->post();
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $probe->calls);
        self::assertNotSame($this->db->fetchOne('SELECT pg_backend_pid()'), $probe->observer->fetchOne('SELECT pg_backend_pid()'));
        self::assertSame(2, $probe->visibleItems);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $id = $this->db->fetchOne('SELECT id FROM orders');
        self::assertIsInt($id);
        $order = self::getContainer()->get(OrderRepositoryInterface::class)->findWithDetails($id);
        self::assertNotNull($order);
        self::assertSame('john@example.com', $order->customer->email);
        self::assertCount(2, $order->items());
        self::assertSame($order, $order->items()[0]->order);
        self::assertSame(1500, $order->items()[1]->subtotal()->cents);
    }

    public function testEquivalentReplayReturnsTheOriginalResponseWithoutWritesOrNotifications(): void
    {
        $this->client->disableReboot();
        $probe = self::getContainer()->get(CommitProbe::class);
        $created = $this->post(key: 'order-123');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $probe->calls);
        self::assertSame(2, $probe->visibleItems);
        self::assertSame('/api/orders/1', $created->headers->get('Location'));
        $hash = $this->db->fetchOne("SELECT request_hash FROM orders WHERE idempotency_key = 'order-123'");
        self::assertIsString($hash);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $replay = $this->post(<<<'JSON'
            {
                "items": [
                    {"price":15.5,"quantity":2,"productCode":" BOOK-001 "},
                    {"quantity":3,"productCode":"PEN-\u0030\u00301","price":5}
                ],
                "customer": {"name":" John Doe ","email":" JOHN@EXAMPLE.COM "}
            }
            JSON, key: 'order-123');
        self::assertResponseStatusCodeSame(201);
        self::assertSame($created->getContent(), $replay->getContent());
        self::assertSame($created->headers->get('Location'), $replay->headers->get('Location'));
        self::assertSame($probe, self::getContainer()->get(CommitProbe::class));
        self::assertSame(1, $probe->calls);
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM customers'));
        self::assertSame(1, $this->db->fetchOne('SELECT last_value FROM customers_id_seq'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM orders'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM order_items'));
    }

    public function testPostgreSqlEnforcesKeyUniquenessEvenForDirectInserts(): void
    {
        $this->post(key: 'unique');
        self::assertResponseStatusCodeSame(201);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO orders (customer_id, status, total_cents, created_at, idempotency_key, request_hash)
            SELECT customer_id, status, total_cents, created_at, idempotency_key, request_hash FROM orders
            SQL);
    }

    public function testUnrelatedUniqueViolationRollsBackAndAllowsRetryWithTheSameKey(): void
    {
        $probe = self::getContainer()->get(CommitProbe::class);
        $this->db->executeStatement('ALTER TABLE order_items ADD CONSTRAINT test_one_item UNIQUE (order_id)');
        try {
            $this->post(key: 'retry');
            self::assertResponseStatusCodeSame(500);
            self::assertSame(2, $this->db->fetchOne('SELECT last_value FROM order_items_id_seq'));
            $this->assertEmptyDatabase();
            self::assertSame(0, $probe->calls);
        } finally {
            $this->db->executeStatement('ALTER TABLE order_items DROP CONSTRAINT test_one_item');
        }

        $this->post(key: 'retry');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['retry'], $this->db->fetchFirstColumn('SELECT idempotency_key FROM orders'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM order_items'));
        self::assertSame(1, self::getContainer()->get(CommitProbe::class)->calls);
    }

    /** @return iterable<string, array{bool}> */
    public static function customerStates(): iterable
    {
        yield 'new customer' => [false];
        yield 'existing customer' => [true];
    }

    #[DataProvider('customerStates')]
    public function testSecondItemWriteFailureRollsBackTheWholeOrder(bool $existing): void
    {
        if ($existing) {
            $manager = self::getContainer()->get(EntityManagerInterface::class);
            $manager->persist(new Customer('john@example.com', 'Original Name'));
            $manager->flush();
            $manager->clear();
        }

        $probe = self::getContainer()->get(CommitProbe::class);
        $before = $this->db->fetchAllAssociative('SELECT * FROM customers');
        $this->db->executeStatement("ALTER TABLE order_items ADD CONSTRAINT test_reject_pen CHECK (product_code <> 'PEN-001')");
        try {
            $response = $this->post();
            self::assertResponseStatusCodeSame(500);
            self::assertJsonStringEqualsJsonString(
                '{"type":"about:blank","title":"Internal Server Error","status":500}',
                (string) $response->getContent(),
            );
            // PostgreSQL sequences are not rolled back. Both item INSERTs were attempted.
            self::assertSame(2, $this->db->fetchOne('SELECT last_value FROM order_items_id_seq'));
            self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM customers'));
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM orders'));
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM order_items'));
            self::assertSame(0, $probe->calls);
        } finally {
            $this->db->executeStatement('ALTER TABLE order_items DROP CONSTRAINT test_reject_pen');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function overflowingItems(): iterable
    {
        yield 'multiplication' => ['[{"productCode":"A","quantity":2,"price":46116860184273879.04}]'];
        yield 'addition' => [<<<'JSON'
            [
                {"productCode":"A","quantity":1,"price":92233720368547758.07},
                {"productCode":"B","quantity":1,"price":0.01}
            ]
            JSON];
    }

    #[DataProvider('overflowingItems')]
    public function testOverflowAfterCustomerInsertRollsBackAndNeverNotifies(string $items): void
    {
        $probe = self::getContainer()->get(CommitProbe::class);
        $response = $this->post('{"customer":{"email":"john@example.com","name":"John Doe"},"items":'.$items.'}');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('"field":"items"', (string) $response->getContent());
        self::assertTrue($this->db->fetchOne('SELECT is_called FROM customers_id_seq'));
        $this->assertEmptyDatabase();
        self::assertSame(0, $probe->calls);
    }
}
