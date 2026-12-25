# Order API

A Symfony 7.4 LTS API for creating and retrieving orders. The containers provide 64-bit PHP 8.4 FPM, Composer 2, Doctrine ORM 3, PostgreSQL 17, Nginx and all test tools.

## Prerequisites

Use Docker with Linux containers, a current Docker Compose plugin supporting `up --wait` and a POSIX shell with Make installed. The host needs no PHP, Composer, Symfony CLI or database server.

- **Ubuntu** — install [Docker Engine with the Compose plugin](https://docs.docker.com/engine/install/ubuntu/) or Docker Desktop. Verify that your user can run `docker info`.
- **macOS** — install [Docker Desktop for Mac](https://docs.docker.com/desktop/setup/install/mac-install/) for Apple Silicon or Intel. Keep the checkout in a directory shared with Docker.
- **Windows** — use [Docker Desktop with WSL 2](https://docs.docker.com/desktop/features/wsl/best-practices/). Enable integration for your Linux distribution. Clone into its Linux filesystem, for example under `~/projects`, and run all commands in that distribution's terminal.

The manifests for `php:8.4-fpm-bookworm`, `composer:2`, `postgres:17-alpine` and `nginx:stable-alpine` include Linux AMD64 and ARM64. Docker selects the architecture. Git enforces LF for text files, including the console entry point and shell scripts.

## Quick start

**A fresh installation requires `make setup`.** Run these commands from the project root. If you already have a local `.env`, skip the copy step.

```sh
cp .env.example .env
make setup
```

Use `make up` for subsequent starts. It starts the services only. The following Docker Compose commands show what `make setup` runs for reference.

```sh
docker compose up -d --build --wait php
docker compose exec -T php composer install --no-interaction --prefer-dist --no-progress
docker compose exec -T php php bin/console cache:clear
docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
docker compose exec -T php php bin/console doctrine:fixtures:load --append --no-interaction
docker compose up -d --wait
```

Check the seeded order with `curl -i http://127.0.0.1:8080/api/orders/1`. Setup appends Alex Rivera and one three-item order totaling 17.00. It skips the seed if `alex@example.com` already exists. Keep `--append` because the default fixture loader purges data.

### Configuration and storage

- **Ports.** Only Nginx publishes a host port, bound to loopback. If 8080 is busy, set `HTTP_PORT=18080` in `.env` before setup and adjust the example URLs. For an existing stack, run `docker compose up -d --wait` after editing the port. PostgreSQL and PHP-FPM stay on the Compose network.
- **Environment.** The example values are for local development. Keep `APP_ENV=dev` for fixtures and `APP_DEBUG=0` for normal use. Git ignores `.env` and local overrides. Compose reads `.env` and passes settings to PHP. Exported shell variables take precedence. Inject a fresh `APP_SECRET` and private database credentials for deployment.
- **Database.** `DATABASE_URL` uses the service name `db` and the three `POSTGRES_*` values. Use URL-safe values with the example DSN. PostgreSQL applies those settings when it initializes an empty volume. Editing them later does not change existing roles or data.
- **Files.** PHP runs as `www-data`. The project uses relative bind mounts for source and Nginx configuration. Docker volumes hold `vendor/`, `var/` and database data. Keep source files readable by the container. Only the optional formatter runs as the calling shell's UID and GID to edit source. The Docker build context includes only the PHP configuration needed by the image.

Setup runs a single initial Doctrine migration for an empty database. It creates `customers`, `orders` and `order_items`. The `orders` table stores nullable `idempotency_key VARCHAR(255)` and `request_hash VARCHAR(64)` columns. A unique constraint on the key allows multiple unkeyed orders with `NULL` values. For a fresh database alongside an older local copy, set `COMPOSE_PROJECT_NAME=orders-fresh` and choose a free `HTTP_PORT` in `.env` before setup. This keeps the existing volumes intact.

## Retrying an order

Request idempotency is an optional enhancement beyond the original assignment. Clients can omit `Idempotency-Key` to create a new order with each valid POST.

`POST /api/orders` accepts at most one `Idempotency-Key` header. Repeated headers, even with identical values, return HTTP 400. Commas are reserved because Nginx can combine repeated fields into a comma-separated value. Generate one key per intended order and reuse it if the outcome of a request is uncertain. Keys are case-sensitive and global to this endpoint. A key remains associated with its order for the lifetime of the row.

| Request | Result |
| --- | --- |
| No header | 201 for each valid submission, including identical requests |
| New key, including a different key for identical data | 201 with a new order ID and `Location` |
| Same key and equivalent input | 201 with the original ID, body and `Location`. No new rows or notifications |
| Same key and different valid input | 409 Conflict. The original order stays unchanged |
| Repeated header or a key that is blank, overlong or contains a comma | 400 Bad Request |

After removing surrounding HTTP spaces and tabs, a key must contain 1–255 UTF-8 characters. Invalid encoding and control characters are rejected. Normal body validation also applies to retries. A failed transaction leaves the key available for another attempt.

## Try the API

Run these examples in order on a fresh installation. The fixture has ID 1. If you already have orders, use the IDs from the returned `Location` headers.

### Create an order with a key

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: checkout-001' \
  --data '{
    "customer": {"email": "john@example.com", "name": "John Doe"},
    "items": [
      {"productCode": "BOOK-001", "quantity": 2, "price": 15.50},
      {"productCode": "PEN-001", "quantity": 3, "price": 5.00}
    ]
  }'
```

The response is HTTP 201 with `Location: /api/orders/2`.

```json
{"id":2,"total":46,"status":"created"}
```

### Replay the same order

The property order, email casing and decimal formatting differ. The normalized input is equivalent. Expect HTTP 201, the same body and `Location: /api/orders/2`.

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: checkout-001' \
  --data '{
    "items": [
      {"price": 15.5, "quantity": 2, "productCode": "BOOK-001"},
      {"price": 5, "quantity": 3, "productCode": "PEN-001"}
    ],
    "customer": {"name": "John Doe", "email": " JOHN@EXAMPLE.COM "}
  }'
```

### Change the quantity while reusing the key

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: checkout-001' \
  --data '{
    "customer": {"email": "john@example.com", "name": "John Doe"},
    "items": [
      {"productCode": "BOOK-001", "quantity": 1, "price": 15.50},
      {"productCode": "PEN-001", "quantity": 3, "price": 5.00}
    ]
  }'
```

HTTP 409 with `Content-Type: application/problem+json`

```json
{"type":"about:blank","title":"Conflict","status":409}
```

### Create a separate order with a different key

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: checkout-002' \
  --data '{
    "customer": {"email": "john@example.com", "name": "John Doe"},
    "items": [
      {"productCode": "BOOK-001", "quantity": 2, "price": 15.50},
      {"productCode": "PEN-001", "quantity": 3, "price": 5.00}
    ]
  }'
```

Expect HTTP 201, `Location: /api/orders/3` and a new order totaling 46 for the same customer.

### Retrieve the original order

```sh
curl -i http://127.0.0.1:8080/api/orders/2
```

HTTP 200

```json
{
  "id": 2,
  "total": 46,
  "status": "created",
  "customer": {"email": "john@example.com", "name": "John Doe"},
  "items": [
    {"productCode": "BOOK-001", "quantity": 2, "price": 15.5, "subtotal": 31},
    {"productCode": "PEN-001", "quantity": 3, "price": 5, "subtotal": 15}
  ]
}
```

### Reuse the fixture customer without a key

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  --data '{
    "customer": {"email": " ALEX@EXAMPLE.COM ", "name": "Another name"},
    "items": [{"productCode": "REFILL", "quantity": 3, "price": 0.29}]
  }'
```

This returns HTTP 201 and creates an order totaling 0.87. Repeating this unkeyed POST creates another order. The existing customer keeps the name Alex Rivera.

```sh
curl -i http://127.0.0.1:8080/api/orders/4
```

Expect HTTP 200 with `alex@example.com` and `Alex Rivera` in the customer details.

## Input and errors

- Send a JSON object with exactly the fields shown. Unknown or duplicate keys are rejected. Only the server supplies identifiers, timestamps, status and total.
- Email is the customer identity. The API accepts valid ASCII addresses up to the email column's 254-character capacity, trims them and stores them in lowercase. Names and product codes must be nonblank after trimming.
- Supply at least one item. Repeated product codes are allowed. Each quantity must be a positive integer that fits PostgreSQL `INTEGER` (up to 2,147,483,647).
- Supply prices as nonnegative JSON numbers with at most two decimal places. Zero is valid. Quoted numbers, exponents, negatives and excess precision are rejected. Prices, subtotals and totals must fit a signed `BIGINT` in cents (up to 92233720368547758.07 in major units). Overflow returns 422.
- There is no fixed item count or separate length cap for names and product codes. To bound request processing, the JSON parser limits nesting depth to 32. Nginx rejects bodies larger than 1 MiB before Symfony runs and returns HTTP 413 with its default HTML error page.
- The assignment trusts client-supplied unit prices. Each line preserves that price. A public storefront would need an authoritative pricing source.

A Symfony value resolver checks JSON structure and types, then applies Symfony Validator to the nested input DTOs. Symfony errors use `application/problem+json` with RFC 9457 `about:blank` titles. Malformed JSON and invalid idempotency keys return 400, missing resources 404, unsupported methods 405 with `Allow`, key conflicts 409, unsupported media types 415, and invalid body fields 422.

Unexpected server errors return a generic 500 response. The application exception log written by `ProblemSubscriber` includes the HTTP status, route, request or correlation ID when available, exception type, source file and line, and underlying cause type. It omits exception messages, stack traces, request bodies and query strings. This redaction applies only to the subscriber. Nginx access logs can include query strings, so keep sensitive data out of URLs.

```sh
curl -i http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  --data '{"customer":{"name":"Alex","email":"alex@example.com"},"items":[{"productCode":"A","quantity":1,"price":1.001}]}'
```

```json
{
  "type": "about:blank",
  "title": "Unprocessable Content",
  "status": 422,
  "errors": [{"field":"items[0].price","message":"Expected a non-negative number with at most two decimal places."}]
}
```

## Architecture and design decisions

| Directory | Responsibility |
| --- | --- |
| `src/Domain` | Customer identity, order and item ownership, status, money and overflow errors |
| `src/Application` | Order creation and replay, post-commit notifications, and contracts for persistence, transactions and notification handlers |
| `src/Infrastructure` | Doctrine repositories and transaction management, fixtures and simulated email/SMS handlers |
| `src/Presentation/Http` | Routing, request decoding and validation, DTOs, response mapping and error handling |

Doctrine attributes and collections stay on the domain model to avoid a second persistence model. The domain has no dependency on repository implementations. Symfony wires each application contract to its implementation and tags notification handlers.

**Request flow.** The controller passes a customer candidate, an iterable of domain items and the optional validated key to `OrderService`. The application accepts no HTTP DTOs. On GET the controller uses `OrderRepositoryInterface::findWithDetails()`. Doctrine fetch-joins the customer and items in one query. `OrderResponse` selects the public fields for both endpoints.

**Item ownership.** The order checks each object for an existing owner or duplicate identity and calculates the total before attaching anything. It indexes the items in submission order. Each attachment checks identity at one position with `Collection::get()` on the in-memory array. This takes O(1) per item and O(n) overall. Callers can read a single item or an array snapshot. The mutable collection stays private. On reload, Doctrine orders the lines by ascending insertion ID.

**Money.** One currency has 100 minor units per major unit. PHP validates JSON syntax and [JSON Machine](https://github.com/halaxa/json-machine) preserves the original price digits. Immutable `Money` converts them to integer cents and checks for overflow before multiplication and addition. The response mapper writes exact decimals as JSON numbers and uses native JSON escaping for strings and keys. Clients that need cent precision across the full range should parse numbers with a decimal-aware JSON reader.

**Request hashing.** For keyed requests, `OrderRequestIdentity` hashes a fixed-order JSON array with SHA-256. It contains the normalized email, trimmed submitted name and ordered lines of trimmed product code, integer quantity and integer price in cents. Object property order, escaping and equivalent prices such as `5` and `5.00` produce the same hash. Reordering distinct items or changing the submitted name changes the hash, even for an existing customer. The hash excludes the key and generated IDs. Reusing a customer never substitutes the stored name for the submitted one in the hash.

**Atomic writes.** `OrderService` runs customer lookup or creation, materialization of the item iterable, total calculation and order persistence inside one transaction. The Doctrine adapter rejects nesting so a savepoint cannot trigger early notifications. Doctrine's `wrapInTransaction()` flushes once, including all items via cascade persist, and commits before returning. Failure rolls back the writes. Timestamps use UTC.

**Concurrent retries.** Before writing customer data, a keyed transaction acquires a PostgreSQL transaction-scoped advisory lock derived from the key. A separate lookup by the full key under `READ COMMITTED` sees the previous writer's commit. A matching hash returns the existing order. A mismatch returns 409. A rollback releases the lock without reserving the key. A lock hash collision can only make unrelated keys wait. The database unique constraint is the final safeguard. The order, key, request hash and items commit together. Unexpected uniqueness errors propagate and roll back. The application never queries a failed transaction or reuses a closed entity manager to infer a replay.

**Concurrent customer creation.** A unique index enforces normalized email identity. PostgreSQL `INSERT ... ON CONFLICT (email) DO NOTHING` waits for a competing insert to resolve. A separate lookup under `READ COMMITTED` sees the winning row and returns a managed customer. Both orders reference the original customer without changing the name. Other constraint violations propagate.

**Notifications.** After a new order commits, `NotificationService` passes an immutable `OrderCreated` containing the order ID to each tagged handler. Replays and conflicts skip notification dispatch. Email and SMS use PSR-3 logs. If a handler throws, dispatch attempts to log the failure and continues to the next handler even if logging fails. If the tagged iterator cannot resolve a handler, iteration can stop. Neither failure changes the committed order’s 201 response.

**Adding a notification handler.** Create a class under `src/Infrastructure/Notification` that implements `App\Application\Contract\NotificationHandlerInterface`. Then clear the Symfony cache so the service container discovers and tags the new handler.

```sh
docker compose exec -T php php bin/console cache:clear
```

### Production Considerations: Transactional Outbox and Inbox Patterns

HTTP idempotency prevents duplicate order creation for a given key. It does not guarantee notification delivery or exactly-once processing across systems. Synchronous post-commit notifications are sufficient for this assignment. A crash between commit and delivery can lose a notification, and replaying the POST does not resend it. A production deployment could use Symfony Messenger with RabbitMQ or another broker.

- **Transactional outbox.** Save the order and an `OrderCreated` event with a unique ID in the same transaction. Both commit or both roll back. A worker publishes pending events, retries failures with exponential backoff and reports persistent failures for monitoring. A crash after publishing but before marking the event sent can cause duplicate publication.
- **Transactional inbox.** Each consumer stores processed event IDs under a unique constraint and skips duplicates. Where possible, save the inbox entry and apply local changes in one transaction. For external effects such as email or SMS, pass the event ID as a provider idempotency key when supported.

This design targets at-least-once delivery and idempotent processing. It cannot guarantee exactly-once delivery across distributed systems. The assignment includes no broker, worker, inbox or outbox.

## Commands and verification

Run commands from the project root after setup. `make up` and `make down` retain named volumes. Use `docker compose logs php` to inspect simulated notifications.

| Shortcut | Docker Compose equivalent |
| --- | --- |
| `make up` | `docker compose up -d --wait` |
| `make down` | `docker compose down` |
| `make migrate` | `docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration` |
| `make fixtures` | `docker compose exec -T php php bin/console doctrine:fixtures:load --append --no-interaction` |
| `make cs-fix` | `docker compose exec -T -u "$(id -u):$(id -g)" php vendor/bin/php-cs-fixer fix --using-cache=no` |

Keep Nginx running for the duplicate-header integration test. It sends incomplete orders through the Compose network so it never creates data. Run `make check` for the full suite or execute the following groups in order. **Use a dedicated test database.** Database tests truncate the three application tables in the database ending in `_test` before each test. The default is `orders_test`.

```sh
# make syntax
docker compose exec -T php php -l bin/console .php-cs-fixer.dist.php
docker compose exec -T php find config migrations public src tests -type f -name '*.php' -exec php -l {} +

# make lint
docker compose config --quiet
docker compose exec -T php composer validate --strict
docker compose exec -T php composer audit
docker compose exec -T php php bin/console lint:container
docker compose exec -T php php bin/console lint:yaml --parse-tags config compose.yaml
docker compose exec -T php php bin/console doctrine:schema:validate
docker compose exec -T php php bin/console cache:clear --env=prod --no-debug

# make test
docker compose exec -T -e APP_ENV=test php php bin/console cache:clear
docker compose exec -T -e APP_ENV=test php php bin/console doctrine:database:create --if-not-exists
docker compose exec -T -e APP_ENV=test php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
docker compose exec -T -e APP_ENV=test php vendor/bin/phpunit

# make analyse
docker compose exec -T -e APP_ENV=test -e APP_DEBUG=1 php php bin/console cache:warmup
docker compose exec -T php vendor/bin/phpstan analyse --memory-limit=512M --no-progress

# make cs-check
docker compose exec -T php vendor/bin/php-cs-fixer fix --dry-run --diff
```

Unit tests cover exact arithmetic, request hashing, item ownership and handler failures. Functional tests check request and response contracts, database type boundaries and a single-query 101-item GET. PostgreSQL integration tests cover nested transactions, overflow, a second-item write failure and post-commit visibility from a separate connection. Tests exercise uniqueness failures and successful retries after rollback. Concurrency tests observe PostgreSQL lock waits for overlapping requests with the same customer email or idempotency key. They verify response identity, conflict handling and notification counts across separate PHP processes.

**Platform coverage.** The full stack and checks were run on Docker Desktop on Apple Silicon with Linux ARM64 containers. Ubuntu, Intel macOS and Windows with WSL 2 were reviewed for compatibility using the image manifests and project configuration. Those hosts were not tested directly.
