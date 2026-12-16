.PHONY: build install test stan cs cs-fix check console

export UID := $(shell id -u)
export GID := $(shell id -g)

DOCKER_RUN = docker compose run --rm app

build:
	docker compose build

install:
	$(DOCKER_RUN) composer install

test:
	$(DOCKER_RUN) vendor/bin/phpunit

stan:
	$(DOCKER_RUN) vendor/bin/phpstan analyse --memory-limit=512M

cs:
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix:
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix

check: cs stan test

console:
	@$(DOCKER_RUN) php bin/console $(ARGS)
