<?php

declare(strict_types=1);

namespace App\Presentation\Http\DTO\Response;

use App\Domain\Entity\Order;
use App\Domain\Entity\OrderItem;
use App\Domain\ValueObject\Money;
use Symfony\Component\HttpFoundation\JsonResponse;

final class OrderResponse
{
    public static function summary(Order $order): string
    {
        return self::encode(self::fields($order));
    }

    public static function details(Order $order): string
    {
        return self::encode(self::fields($order) + [
            'customer' => [
                'email' => $order->customer->email,
                'name' => $order->customer->name,
            ],
            'items' => array_map(static fn (OrderItem $item): array => [
                'productCode' => $item->productCode,
                'quantity' => $item->quantity,
                'price' => $item->unitPrice,
                'subtotal' => $item->subtotal(),
            ], $order->items()),
        ]);
    }

    /** @return array{id: int, total: Money, status: string} */
    private static function fields(Order $order): array
    {
        return ['id' => $order->id, 'total' => $order->total, 'status' => $order->status->value];
    }

    private static function encode(mixed $value): string
    {
        // Only Money can supply a raw number. Native JSON encoding escapes every string and key.
        if ($value instanceof Money) {
            return rtrim(rtrim($value->decimal(), '0'), '.');
        }
        if (!is_array($value)) {
            return json_encode($value, JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_THROW_ON_ERROR);
        }
        if (array_is_list($value)) {
            return '['.implode(',', array_map(self::encode(...), $value)).']';
        }

        $fields = [];
        foreach ($value as $key => $field) {
            $fields[] = self::encode($key).':'.self::encode($field);
        }

        return '{'.implode(',', $fields).'}';
    }
}
