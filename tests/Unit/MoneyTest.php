<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\ValueObject\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testDecimalDigitsArePreservedExactly(): void
    {
        self::assertSame(0, Money::fromDecimal('0')->cents);
        self::assertSame(29, Money::fromDecimal('0.29')->cents);
        self::assertSame(1550, Money::fromDecimal('15.5')->cents);
        self::assertSame('0.30', Money::fromDecimal('0.10')->add(Money::fromDecimal('0.20'))->decimal());
        self::assertSame('59.97', Money::fromDecimal('19.99')->multiply(3)->decimal());
    }

    public function testMalformedAndOverPreciseAmountsAreRejectedWithoutRounding(): void
    {
        $accepted = [];
        foreach (['', '-0.01', '0.000', '12.10000000000000001', '1e2', '1.', '.1', ' 5', '1,23', "0\n", '01'] as $amount) {
            try {
                Money::fromDecimal($amount);
                $accepted[] = $amount;
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        self::assertSame([], $accepted);
    }

    public function testAnAmountOutsideTheIntegerRangeIsRejected(): void
    {
        $this->expectException(\OverflowException::class);
        Money::fromDecimal('92233720368547758.08');
    }

    public function testAdditionCannotOverflowIntoAFloat(): void
    {
        $max = Money::fromDecimal('92233720368547758.07');
        self::assertSame(PHP_INT_MAX, $max->cents);
        $this->expectException(\OverflowException::class);
        $max->add(Money::fromDecimal('0.01'));
    }

    public function testMultiplicationCannotOverflowIntoAFloat(): void
    {
        $this->expectException(\OverflowException::class);
        Money::fromDecimal('0.02')->multiply(PHP_INT_MAX);
    }
}
