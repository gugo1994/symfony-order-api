<?php

declare(strict_types=1);

namespace App\Presentation\Http\EventSubscriber;

use App\Domain\Exception\IdempotencyConflict;
use App\Domain\Exception\MoneyOverflow;
use App\Presentation\Http\Exception\ValidationProblem;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ProblemSubscriber implements EventSubscriberInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 10]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof MoneyOverflow) {
            $error = ValidationProblem::at('items', 'The order total exceeds the supported range in cents.');
        } elseif ($error instanceof IdempotencyConflict) {
            $error = new ConflictHttpException();
        }

        $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500;
        $headers = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];
        if ($status >= 500) {
            $request = $event->getRequest();
            $previous = $error->getPrevious();
            // Exception messages and traces can include SQL parameters and customer data.
            $this->logger->error(
                'Order API request failed (status={status} route={route} request_id={request_id}) {error} at {file}:{line} cause={cause}',
                [
                    'status' => $status,
                    'route' => $request->attributes->get('_route', '-'),
                    'request_id' => $this->requestId($request) ?? '-',
                    'error' => get_debug_type($error),
                    'file' => basename($error->getFile()),
                    'line' => $error->getLine(),
                    'cause' => null === $previous ? '-' : get_debug_type($previous),
                ],
            );
        }

        $problem = ['type' => 'about:blank', 'title' => Response::$statusTexts[$status], 'status' => $status];
        if ($error instanceof ValidationProblem) {
            $problem['errors'] = $error->errors;
        }

        $event->setResponse(new JsonResponse($problem, $status, ['Content-Type' => 'application/problem+json'] + $headers));
    }

    private function requestId(Request $request): ?string
    {
        $candidates = [
            $request->attributes->get('request_id'),
            $request->attributes->get('correlation_id'),
            $request->headers->get('X-Request-ID'),
            $request->headers->get('X-Correlation-ID'),
        ];
        foreach ($candidates as $id) {
            if (is_string($id) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $id)) {
                return $id;
            }
        }

        return null;
    }
}
