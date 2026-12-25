<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\Contract\NotificationHandlerInterface;
use App\Application\NotificationService;
use App\Application\OrderCreated;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class NotificationServiceTest extends TestCase
{
    public function testLoggerFailureDoesNotPreventLaterHandlersFromRunning(): void
    {
        $event = new OrderCreated(123);
        $first = $this->createMock(NotificationHandlerInterface::class);
        $first->expects(self::once())->method('handle')->willThrowException(new \RuntimeException());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->willThrowException(new \Error('Logger unavailable'));
        $last = $this->createMock(NotificationHandlerInterface::class);
        $last->expects(self::once())->method('handle')->with($event);

        (new NotificationService([$first, $last], $logger))->notify($event);
    }

    public function testAFailedHandlerIsLoggedAndSubsequentHandlersStillReceiveTheEvent(): void
    {
        $event = new OrderCreated(123);
        $first = $this->createMock(NotificationHandlerInterface::class);
        $first->expects(self::once())->method('handle')->with($event)
            ->willThrowException(new \RuntimeException('Sensitive provider information'));
        $second = $this->createMock(NotificationHandlerInterface::class);
        $second->expects(self::once())->method('handle')->with($event);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::logicalNot(self::stringContains('Sensitive')),
            ['orderId' => 123, 'handler' => $first::class, 'error' => \RuntimeException::class],
        );

        (new NotificationService([$first, $second], $logger))->notify($event);
    }
}
