# Thin wrappers over the `docker compose` commands. Nothing here is required:
# every target prints as the plain command it runs, and the README lists them all.
#
#   make           list the targets
#   make up        start app, db and scheduler
#   make test      run the test suite
#   make lint      check formatting
#   make build     build front-end assets
#
# Everything runs inside the containers, so the host needs only Docker.

COMPOSE := docker compose
EXEC    := $(COMPOSE) exec app

.DEFAULT_GOAL := help
.PHONY: help dev up down logs install test lint format build watch migrate fresh seed shell db check refresh update deploy hooks backup restore-check restore restore-photos doctor recipe-schema

help: ## List the available targets
	@grep -hE '^[a-z-]+:.*?## ' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

## --- Running -------------------------------------------------------------

dev: ## Start everything in the foreground and follow the logs
	$(COMPOSE) up

up: ## Start everything in the background
	$(COMPOSE) up -d

down: ## Stop everything (keeps the database volume)
	$(COMPOSE) down

logs: ## Follow the logs of all three services
	$(COMPOSE) logs -f

refresh: ## After a git pull: install what changed, rebuild the assets if stale, migrate
	$(EXEC) bash docker/entrypoint.sh refresh

update: ## Pull the latest code, rebuild the image if it changed, then refresh
	git pull --ff-only
	$(COMPOSE) up -d --build
	$(MAKE) refresh

deploy: ## Rebuild and restart the stack in ~/docker/mealplanner-milly from this checkout
	bash scripts/deploy-home.sh

hooks: ## Deploy after every git pull on main (installs .githooks/post-merge)
	git config core.hooksPath .githooks
	@echo "Installed. Skip once with SKIP_DEPLOY=1 git pull; undo with git config --unset core.hooksPath"

## --- Checks --------------------------------------------------------------

install: ## Install PHP and Node dependencies in the container
	$(EXEC) composer install
	$(EXEC) npm ci

test: ## Run the Pest suite against the MySQL test database
	$(EXEC) php artisan test

lint: ## Check formatting with Pint (fails on anything unformatted)
	$(EXEC) ./vendor/bin/pint --test

format: ## Fix formatting with Pint
	$(EXEC) ./vendor/bin/pint

build: ## Build the front-end assets with Vite
	$(EXEC) npm run build

check: lint test build ## Everything CI would run

## --- Day to day ----------------------------------------------------------

watch: ## Rebuild the assets whenever a file changes (then refresh the browser)
	$(EXEC) npm run watch

migrate: ## Run pending migrations
	$(EXEC) php artisan migrate

fresh: ## Drop every table, migrate, then seed defaults + example data (destructive)
	$(EXEC) php artisan migrate:fresh --seed

seed: ## Install the starting settings and cook schedule (safe: only ever adds)
	$(EXEC) php artisan db:seed --class=Database\\Seeders\\HouseholdDefaultsSeeder

recipe-schema: ## Regenerate docs/recipe-file.schema.json from the app's rules (MM-29)
	$(EXEC) php artisan milly:recipe-schema

shell: ## Open a shell in the app container
	$(EXEC) bash

db: ## Open a MySQL prompt on the db container
	$(COMPOSE) exec db sh -c 'mysql -u"$$MYSQL_USER" -p"$$MYSQL_PASSWORD" "$$MYSQL_DATABASE"'

## --- At home (MM-10) -----------------------------------------------------

doctor: ## Check the home deploy: address, secrets, backups, outside alerts
	$(EXEC) php artisan milly:doctor

backup: ## Back up the database and the recipe photos now (the scheduler also does it daily)
	$(EXEC) php artisan milly:backup

restore-check: ## Restore a backup into an empty scratch database, count its rows, check its photos (BACKUP=name, default newest)
	$(COMPOSE) exec db bash /milly/restore-check.sh $(BACKUP)

restore: ## Replace the database with a backup (BACKUP=name; destructive, asks first)
	@test -n "$(BACKUP)" || { echo "Name the backup: make restore BACKUP=milly-YYYY-MM-DD-HHMMSS.sql.gz"; ls backups 2>/dev/null | grep '^milly-' || true; exit 1; }
	@$(COMPOSE) exec -T db test -f "/backups/$(notdir $(BACKUP))" </dev/null || { echo "There is no backup called $(notdir $(BACKUP)) in the backup folder. Nothing was changed."; exit 1; }
	@printf 'This replaces everything in the database with %s.\nEverything since that backup is lost. Type yes to go ahead: ' "$(notdir $(BACKUP))"; \
		read answer; [ "$$answer" = "yes" ] || { echo "Nothing was changed."; exit 1; }
	@echo "Backing up the database as it is now, in case this is the wrong backup..."
	-$(EXEC) php artisan milly:backup --no-prune
	@# The photos first (MM-35): this only adds missing files, so it is safe whatever the restore does.
	-$(EXEC) php artisan milly:restore-photos "$(notdir $(BACKUP))"
	$(COMPOSE) stop app scheduler
	@# Whatever happens to the restore, app and scheduler are started again.
	@status=0; $(COMPOSE) exec -T db bash /milly/restore.sh "$(notdir $(BACKUP))" --yes || status=$$?; \
		$(COMPOSE) start app scheduler; \
		if [ $$status -eq 0 ]; then echo "Restored. The app is migrating anything newer than the backup; give it a minute."; \
		else echo "The restore failed, and the database is as it was. The app and the scheduler are running again."; fi; \
		exit $$status

restore-photos: ## Put a backup's recipe photos back, adding only missing files (BACKUP=name; safe, make restore does it too)
	@test -n "$(BACKUP)" || { echo "Name the backup: make restore-photos BACKUP=milly-YYYY-MM-DD-HHMMSS.sql.gz"; exit 1; }
	$(EXEC) php artisan milly:restore-photos "$(notdir $(BACKUP))"
