<?php

declare(strict_types=1);

namespace App\Presentation\Http\DTO\Request;

use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class OrderItemRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $productCode,
        #[Assert\Range(min: 1, max: OrderItem::MAX_QUANTITY)]
        public int $quantity,
        public Money $price,
    ) {
    }
}
