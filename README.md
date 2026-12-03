# MealPlanner Milly

A kitchen logistics and handoff system for one household: it plans the meals for
each shopping window, says who is cooking and what the kids will eat instead, and
posts the grocery list and the reminders to Slack.

Read **[`AppPlan.md`](AppPlan.md)** for the problem it solves,
**[`docs/use-cases.md`](docs/use-cases.md)** for what the household can do today and
what is still planned, **[`docs/how-it-works.md`](docs/how-it-works.md)** for how the
pieces work inside, and **[`docs/decisions.md`](docs/decisions.md)** for the
decisions every part of it rests on. Conventions for changing the code are in
**[`AGENTS.md`](AGENTS.md)**.

> **This app has no login.** It is meant to run on one machine at home and be
> reachable only on the home network. Don't port-forward it or put it on a public
> hostname. See `docs/decisions.md`.

## What's here so far

**Everything the household keeps, they can edit. The planning the app does, it does.
Nothing has reached a phone or a chat yet.**

Working today:

- **The household's own rules**, on **Settings** (`/settings`): the two cooks' names,
  who cooks each night and how long they have, the shopping days and times, the prep
  block, dinner time, the two reminder times, the time zone, the raw-split fridge
  life and the low-stash warning.
- **The vault and the inventories**: **Recipes** (`/recipes`) for the recipes, their
  ingredients, their upstream prep and their bulk packs; **Kitchen** (`/kitchen`) for
  the recurring projects and the freezer stash; **Kid foods** (`/kid-foods`) for the
  backup inventory. Each list page is also where something gets retired or removed.
- **Planning a window**, from a terminal: `php artisan milly:plan` picks each night's
  dinner for the next shopping window — matching who is cooking and how much time
  they have, narrowing a solo night (and printing the time it narrowed it to), holding
  a freezer portion (on her solo nights, whatever her cap, and on 15-minute nights) —
  and says why a night came out empty, beside your own reason for a night you changed.
- **The grocery list**, from a terminal: `php artisan milly:groceries` merges the
  window's ingredients (`1 lb + 1 lb` becomes `2 lb`), adds the kid backup foods,
  keeps the pantry basics in a short "check you have" section, and warns when the
  list has moved since the shop — in `--text`, the version MM-9 will post, too.
- **Reviewing the window on a phone**, on **Plan** (`/plan`, MM-8): each night's date,
  cook, time, dinner and kid off-ramp; re-roll a night, lock it, hand-pick its dinner,
  change who cooks or the time, or mark it a night off — and the grocery list under it
  follows every change. A hand-picked dinner may repeat a meal already on the window; a
  freezer meal with no portion left is not offered, and a meal taken out of the vault is
  refused in words (MM-19). Both phones on home wifi see the same ticks, and a change made
  after the shop gets a warning. Not yet tried on two real phones.

Not here yet:

- **Nothing posts, and nothing is scheduled.** The `scheduler` container runs with no
  jobs — `artisan schedule:list` says so. The Slack posts (MM-9), the daily and prep
  reminders (MM-13) and the kitchen dashboard for the tablet (MM-14) are all ahead.
- **Bulk-pack pairing** (MM-11) and **kitchen projects reaching the plan and the
  list** (MM-12) are not in the picker yet.

[`docs/use-cases.md`](docs/use-cases.md) is the full map — diagram by diagram, with
the route or command behind every "built", and the gaps nobody owns at the bottom.

## What you need

Docker, and nothing else. PHP, Composer, Node and npm all live inside the
containers, so the host never needs a toolchain.

- Docker 29+ with Compose v2.24+ (tested on Docker 29.5.3, Compose v5.1.4)

## Setup

On a fresh clone:

```sh
git clone <this repo> mealplanner-milly
cd mealplanner-milly
cp .env.example .env
docker compose up
```

That's it. The first boot takes a few minutes: the `app` container installs
Composer and npm dependencies, generates `APP_KEY`, builds the front-end assets,
waits for MySQL and runs the migrations. Watch it happen in the log.

When you see `ready on http://localhost:8000`, open it. You should get the Plan
page, with working navigation to Settings and back.

> On **Linux** hosts, set `APP_UID` and `APP_GID` in `.env` to your own `id -u` and
> `id -g` first, so the files the container writes stay editable. Docker Desktop on
> macOS ignores them.

If you change `DB_DATABASE`, `DB_USERNAME` or `DB_PASSWORD`, do it **before** the
first boot. MySQL only reads them when its data volume is new; otherwise run
`docker compose down -v` and start over.

## Commands

Everything runs inside the containers. `make <target>` is a wrapper — the plain
`docker compose` command is listed beside it, and `make` on its own lists them all.

| Task | Make | The command it runs |
| --- | --- | --- |
| **dev** — start app, db and scheduler | `make dev` | `docker compose up` |
| **test** — run the Pest suite | `make test` | `docker compose exec app php artisan test` |
| **lint** — check formatting | `make lint` | `docker compose exec app ./vendor/bin/pint --test` |
| **build** — build front-end assets | `make build` | `docker compose exec app npm run build` |
| install dependencies | `make install` | `docker compose exec app composer install` and `… npm ci` |
| fix formatting | `make format` | `docker compose exec app ./vendor/bin/pint` |
| all three checks | `make check` | lint, then test, then build |
| start in the background | `make up` | `docker compose up -d` |
| stop (keeps the data) | `make down` | `docker compose down` |
| follow the logs | `make logs` | `docker compose logs -f` |
| run migrations | `make migrate` | `docker compose exec app php artisan migrate` |
| drop and re-migrate | `make fresh` | `docker compose exec app php artisan migrate:fresh` |
| a shell in the app container | `make shell` | `docker compose exec app bash` |
| a MySQL prompt | `make db` | `docker compose exec db mysql …` |
| rebuild assets on change | `make watch` | `docker compose exec app npm run watch` |

`make test`, `make lint` and `make build` use `docker compose exec`, so start the
stack first (`make up`). Inside the container the same checks are available as
`composer test`, `composer lint`, `composer format` and `composer build`.

Front-end assets are built once on first boot, so nothing needs to be running for
the app to work. While editing CSS or JS, `make watch` rebuilds them on save —
refresh the browser to pick them up. There is no Vite dev server and no extra
published port, so the stack doesn't collide with other projects.

## How it's wired

Three services in [`compose.yaml`](compose.yaml):

| Service | Image | What it does |
| --- | --- | --- |
| `app` | built from `Dockerfile` — PHP 8.4, Apache, Node 22 | Serves the web UI on `http://localhost:8000`, and is where every command runs |
| `db` | `mysql:8.4` | The database. Data lives in the named volume `db_data` |
| `scheduler` | the same image as `app` | Runs `php artisan schedule:work` in the household time zone |

`app` and `scheduler` reach the database at the hostname **`db`** over the Docker
network. MySQL's port is deliberately not published to the host: use `make db`.

The web port binds to all interfaces, so phones and the kitchen tablet on the home
LAN can reach it — which is also why it must not be exposed beyond the LAN.

The project directory is bind-mounted into both PHP containers, so an edit on the
host shows up on the next request. `node_modules` is the exception: it lives in a
named volume, because Vite's native binaries differ between macOS and the container.

### The scheduler and time

The app keeps two clocks apart:

- **It computes and stores in UTC.** `config('app.timezone')` is fixed at `UTC` and
  is deliberately not read from the environment, so every timestamp in MySQL is an
  absolute instant. A `.env` that disagreed with the data would quietly
  reinterpret every row already stored.
- **The household's own time zone is a setting.** The `time_zone` row in `settings`
  (default `America/Toronto`) is what pages render times in, and what the scheduler
  fires on, so "7:00 pm the evening before shopping" means 7:00 pm in the kitchen.
  It is editable on the Settings page (MM-4).

Laravel reads `app.schedule_timezone` when it builds the schedule. `config/app.php`
seeds that from `HOUSEHOLD_TIMEZONE` in `.env` — the fallback for before the
database can be read — and `AppServiceProvider` then replaces it with the
`time_zone` setting, so changing the time zone in Settings moves the reminders with
it. `HOUSEHOLD_TIMEZONE` also sets the containers' clocks, so logs read locally.

Dates that are *calendar* dates — a plan's nights, a shopping date, meal history —
are `date` columns, not timestamps, so they cannot slide a day when a zone is
applied. `HouseholdSettings::at('18:00', $date)` turns a stored time plus a date
into a real moment in the household's zone.

Scheduled work is declared in `routes/console.php`; MM-9 and MM-13 add the real jobs.

### The database

`php artisan migrate` runs on every boot of `app`, followed by
`HouseholdDefaultsSeeder`, which installs the starting settings and the weekly cook
schedule from `docs/decisions.md`. That seeder only ever *adds*, so a value the
household has since changed on the Settings page survives a restart.

Alongside Laravel's own tables (`sessions`, `cache`, `cache_locks`, `jobs`,
`job_batches`, `failed_jobs`, `migrations` — the session, cache and queue drivers
are database-backed) the household's tables are:

| Table | What it holds |
|---|---|
| `settings` | One row per household setting, value as JSON |
| `cook_schedule_nights` | The normal week: seven rows of who cooks and how long |
| `recipes` | The recipe vault |
| `bulk_ingredients`, `bulk_ingredient_recipe` | Packs worth splitting, and which recipes share them |
| `recipe_prep_steps` | Upstream prep, with how many hours ahead it happens |
| `ingredients` | What a recipe **or** a kitchen project needs (polymorphic) |
| `kitchen_projects` | Recurring projects, their cadence and what they produce |
| `freezer_items` | The freezer stash and its portion counts |
| `kid_backup_foods` | The guaranteed-safe backups to keep stocked |
| `plans`, `plan_nights` | One plan per shopping window, and its nights |
| `plan_grocery_items` | The grocery checklist, including what's been ticked |
| `meal_history` | What we actually cooked, and when |

There is no `users` table: there is no login.

`make fresh` rebuilds all of it from scratch. `docker compose exec app php artisan
db:seed` additionally loads `ExampleDataSeeder` — the Bulgogi/tacos/chili sample
set from `AppPlan.md`, useful in development. The household's own recipes are
loaded by MM-5, not by a seeder.

Tests run against a **separate database** on the same server, `<DB_DATABASE>_test`
(so `milly_test` by default), created the first time the `db` volume initialises.
`phpunit.xml` selects it through the `mysql_testing` connection, and
`tests/TestCase.php` refuses to run if the target database name doesn't end in
`_test`. That means the suite exercises real MySQL 8.4 — not SQLite — and can never
touch the household's data.

**One test run at a time.** There is a single `_test` database, and `RefreshDatabase`
migrates it fresh for each test, so two runs at once (a second terminal, or
`--parallel`) truncate each other's tables and fail in ways that look like real
bugs. Wait for a run to finish before starting another.

## Layout

```
app/Livewire/            Livewire page components (Plan, Recipes, Kitchen, Settings, the editors)
app/Planning/            The meal picker: one class per rule, no database (MM-6)
app/Grocery/             The grocery list: the merge, the sections, the text (MM-7)
app/Review/              What the plan page shows and says about one night (MM-8)
app/Vault/               What retiring or removing a recipe does to a plan (MM-15)
app/Settings/            HouseholdSettings: every setting's default in one place
app/Console/Commands/    milly:plan and milly:groceries
config/                  Laravel config; livewire.php, database.php and app.php are tweaked
database/migrations/     Laravel's own tables, then the household's (MM-3 onwards)
docker/                  Dockerfile support: Apache vhost, php.ini, entrypoint, MySQL init
resources/views/
  layouts/app.blade.php  The shared shell: head, header, nav, footer
  components/            Blade components (navigation, page-heading, buttons, form fields, panels)
  livewire/              The page templates
routes/web.php           / redirects to /plan; the five nav pages and five editors
routes/console.php       Where scheduled work gets declared
tests/Unit/              No framework, no database. Planning logic goes here
tests/Feature/           Boots the app and hits MySQL
compose.yaml             app, db, scheduler
Makefile                 The wrappers listed above
```

**`/plan` is the page the household lives in.** It shows one shopping window — each
night's date, cook, time available, dinner and kid off-ramp — and under it the
grocery list with checkboxes that both phones share. A night can be re-rolled,
locked, given a dinner by hand, handed to a different cook for that date only or
marked a night off; a night that has gone by is read-only. It refreshes itself
every ten seconds, so the other phone's ticks arrive without a reload.

## Troubleshooting

**The first boot seems stuck.** It is installing dependencies. `make logs` shows
progress; expect a few minutes.

**`make test` says "no such container".** The stack isn't running. `make up` first.

**`Unknown database 'milly_test'`.** The db volume was created before the init
script existed, or you renamed `DB_DATABASE` afterwards. `docker compose down -v &&
docker compose up` recreates it.

**Vite manifest not found.** Assets were never built. `make build`.

**`Bind for 0.0.0.0:8000 failed: port is already allocated`.** Something else has
port 8000. Set `APP_PORT` in `.env` to a free port and `docker compose up -d` again.

**Changes to `.env` don't take effect.** `docker compose restart app scheduler` —
and remember compose itself reads `.env` for ports and credentials, so changes
there need `docker compose up -d` again.
