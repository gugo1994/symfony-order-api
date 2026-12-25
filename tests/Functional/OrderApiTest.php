<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\DatabaseTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class OrderApiTest extends DatabaseTestCase
{
    public function testAssignmentExampleAndDetails(): void
    {
        $created = $this->post();
        self::assertResponseStatusCodeSame(201);
        $id = $this->db->fetchOne('SELECT id FROM orders');
        self::assertIsInt($id);
        self::assertSame(4600, $this->db->fetchOne('SELECT total_cents FROM orders'));
        self::assertSame("/api/orders/$id", $created->headers->get('Location'));
        self::assertJsonStringEqualsJsonString(
            '{"id":'.$id.',"total":46,"status":"created"}',
            (string) $created->getContent(),
        );

        $this->client->request('GET', "/api/orders/$id");
        self::assertResponseStatusCodeSame(200);
        self::assertJsonStringEqualsJsonString(<<<JSON
            {
                "id": $id, "total": 46, "status": "created",
                "customer": {"email": "john@example.com", "name": "John Doe"},
                "items": [
                    {"productCode": "BOOK-001", "quantity": 2, "price": 15.50, "subtotal": 31},
                    {"productCode": "PEN-001", "quantity": 3, "price": 5, "subtotal": 15}
                ]
            }
            JSON, (string) $this->client->getResponse()->getContent());
    }

    public function testLargeOrderPreservesDatabaseBoundariesAndLoadsInOneQuery(): void
    {
        $name = str_repeat('n', 121);
        $code = str_repeat('x', 65);
        $items = [
            '{"productCode":"'.$code.'","quantity":1,"price":92233720368547758.07}',
            '{"productCode":"B","quantity":2147483647,"price":0}',
            ...array_fill(0, 99, '{"productCode":"FREE","quantity":1,"price":0}'),
        ];
        $response = $this->post('{"customer":{"email":"alex@example.com","name":"'.$name.'"},"items":['.implode(',', $items).']}');
        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('"total":92233720368547758.07,', (string) $response->getContent());
        self::assertSame(PHP_INT_MAX, $this->db->fetchOne('SELECT total_cents FROM orders'));
        $location = $response->headers->get('Location');
        self::assertNotNull($location);

        $this->client->enableProfiler();
        $this->client->request('GET', $location);
        self::assertResponseStatusCodeSame(200);
        $body = (string) $this->client->getResponse()->getContent();
        foreach (['total', 'price', 'subtotal'] as $field) {
            self::assertStringContainsString('"'.$field.'":92233720368547758.07', $body);
        }
        $order = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($order);
        self::assertIsArray($order['customer']);
        self::assertSame($name, $order['customer']['name']);
        self::assertIsArray($order['items']);
        self::assertCount(101, $order['items']);
        self::assertIsArray($order['items'][0]);
        self::assertIsArray($order['items'][1]);
        self::assertSame($code, $order['items'][0]['productCode']);
        self::assertSame(2_147_483_647, $order['items'][1]['quantity']);
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        self::assertSame(1, $collector->getQueryCount());
    }

    public function testRepeatEmailCreatesAnotherOrderWithoutRenamingCustomer(): void
    {
        $first = $this->post();
        self::assertResponseStatusCodeSame(201);
        $second = $this->post(str_replace(
            ['john@example.com', 'John Doe'],
            ['  JOHN@EXAMPLE.COM  ', 'A different name'],
            self::EXAMPLE,
        ));
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($first->headers->get('Location'), $second->headers->get('Location'));
        self::assertSame([['email' => 'john@example.com', 'name' => 'John Doe']], $this->db->fetchAllAssociative('SELECT email, name FROM customers'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM orders'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(DISTINCT customer_id) FROM orders'));
    }

    public function testInvalidIdempotencyKeysAreRejectedBeforeWriting(): void
    {
        foreach (['', " \t ", "abc\0def", "\xFF", str_repeat('k', 256), 'one, one', 'one,two', ',one', 'one,'] as $key) {
            $this->post(key: $key);
            $this->assertProblem(400);
        }

        $this->client->request('POST', '/api/orders', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => ['one', 'two'],
        ], content: self::EXAMPLE);
        $this->assertProblem(400);

        $this->assertEmptyDatabase();
    }

    public function testIdenticalOrdersAreIndependentWithoutAKeyOrWithDifferentKeys(): void
    {
        $keys = [null, null, '0', str_repeat('é', 255)];
        $locations = [];
        foreach ($keys as $key) {
            $response = $this->post(key: $key);
            self::assertResponseStatusCodeSame(201);
            $locations[] = $response->headers->get('Location');
        }

        self::assertCount(4, array_unique($locations));
        self::assertSame($keys, $this->db->fetchFirstColumn('SELECT idempotency_key FROM orders ORDER BY id'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM orders WHERE idempotency_key IS NULL AND request_hash IS NULL'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM customers'));
        self::assertSame(8, $this->db->fetchOne('SELECT count(*) FROM order_items'));
    }

    public function testAKeyDoesNotBypassValidationOrHideChangesWithTheSameTotal(): void
    {
        $invalid = str_replace('15.50', '15.501', self::EXAMPLE);
        $this->post($invalid, key: 'validated');
        $this->assertProblem(422);
        $this->assertEmptyDatabase();

        $this->post(key: 'validated');
        self::assertResponseStatusCodeSame(201);
        $this->post($invalid, key: 'validated');
        $this->assertProblem(422);

        $this->post(str_replace(['15.50', '5.00'], ['14.00', '6.00'], self::EXAMPLE), key: 'validated');
        $this->assertProblem(409);
        self::assertSame([1550, 500], $this->db->fetchFirstColumn('SELECT unit_price_cents FROM order_items ORDER BY id'));
    }

    public function testReusingAKeyChecksSubmittedNameAndLineOrderEvenForAnExistingCustomer(): void
    {
        $this->post();
        self::assertResponseStatusCodeSame(201);
        $input = str_replace('John Doe', 'Second Name', self::EXAMPLE);
        $created = $this->post($input, key: 'another-order');
        self::assertResponseStatusCodeSame(201);

        $this->post(key: 'another-order');
        $this->assertProblem(409);
        $this->post(<<<'JSON'
            {"customer":{"name":"Second Name","email":"john@example.com"},"items":[
                {"productCode":"PEN-001","quantity":3,"price":5},
                {"productCode":"BOOK-001","quantity":2,"price":15.5}
            ]}
            JSON, key: 'another-order');
        $this->assertProblem(409);

        $replay = $this->post($input, key: 'another-order');
        self::assertResponseStatusCodeSame(201);
        self::assertSame($created->getContent(), $replay->getContent());
        self::assertSame(['John Doe'], $this->db->fetchFirstColumn('SELECT name FROM customers'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM orders'));
    }

    public function testDecimalTokensAndEscapedStringsSurviveParsing(): void
    {
        $response = $this->post(<<<'JSON'
            {"customer":{"name":"Text with \"price\": 12.345 and \\","email":"test@example.com"},
             "items":[{"productCode":"A","quantity":1,"price":0.10},
                      {"productCode":"B","quantity":1,"pr\u0069ce":0.20},
                      {"productCode":"C","quantity":2,"price":0.29},
                      {"productCode":"D","quantity":1,"price":0}]}
            JSON);
        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('"total":0.88', (string) $response->getContent());
        self::assertSame([10, 20, 29, 0], $this->db->fetchFirstColumn('SELECT unit_price_cents FROM order_items ORDER BY id'));

        $location = $response->headers->get('Location');
        self::assertNotNull($location);
        $this->client->request('GET', $location);
        self::assertResponseStatusCodeSame(200);
        $order = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($order);
        self::assertIsArray($order['customer']);
        self::assertSame('Text with "price": 12.345 and \\', $order['customer']['name']);
    }

    /** @return iterable<string, list<array{string, string}>> */
    public static function invalidOrders(): iterable
    {
        $customer = '{"email":"john@example.com","name":"John Doe"}';
        $item = '{"productCode":"BOOK","quantity":1,"price":0.10}';
        $order = '{"customer":'.$customer.',"items":['.$item.']}';

        yield 'order structure' => [
            ['[]', '$'],
            ['{"total":5,"customer":'.$customer.',"items":['.$item.']}', '$'],
            ['{"items":[]}', 'customer'],
            [str_replace($customer, 'null', $order), 'customer'],
            [str_replace($customer, '[]', $order), 'customer'],
            ['{"customer":'.$customer.'}', 'items'],
            [str_replace($item, '', $order), 'items'],
            [str_replace('['.$item.']', '{"0":'.$item.'}', $order), 'items'],
        ];

        yield 'customer details' => [
            [str_replace('john@example.com', 'john..doe@example.com', $order), 'customer.email'],
            [str_replace('john', str_repeat('x', 255), $order), 'customer.email'],
            [str_replace('"john@example.com"', 'false', $order), 'customer.email'],
            [str_replace('John Doe', '   ', $order), 'customer.name'],
            [str_replace('"John Doe"', 'null', $order), 'customer.name'],
            [str_replace('John Doe', 'a\u0000b', $order), 'customer.name'],
        ];

        yield 'nested items' => [
            [str_replace($item, 'null', $order), 'items[0]'],
            [str_replace($item, '[]', $order), 'items[0]'],
            [str_replace('BOOK', '  ', $order), 'items[0].productCode'],
            [str_replace('"BOOK"', '12', $order), 'items[0].productCode'],
            [str_replace(',"price":0.10', '', $order), 'items[0].price'],
            [str_replace('0.10', '0.10,"price":0', $order), 'items[0]'],
            [str_replace($item, $item.','.str_replace('0.10', '1.001', $item), $order), 'items[1].price'],
        ];

        yield 'quantity type and bounds' => array_map(
            static fn (string $value): array => [str_replace('"quantity":1', '"quantity":'.$value, $order), 'items[0].quantity'],
            ['0', '-1', '2147483648', '1.0', '1e2', '"1"', 'true', 'null', '[]', '9223372036854775808'],
        );

        yield 'price type, precision and bounds' => array_map(
            static fn (string $value): array => [str_replace('0.10', $value, $order), 'items[0].price'],
            ['-0.01', '0.000', '1.00000000000000001', '1e2', 'true', '"1.00"', 'null', '{}', '92233720368547758.08'],
        );
    }

    /** @param array{string, string} ...$cases */
    #[DataProvider('invalidOrders')]
    public function testValidationPointsAtTheInvalidField(array ...$cases): void
    {
        foreach ($cases as [$json, $path]) {
            $this->post($json);
            $problem = $this->assertProblem(422, $json);
            self::assertIsArray($problem['errors']);
            self::assertIsArray($problem['errors'][0]);
            self::assertSame($path, $problem['errors'][0]['field'], $json);
        }

        $this->assertEmptyDatabase();
    }

    public function testMediaTypeIsCheckedBeforeJsonSyntax(): void
    {
        $this->post(self::EXAMPLE, 'text/plain');
        $this->assertProblem(415);
        $this->post('{"customer":', 'text/plain');
        $this->assertProblem(415);
        $this->post('{"customer":');
        $this->assertProblem(400);
    }

    public function testMethodErrorRetainsAllowHeader(): void
    {
        $this->client->request('PUT', '/api/orders');
        $this->assertProblem(405);
        self::assertResponseHeaderSame('Allow', 'POST');
    }

    public function testUnknownAndOutOfRangeIdsReturnNotFound(): void
    {
        foreach (['42', '0', '9999999999', 'abc'] as $id) {
            $this->client->request('GET', '/api/orders/'.$id);
            $this->assertProblem(404);
        }
    }

    /** @return array<array-key, mixed> */
    private function assertProblem(int $status, string $message = ''): array
    {
        self::assertResponseStatusCodeSame($status, $message);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame($status, $problem['status']);
        self::assertSame(Response::$statusTexts[$status], $problem['title']);
        self::assertSame('about:blank', $problem['type']);

        return $problem;
    }
}
