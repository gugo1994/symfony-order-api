<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Domain\Entity\Customer;

interface CustomerRepositoryInterface
{
    public function getOrCreate(Customer $candidate): Customer;
}
