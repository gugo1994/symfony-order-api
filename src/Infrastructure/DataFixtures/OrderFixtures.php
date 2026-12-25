<?php

declare(strict_types=1);

namespace App\Infrastructure\DataFixtures;

use App\Domain\Entity\Customer;
use App\Domain\Entity\Order;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class OrderFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $customer = new Customer('alex@example.com', 'Alex Rivera');
        if (null !== $manager->getRepository(Customer::class)->findOneBy(['email' => $customer->email])) {
            return;
        }

        $manager->persist($customer);
        $manager->persist(new Order(
            $customer,
            new OrderItem('NOTEBOOK-A5', 2, Money::fromDecimal('6.25')),
            new OrderItem('PENCIL-HB', 5, Money::fromDecimal('0.70')),
            new OrderItem('ERASER', 1, Money::fromDecimal('1.00')),
        ));
        $manager->flush();
    }
}
