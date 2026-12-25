<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customers')]
final class Customer
{
    public const int EMAIL_LENGTH = 254;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $id;

    #[ORM\Column(length: self::EMAIL_LENGTH, unique: true)]
    public readonly string $email;

    #[ORM\Column(type: Types::TEXT)]
    public readonly string $name;

    #[ORM\Column]
    public readonly \DateTimeImmutable $createdAt;

    public function __construct(string $email, string $name)
    {
        $this->email = strtolower(mb_trim($email));
        $this->name = mb_trim($name);
        $this->createdAt = new \DateTimeImmutable(timezone: new \DateTimeZone('UTC'));

        if ('' === $this->name) {
            throw new \InvalidArgumentException('Customer name cannot be blank.');
        }

        if (strlen($this->email) > self::EMAIL_LENGTH || !self::isValidEmail($this->email)) {
            throw new \InvalidArgumentException('Invalid customer email.');
        }
    }

    public static function isValidEmail(string $email): bool
    {
        return false !== filter_var($email, FILTER_VALIDATE_EMAIL);
    }
}
