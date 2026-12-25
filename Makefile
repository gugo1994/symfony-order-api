COMPOSE = docker compose
PHP = $(COMPOSE) exec -T php
CONSOLE = $(PHP) php bin/console
TEST = $(COMPOSE) exec -T -e APP_ENV=test php

.PHONY: setup up down migrate fixtures test analyse cs-check cs-fix check syntax lint

setup:
	$(COMPOSE) up -d --build --wait php
	$(PHP) composer install --no-interaction --prefer-dist --no-progress
	$(CONSOLE) cache:clear
	$(MAKE) migrate
	$(MAKE) fixtures
	$(MAKE) up

up:
	$(COMPOSE) up -d --wait

down:
	$(COMPOSE) down

migrate:
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

fixtures:
	$(CONSOLE) doctrine:fixtures:load --append --no-interaction

test:
	$(TEST) php bin/console cache:clear
	$(TEST) php bin/console doctrine:database:create --if-not-exists
	$(TEST) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	$(TEST) vendor/bin/phpunit

analyse:
	$(COMPOSE) exec -T -e APP_ENV=test -e APP_DEBUG=1 php php bin/console cache:warmup
	$(PHP) vendor/bin/phpstan analyse --memory-limit=512M --no-progress

cs-check:
	$(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix:
	$(COMPOSE) exec -T -u "$$(id -u):$$(id -g)" php vendor/bin/php-cs-fixer fix --using-cache=no

syntax:
	$(PHP) php -l bin/console .php-cs-fixer.dist.php
	$(PHP) find config migrations public src tests -type f -name '*.php' -exec php -l {} +

lint:
	$(COMPOSE) config --quiet
	$(PHP) composer validate --strict
	$(PHP) composer audit
	$(CONSOLE) lint:container
	$(CONSOLE) lint:yaml --parse-tags config compose.yaml
	$(CONSOLE) doctrine:schema:validate
	$(CONSOLE) cache:clear --env=prod --no-debug

check: syntax lint test analyse cs-check
