<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Domain\Enum\OrderStatus;
use App\Domain\Exception\IdempotencyConflict;
use App\Domain\ValueObject\Money;
use App\Domain\ValueObject\OrderRequestIdentity;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'orders')]
#[ORM\UniqueConstraint(name: 'uniq_orders_idempotency_key', columns: ['idempotency_key'])]
final class Order
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $id;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => \SortDirection::Ascending])]
    private Collection $items;

    #[ORM\Embedded]
    public readonly Money $total;

    #[ORM\Column(length: 16)]
    public readonly OrderStatus $status;

    #[ORM\Column(length: OrderRequestIdentity::MAX_KEY_LENGTH, nullable: true)]
    private ?string $idempotencyKey = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $requestHash = null;

    #[ORM\Column]
    public readonly \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public readonly Customer $customer,
        OrderItem ...$items,
    ) {
        if ([] === $items) {
            throw new \InvalidArgumentException('An order requires at least one item.');
        }

        $total = Money::fromDecimal('0');
        $lines = [];
        foreach ($items as $item) {
            $key = spl_object_id($item);
            if (isset($item->order) || isset($lines[$key])) {
                throw new \LogicException('Each order line must be a new item.');
            }

            $lines[$key] = $item;
            $total = $total->add($item->subtotal());
        }

        $this->total = $total;
        $this->createdAt = new \DateTimeImmutable(timezone: new \DateTimeZone('UTC'));
        $this->status = OrderStatus::Created;
        $this->items = new ArrayCollection(array_values($lines));
        foreach ($this->items as $position => $item) {
            $item->attachTo($this, $position);
        }
    }

    public function recordRequest(OrderRequestIdentity $request): void
    {
        if (isset($this->id) || null !== $this->idempotencyKey) {
            throw new \LogicException('The request identity can only be set once before persistence.');
        }

        $this->idempotencyKey = $request->key;
        $this->requestHash = $request->hash;
    }

    public function assertSameRequest(OrderRequestIdentity $request): void
    {
        if ($this->idempotencyKey !== $request->key || $this->requestHash !== $request->hash) {
            throw new IdempotencyConflict();
        }
    }

    public function itemAt(int $position): ?OrderItem
    {
        return $this->items->get($position);
    }

    /** @return list<OrderItem> */
    public function items(): array
    {
        return $this->items->getValues();
    }
}
