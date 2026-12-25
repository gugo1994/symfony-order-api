<?php

declare(strict_types=1);

namespace App\Application\Contract;

interface TransactionManagerInterface
{
    /**
     * Returns only after committing the outermost transaction.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed;
}
