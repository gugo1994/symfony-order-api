<?php

declare(strict_types=1);

namespace App\Presentation\Http\Controller;

use App\Application\Contract\OrderRepositoryInterface;
use App\Application\OrderService;
use App\Presentation\Http\DTO\Request\CreateOrderRequest;
use App\Presentation\Http\DTO\Response\OrderResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Route('/api/orders')]
final readonly class OrderController
{
    public function __construct(
        private OrderService $orderService,
        private OrderRepositoryInterface $orders,
        private UrlGeneratorInterface $urls,
    ) {
    }

    #[Route('', name: 'order_create', methods: ['POST'])]
    public function create(CreateOrderRequest $request): JsonResponse
    {
        $order = $this->orderService->create($request->toCustomer(), $request->orderItems(), $request->idempotencyKey);

        return JsonResponse::fromJsonString(OrderResponse::summary($order), Response::HTTP_CREATED, [
            'Location' => $this->urls->generate('order_details', ['id' => $order->id]),
        ]);
    }

    #[Route('/{id}', name: 'order_details', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function details(int $id): JsonResponse
    {
        $order = $this->orders->findWithDetails($id) ?? throw new NotFoundHttpException();

        return JsonResponse::fromJsonString(OrderResponse::details($order));
    }
}
