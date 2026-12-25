<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Contract\NotificationHandlerInterface;
use App\Application\OrderCreated;
use Doctrine\DBAL\Connection;

final class CommitProbe implements NotificationHandlerInterface
{
    public int $calls = 0;
    public int $visibleItems = 0;
    public bool $simulateFailure = false;

    public function __construct(public readonly Connection $observer)
    {
    }

    public function handle(OrderCreated $event): void
    {
        ++$this->calls;
        $count = $this->observer->fetchOne('SELECT count(*) FROM order_items WHERE order_id = ?', [$event->orderId]);
        if (!is_int($count)) {
            throw new \UnexpectedValueException('Expected a PostgreSQL count.');
        }
        $this->visibleItems = $count;

        if ($this->simulateFailure) {
            throw new \RuntimeException('Simulated notification provider failure.');
        }
    }
}
