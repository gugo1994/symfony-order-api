<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class NginxIdempotencyTest extends TestCase
{
    public function testNginxCannotTurnDuplicateHeadersIntoANewKey(): void
    {
        // An incomplete body reaches validation (422) only if the header is accepted.
        $this->assertStatus(['Idempotency-Key: first'], 422);
        $this->assertStatus(['Idempotency-Key: first', 'Idempotency-Key: first'], 400);
        $this->assertStatus(['Idempotency-Key: first', 'idempotency-key: second'], 400);
        $this->assertStatus(['Idempotency-Key: first, second'], 400);
    }

    /** @param list<string> $headers */
    private function assertStatus(array $headers, int $expected): void
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => ['Content-Type: application/json', ...$headers],
            'content' => '{}',
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $body = file_get_contents('http://nginx/api/orders', false, $context);
        self::assertIsString($body);
        self::assertStringContainsString(" $expected ", http_get_last_response_headers()[0] ?? '');
        self::assertStringContainsString('"status":'.$expected, $body);
    }
}
