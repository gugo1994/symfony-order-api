<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Presentation\Http\EventSubscriber\ProblemSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ProblemSubscriberTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?string, string}> */
    public static function requestIds(): iterable
    {
        yield 'application ID takes precedence' => ['internal-1', 'client-2', null, 'internal-1'];
        yield 'request header' => [null, 'req-123', 'other', 'req-123'];
        yield 'correlation header' => [null, null, 'corr-456', 'corr-456'];
        yield 'ignore injected log line' => [null, "req\r\nsensitive", 'safe-id', 'safe-id'];
        yield 'ignore oversized and invalid IDs' => [null, str_repeat('a', 129), 'sensitive@example.com', '-'];
        yield 'missing ID' => [null, null, null, '-'];
    }

    #[DataProvider('requestIds')]
    public function testServerErrorLogsOnlySafeDiagnosticsAndKeepsThePublicResponseGeneric(
        ?string $attribute,
        ?string $requestId,
        ?string $correlationId,
        string $expectedId,
    ): void {
        $request = Request::create('/api/orders?token=sensitive', 'POST', content: '{"email":"sensitive@example.com"}');
        $request->attributes->set('_route', 'order_create');
        $request->attributes->set('request_id', $attribute);
        $request->headers->set('X-Request-ID', $requestId);
        $request->headers->set('X-Correlation-ID', $correlationId);
        $request->headers->set('Authorization', 'Bearer sensitive');
        $request->headers->set('Idempotency-Key', 'sensitive');
        $error = new \RuntimeException('sensitive SQL parameters', 0, new \PDOException('sensitive credentials'));
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $error);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::logicalAnd(self::stringContains('{request_id}'), self::logicalNot(self::stringContains('sensitive'))),
            [
                'status' => 500,
                'route' => 'order_create',
                'request_id' => $expectedId,
                'error' => \RuntimeException::class,
                'file' => basename(__FILE__),
                'line' => $error->getLine(),
                'cause' => \PDOException::class,
            ],
        );
        (new ProblemSubscriber($logger))->onException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('{"type":"about:blank","title":"Internal Server Error","status":500}', $response->getContent());
    }

    public function testClientErrorsAreNotLoggedAsServerFailures(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new BadRequestHttpException());

        (new ProblemSubscriber($logger))->onException($event);

        self::assertSame(400, $event->getResponse()?->getStatusCode());
    }
}
