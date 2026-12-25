<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

abstract class DatabaseTestCase extends WebTestCase
{
    protected const string EXAMPLE = <<<'JSON'
        {
            "customer": {
                "email": "john@example.com",
                "name": "John Doe"
            },
            "items": [
                {
                    "productCode": "BOOK-001",
                    "quantity": 2,
                    "price": 15.50
                },
                {
                    "productCode": "PEN-001",
                    "quantity": 3,
                    "price": 5.00
                }
            ]
        }
        JSON;

    protected KernelBrowser $client;
    protected Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $database = $this->db->fetchOne('SELECT current_database()');
        if (!is_string($database) || !str_ends_with($database, '_test')) {
            throw new \LogicException('Refusing to reset a non-test database.');
        }
        $this->db->executeStatement('TRUNCATE order_items, orders, customers RESTART IDENTITY');
    }

    protected function post(string $json = self::EXAMPLE, string $type = 'application/json', ?string $key = null): Response
    {
        $server = ['CONTENT_TYPE' => $type];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request('POST', '/api/orders', server: $server, content: $json);

        return $this->client->getResponse();
    }

    protected function assertEmptyDatabase(): void
    {
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM customers'));
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM orders'));
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM order_items'));
    }
}
