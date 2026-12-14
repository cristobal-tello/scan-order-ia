.PHONY: build install test stan cs cs-fix check setup-env console

export UID := $(shell id -u)
export GID := $(shell id -g)

DOCKER_RUN = docker compose run --rm app

setup-env:
	@if [ ! -f .env ]; then cp .env.example .env; fi

build: setup-env
	docker compose build

install: setup-env
	$(DOCKER_RUN) composer install

test: setup-env
	$(DOCKER_RUN) vendor/bin/phpunit

stan: setup-env
	$(DOCKER_RUN) vendor/bin/phpstan analyse --memory-limit=512M

cs: setup-env
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: setup-env
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix

check: cs stan test

console: setup-env
	@$(DOCKER_RUN) php bin/console $(ARGS)
