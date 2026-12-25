<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Application\OrderCreated;

interface NotificationHandlerInterface
{
    public function handle(OrderCreated $event): void;
}
