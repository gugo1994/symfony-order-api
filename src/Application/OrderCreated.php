<?php

declare(strict_types=1);

namespace App\Application;

final readonly class OrderCreated
{
    public function __construct(public int $orderId)
    {
    }
}
