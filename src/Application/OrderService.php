<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Contract\CustomerRepositoryInterface;
use App\Application\Contract\OrderRepositoryInterface;
use App\Application\Contract\TransactionManagerInterface;
use App\Domain\Entity\Customer;
use App\Domain\Entity\Order;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\OrderRequestIdentity;

final readonly class OrderService
{
    public function __construct(
        private TransactionManagerInterface $transactions,
        private CustomerRepositoryInterface $customers,
        private OrderRepositoryInterface $orders,
        private NotificationService $notifications,
    ) {
    }

    /** @param iterable<OrderItem> $items */
    public function create(Customer $candidate, iterable $items, ?string $idempotencyKey = null): Order
    {
        [$order, $created] = $this->transactions->run(function () use ($candidate, $items, $idempotencyKey): array {
            $identity = null;
            if (null !== $idempotencyKey) {
                $items = iterator_to_array($items, false);
                $identity = new OrderRequestIdentity($idempotencyKey, $candidate, $items);
                $existing = $this->orders->lockAndFindByIdempotencyKey($idempotencyKey);
                if (null !== $existing) {
                    $existing->assertSameRequest($identity);

                    return [$existing, false];
                }
            }

            $customer = $this->customers->getOrCreate($candidate);
            $order = new Order($customer, ...$items);
            if (null !== $identity) {
                $order->recordRequest($identity);
            }
            $this->orders->add($order);

            return [$order, true];
        });

        if ($created) {
            $this->notifications->notify(new OrderCreated($order->id));
        }

        return $order;
    }
}
