<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Entity\Customer;
use App\Domain\Entity\Order;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    public function testTotalComesFromHistoricalUnitPricesAndQuantities(): void
    {
        $book = new OrderItem(' BOOK-001 ', 2, Money::fromDecimal('15.50'));
        $pen = new OrderItem('PEN-001', 3, Money::fromDecimal('5.00'));
        $order = new Order(new Customer('john@example.com', 'John'), $book, $pen);

        self::assertSame('BOOK-001', $book->productCode);
        self::assertSame(3100, $book->subtotal()->cents);
        self::assertSame($order, $pen->order);
        self::assertSame(4600, $order->total->cents);
    }

    /** @return iterable<array{string, int}> */
    public static function invalidItems(): iterable
    {
        yield 'zero quantity' => ['A', 0];
        yield 'negative quantity' => ['A', -1];
        yield 'outside PostgreSQL integer range' => ['A', 2_147_483_648];
        yield 'empty code' => ['  ', 1];
    }

    #[DataProvider('invalidItems')]
    public function testItemRequiresAProductCodeAndValidQuantity(string $code, int $quantity): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OrderItem($code, $quantity, Money::fromDecimal('1'));
    }

    public function testEmptyOrderIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Order(new Customer('john@example.com', 'John'));
    }

    public function testAttachmentPreservesOrderAndKeepsTheCollectionPrivate(): void
    {
        $items = [];
        $price = Money::fromDecimal('0.01');
        for ($i = 0; $i < 1000; ++$i) {
            $items[] = new OrderItem('A', 1, $price);
        }
        $order = new Order(new Customer('john@example.com', 'John'), ...$items);

        $snapshot = $order->items();
        array_pop($snapshot);
        self::assertSame($items, $order->items());
        self::assertSame($items[0], $order->itemAt(0));
        self::assertSame($items[999], $order->itemAt(999));
        self::assertNull($order->itemAt(1000));
        self::assertSame(1000, $order->total->cents);
        foreach ($items as $item) {
            self::assertSame($order, $item->order);
        }
    }

    public function testUnlistedItemCannotAttachItselfToAnOrder(): void
    {
        $item = new OrderItem('A', 1, Money::fromDecimal('1'));
        $order = new Order(new Customer('john@example.com', 'John'), $item);
        $other = new OrderItem('A', 1, $item->unitPrice);

        foreach ([0, 1, -1] as $position) {
            try {
                $other->attachTo($order, $position);
                self::fail('An item outside the order cannot claim a position.');
            } catch (\LogicException) {
                self::assertFalse(isset($other->order));
            }
        }
        self::assertSame([$item], $order->items());

        $this->expectException(\LogicException::class);
        $item->attachTo($order, 0);
    }

    public function testItemOwnershipIsExclusiveAndFailedConstructionLeavesItemsReusable(): void
    {
        $item = new OrderItem('A', 1, Money::fromDecimal('1'));
        $customer = new Customer('john@example.com', 'John');
        try {
            new Order($customer, $item, $item);
            self::fail('An item instance cannot represent two order lines.');
        } catch (\LogicException) {
            self::assertFalse(isset($item->order));
        }

        $order = new Order($customer, $item);
        self::assertSame($order, $item->order);

        $this->expectException(\LogicException::class);
        new Order($customer, $item);
    }
}
