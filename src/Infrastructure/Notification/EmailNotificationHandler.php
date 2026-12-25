<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification;

use App\Application\Contract\NotificationHandlerInterface;
use App\Application\OrderCreated;
use Psr\Log\LoggerInterface;

final readonly class EmailNotificationHandler implements NotificationHandlerInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(OrderCreated $event): void
    {
        $this->logger->info('Simulated email confirmation for order {orderId}.', ['orderId' => $event->orderId]);
    }
}
