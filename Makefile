# kurrentdb-demo-app — developer harness shortcuts, in the client repo's
# style. Run `make up` once before any container-exec target.
# compose.override.yaml (dev) applies automatically: the app runs worker
# mode with APP_ENV=dev; compose.yaml alone gives the prod-shaped demo.

COMPOSE := docker compose
APP := $(COMPOSE) exec -T app

.DEFAULT_GOAL := help

.PHONY: help up install test stan rector igor console down reset wipe logs

help:
	@echo "──────────────────────────────────────────────────────────"
	@echo " 🐘 kurrentdb-demo-app · developer harness"
	@echo "──────────────────────────────────────────────────────────"
	@echo "  🚀 make up       build + start app, kurrentdb and postgres"
	@echo "  📦 make install  composer install inside the app container"
	@echo "  🧪 make test     run the test suite (phpunit)"
	@echo "  ─── quality gates ───"
	@echo "  🔍 make stan     PHPStan level max (Symfony extension)"
	@echo "  🏛️ make rector   Rector dry-run (any diff = a finding)"
	@echo "  🕵️ make igor     worker-mode state-leak audit (igor-php)"
	@echo "  ─── housekeeping ───"
	@echo "  🧹 make down     stop the stack (data persists! see reset)"
	@echo "  🔁 make reset    stop + wipe ALL volumes + fresh stores"
	@echo "  🧽 make wipe     recreate KurrentDB with an empty database"
	@echo "  📜 make logs     tail the app container logs"
	@echo "  ⌨️  make c CMD=…  run a bin/console command in the app"
	@echo "──────────────────────────────────────────────────────────"

up:
	$(COMPOSE) up -d --build

install:
	$(APP) composer install

test:
	$(APP) php bin/phpunit

stan:
	$(APP) php bin/console cache:clear --env=dev --quiet
	$(APP) vendor/bin/phpstan analyse --no-progress --memory-limit=512M
	# cache:clear deleted the generated container files the RUNNING worker
	# still references (lazily-loaded services) — restart it
	$(COMPOSE) restart app

## rector: Rector dry-run — the architecture validator (any diff = a finding)
rector:
	$(APP) vendor/bin/rector process --dry-run --no-progress-bar

## igor: static audit for worker-mode state leaks (services without
## ResetInterface, mutable statics, exit(), superglobal writes)
igor:
	$(APP) php bin/console cache:clear --quiet
	$(APP) vendor/bin/igor-php .
	# cache:clear deleted the generated files the RUNNING worker still
	# references — restart it
	$(COMPOSE) restart app

## migrate: apply Doctrine migrations to the read-model database
migrate:
	$(APP) php bin/console doctrine:migrations:migrate --no-interaction

c:
	$(APP) php bin/console $(CMD)

down:
	$(COMPOSE) down

## reset: full data wipe. down alone keeps data because both stores
## declare anonymous/named volumes that compose reuses.
reset:
	$(COMPOSE) down -v
	$(COMPOSE) up -d

## wipe: recreate only KurrentDB with a fresh empty database; postgres
## keeps its volume (use `make reset` for both). The app worker restarts
## with it: its pooled KurrentDB connections died with the old container.
## The consumer's checkpoint and read-model rows are NOT touched — after
## a wipe, clear them in postgres (see the step-11 note in the plan) or
## the consumer would resume from a checkpoint ahead of the fresh log.
wipe:
	$(COMPOSE) up -d --force-recreate --renew-anon-volumes kurrentdb
	@ok=0; for i in $$(seq 1 60); do \
		[ "$$(curl -s -o /dev/null -w "%{http_code}" http://localhost:2114/health/live 2>/dev/null)" = "204" ] && ok=1 && break; sleep 1; done; \
	[ "$$ok" = "1" ] || (echo "kurrentdb did not become healthy on localhost:2114 within 60s" && exit 1)
	@echo "kurrentdb recreated with an empty database"
	$(COMPOSE) restart app

logs:
	$(COMPOSE) logs -f app
