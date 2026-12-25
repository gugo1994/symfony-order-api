<?php

declare(strict_types=1);

namespace App\Presentation\Http\DTO\Request;

use App\Domain\Entity\Customer;
use App\Domain\Entity\OrderItem;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateOrderRequest
{
    /** @param list<OrderItemRequest> $items */
    public function __construct(
        #[Assert\Valid]
        public CustomerRequest $customer,
        #[Assert\Count(min: 1)]
        #[Assert\Valid]
        public array $items,
        public ?string $idempotencyKey = null,
    ) {
    }

    public function toCustomer(): Customer
    {
        return new Customer($this->customer->email, $this->customer->name);
    }

    /** @return iterable<OrderItem> */
    public function orderItems(): iterable
    {
        foreach ($this->items as $item) {
            yield new OrderItem($item->productCode, $item->quantity, $item->price);
        }
    }
}
