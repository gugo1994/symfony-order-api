<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Domain\Entity\Order;

interface OrderRepositoryInterface
{
    public function add(Order $order): void;

    /** Serialize callers for this key until the transaction ends, even when no order exists. */
    public function lockAndFindByIdempotencyKey(string $key): ?Order;

    public function findWithDetails(int $id): ?Order;
}
