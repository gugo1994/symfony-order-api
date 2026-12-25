<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Domain\ValueObject\Money;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'order_items')]
final class OrderItem
{
    public const int MAX_QUANTITY = 2_147_483_647; // PostgreSQL INTEGER

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $id;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false)]
    public private(set) Order $order;

    #[ORM\Column(type: Types::TEXT)]
    public readonly string $productCode;

    public function __construct(
        string $productCode,
        #[ORM\Column]
        public readonly int $quantity,
        #[ORM\Embedded]
        public readonly Money $unitPrice,
    ) {
        $this->productCode = mb_trim($productCode);
        if ('' === $this->productCode) {
            throw new \InvalidArgumentException('Product code cannot be blank.');
        }
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new \InvalidArgumentException('Invalid quantity.');
        }
    }

    public function attachTo(Order $order, int $position): void
    {
        if (isset($this->order) || $order->itemAt($position) !== $this) {
            throw new \LogicException('An item must belong to exactly one order.');
        }

        $this->order = $order;
    }

    public function subtotal(): Money
    {
        return $this->unitPrice->multiply($this->quantity);
    }
}
