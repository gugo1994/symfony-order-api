<?php

declare(strict_types=1);

namespace App\Domain\ValueObject;

use App\Domain\Entity\Customer;
use App\Domain\Entity\OrderItem;

final readonly class OrderRequestIdentity
{
    public const int MAX_KEY_LENGTH = 255;

    public string $hash;

    /** @param list<OrderItem> $items */
    public function __construct(public string $key, Customer $customer, array $items)
    {
        $lines = array_map(
            static fn (OrderItem $item): array => [$item->productCode, $item->quantity, $item->unitPrice->cents],
            $items,
        );

        $this->hash = hash('sha256', json_encode([$customer->email, $customer->name, $lines], JSON_THROW_ON_ERROR));
    }
}
