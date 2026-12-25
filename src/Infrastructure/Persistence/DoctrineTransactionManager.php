<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Contract\TransactionManagerInterface;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTransactionManager implements TransactionManagerInterface
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function run(callable $operation): mixed
    {
        if ($this->manager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Order creation must own the transaction.');
        }

        return $this->manager->wrapInTransaction(static fn () => $operation());
    }
}
