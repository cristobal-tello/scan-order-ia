.PHONY: build install test stan cs cs-fix check

DOCKER_RUN = docker compose run --rm app

build:
	docker compose build

install:
	$(DOCKER_RUN) composer install

test:
	$(DOCKER_RUN) vendor/bin/phpunit

stan:
	$(DOCKER_RUN) vendor/bin/phpstan analyse

cs:
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix:
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix

check: cs stan test
