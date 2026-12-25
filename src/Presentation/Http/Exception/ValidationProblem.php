<?php

declare(strict_types=1);

namespace App\Presentation\Http\Exception;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class ValidationProblem extends UnprocessableEntityHttpException
{
    /** @param list<array{field: string, message: string}> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct();
    }

    public static function at(string $field, string $message): self
    {
        return new self([['field' => $field, 'message' => $message]]);
    }
}
