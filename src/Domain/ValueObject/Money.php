<?php

declare(strict_types=1);

namespace App\Domain\ValueObject;

use App\Domain\Exception\MoneyOverflow;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final readonly class Money
{
    private function __construct(
        #[ORM\Column(type: Types::BIGINT)]
        public int $cents,
    ) {
    }

    public static function fromDecimal(string $amount): self
    {
        if (!preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $amount, $parts)) {
            throw new \InvalidArgumentException('Expected a non-negative decimal with at most two fractional digits.');
        }

        $cents = ltrim($parts[1].str_pad($parts[2] ?? '', 2, '0'), '0') ?: '0';
        if ((string) (int) $cents !== $cents) {
            throw new MoneyOverflow('Amount exceeds the integer range.');
        }

        return new self((int) $cents);
    }

    public function add(self $amount): self
    {
        if ($amount->cents > PHP_INT_MAX - $this->cents) {
            throw new MoneyOverflow('Monetary addition overflow.');
        }

        return new self($this->cents + $amount->cents);
    }

    public function multiply(int $quantity): self
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be positive.');
        }

        if ($this->cents > intdiv(PHP_INT_MAX, $quantity)) {
            throw new MoneyOverflow('Monetary multiplication overflow.');
        }

        return new self($this->cents * $quantity);
    }

    public function decimal(): string
    {
        return sprintf('%d.%02d', intdiv($this->cents, 100), $this->cents % 100);
    }
}
