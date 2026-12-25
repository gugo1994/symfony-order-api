<?php

declare(strict_types=1);

namespace App\Presentation\Http\ValueResolver;

use App\Domain\Exception\MoneyOverflow;
use App\Domain\ValueObject\Money;
use App\Presentation\Http\DTO\Request\CreateOrderRequest;
use App\Presentation\Http\DTO\Request\CustomerRequest;
use App\Presentation\Http\DTO\Request\OrderItemRequest;
use App\Presentation\Http\Exception\ValidationProblem;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\PassThruDecoder;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class OrderRequestDecoder
{
    public function decode(string $json, ?string $idempotencyKey = null): CreateOrderRequest
    {
        if (!json_validate($json, 32)) {
            throw new BadRequestHttpException();
        }

        $root = $this->fields(ltrim($json), '$', ['customer', 'items']);
        $customer = $this->fields($root['customer'] ?? '', 'customer', ['email', 'name']);
        $input = new CustomerRequest(
            $this->text($customer['email'] ?? '', 'customer.email'),
            $this->text($customer['name'] ?? '', 'customer.name'),
        );

        $rawItems = $root['items'] ?? '';
        if (!str_starts_with($rawItems, '[')) {
            throw ValidationProblem::at('items', 'Expected an array.');
        }

        $items = [];
        foreach ($this->tokens($rawItems) as $index => $item) {
            $items[] = $this->item($item, "items[$index]");
        }

        return new CreateOrderRequest($input, $items, $idempotencyKey);
    }

    private function item(string $json, string $path): OrderItemRequest
    {
        $fields = $this->fields($json, $path, ['productCode', 'quantity', 'price']);
        $quantity = $fields['quantity'] ?? '';
        if ((string) (int) $quantity !== $quantity) {
            throw ValidationProblem::at($path.'.quantity', 'Expected an integer.');
        }

        try {
            $price = Money::fromDecimal($fields['price'] ?? '');
        } catch (MoneyOverflow) {
            throw ValidationProblem::at($path.'.price', 'The unit price exceeds the supported range in cents.');
        } catch (\InvalidArgumentException) {
            throw ValidationProblem::at($path.'.price', 'Expected a non-negative number with at most two decimal places.');
        }

        return new OrderItemRequest(
            $this->text($fields['productCode'] ?? '', $path.'.productCode'),
            (int) $quantity,
            $price,
        );
    }

    /**
     * @param list<string> $allowed
     *
     * @return array<string, string>
     */
    private function fields(string $json, string $path, array $allowed): array
    {
        if (!str_starts_with($json, '{')) {
            throw ValidationProblem::at($path, 'Expected an object.');
        }

        $fields = [];
        foreach ($this->tokens($json) as $key => $value) {
            $name = json_decode((string) $key, flags: JSON_THROW_ON_ERROR);
            if (!is_string($name) || !in_array($name, $allowed, true) || isset($fields[$name])) {
                throw ValidationProblem::at($path, 'Unexpected or duplicate field.');
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    private function text(string $token, string $path): string
    {
        if (!str_starts_with($token, '"')) {
            throw ValidationProblem::at($path, 'Expected a string.');
        }

        $value = json_decode($token, flags: JSON_THROW_ON_ERROR);
        if (!is_string($value) || str_contains($value, "\0")) {
            throw ValidationProblem::at($path, 'Invalid text.');
        }

        return mb_trim($value);
    }

    /** @return iterable<int|string, string> Raw JSON fragments, including the original decimal digits. */
    private function tokens(string $json): iterable
    {
        return Items::fromString($json, ['decoder' => new PassThruDecoder()]);
    }
}
