<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Contract\CustomerRepositoryInterface;
use App\Domain\Entity\Customer;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineCustomerRepository implements CustomerRepositoryInterface
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function getOrCreate(Customer $candidate): Customer
    {
        $this->manager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO customers (email, name, created_at)
                VALUES (:email, :name, :createdAt)
                ON CONFLICT (email) DO NOTHING
                SQL,
            ['email' => $candidate->email, 'name' => $candidate->name, 'createdAt' => $candidate->createdAt],
            ['createdAt' => Types::DATETIME_IMMUTABLE],
        );

        // A separate READ COMMITTED statement can see the concurrent winner.
        return $this->manager->getRepository(Customer::class)->findOneBy(['email' => $candidate->email])
            ?? throw new \RuntimeException('Customer lookup failed after insert.');
    }
}
