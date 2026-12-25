<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Contract\NotificationHandlerInterface;
use Psr\Log\LoggerInterface;

final readonly class NotificationService
{
    /** @param iterable<NotificationHandlerInterface> $handlers */
    public function __construct(
        private iterable $handlers,
        private LoggerInterface $logger,
    ) {
    }

    public function notify(OrderCreated $event): void
    {
        try {
            foreach ($this->handlers as $handler) {
                try {
                    $handler->handle($event);
                } catch (\Throwable $error) {
                    $this->logFailure($event, $handler::class, $error);
                }
            }
        } catch (\Throwable $error) {
            // A tagged iterator can fail while resolving the next handler.
            $this->logFailure($event, 'handler resolution', $error);
        }
    }

    private function logFailure(OrderCreated $event, string $handler, \Throwable $error): void
    {
        try {
            $this->logger->error('Order {orderId} notification failed in {handler} ({error}).', [
                'orderId' => $event->orderId,
                'handler' => $handler,
                'error' => $error::class,
            ]);
        } catch (\Throwable) {
            // Logging is best effort after commit. Continue with the remaining handlers.
        }
    }
}
