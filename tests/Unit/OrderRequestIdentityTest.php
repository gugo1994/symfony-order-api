<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Entity\Customer;
use App\Domain\Entity\Order;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use App\Domain\ValueObject\OrderRequestIdentity;
use PHPUnit\Framework\TestCase;

final class OrderRequestIdentityTest extends TestCase
{
    public function testHashUsesNormalizedFieldsAndExactCentsIndependentlyOfTheKey(): void
    {
        $customer = new Customer('john@example.com', 'John');
        $first = new OrderRequestIdentity('first', $customer, [
            new OrderItem('A', 1, Money::fromDecimal('92233720368547758.07')),
        ]);
        $same = new OrderRequestIdentity('second', new Customer(' JOHN@Example.com ', ' John '), [
            new OrderItem(' A ', 1, Money::fromDecimal('92233720368547758.07')),
        ]);
        $different = new OrderRequestIdentity('first', $customer, [
            new OrderItem('A', 1, Money::fromDecimal('92233720368547758.06')),
        ]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first->hash);
        self::assertSame($first->hash, $same->hash);
        self::assertNotSame($first->hash, $different->hash);
    }

    public function testRequestIdentityCannotBeReplaced(): void
    {
        $customer = new Customer('john@example.com', 'John');
        $item = new OrderItem('A', 1, Money::fromDecimal('1'));
        $order = new Order($customer, $item);
        $order->recordRequest(new OrderRequestIdentity('first', $customer, [$item]));

        $this->expectException(\LogicException::class);
        $order->recordRequest(new OrderRequestIdentity('second', $customer, [$item]));
    }
}
