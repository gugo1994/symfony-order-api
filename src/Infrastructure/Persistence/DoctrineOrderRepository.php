<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Contract\OrderRepositoryInterface;
use App\Domain\Entity\Order;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineOrderRepository implements OrderRepositoryInterface
{
    private const int MAX_ID = 2_147_483_647;

    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function add(Order $order): void
    {
        $this->manager->persist($order);
    }

    public function lockAndFindByIdempotencyKey(string $key): ?Order
    {
        $connection = $this->manager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Locking an idempotency key requires a transaction.');
        }

        // A separate READ COMMITTED lookup sees the winner after the lock wait.
        $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key])->free();

        return $this->manager->getRepository(Order::class)->findOneBy(['idempotencyKey' => $key]);
    }

    public function findWithDetails(int $id): ?Order
    {
        if ($id > self::MAX_ID) {
            return null;
        }

        return $this->manager->createQueryBuilder()
            ->select('o', 'customer', 'item')
            ->from(Order::class, 'o')
            ->innerJoin('o.customer', 'customer')
            ->innerJoin('o.items', 'item')
            ->where('o.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_OBJECT);
    }
}
