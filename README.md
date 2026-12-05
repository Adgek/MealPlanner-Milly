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
  life and the low-stash warning — and how the picker leans (MM-22): how soon a
  favourite comes back round, how much time she has on her own, whether the freezer
  is kept for her solo nights and 15-minute nights, and the household's walk round
  the store, which the grocery list follows.
- **The vault and the inventories**: **Recipes** (`/recipes`) for the recipes, their
  ingredients, their upstream prep and their bulk packs; **Kitchen** (`/kitchen`) for
  the recurring projects and the freezer stash; **Kid foods** (`/kid-foods`) for the
  backup inventory. Each list page is also where something gets retired or removed.
- **Planning a window**, from a terminal: `php artisan milly:plan` picks each night's
  dinner for the next shopping window — matching who is cooking and how much time
  they have, narrowing a solo night (and printing the time it narrowed it to), holding
  a freezer portion (on her solo nights, whatever her cap, and on 15-minute nights),
  and pairing two dinners that share a bulk pack inside its fridge life (MM-11), so
  Monday's bulgogi says *"Ground beef: use half, put the rest back raw for White Boy
  Tacos on Tue 8 Dec."* — and says why a night came out empty, beside your own reason
  for a night you changed. A hand-picked dinner past the fridge life is kept, and the
  first night says to freeze the second half instead.
- **The grocery list**, from a terminal: `php artisan milly:groceries` merges the
  window's ingredients (`1 lb + 1 lb` becomes `2 lb`, and a split pack reads
  `Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)`), adds the kid backup foods,
  keeps the pantry basics in a short "check you have" section, and warns when the
  list has moved since the shop — in `--text`, the version MM-9 will post, too.
- **Reviewing the window on a phone**, on **Plan** (`/plan`, MM-8): each night's date,
  cook, time, dinner and kid off-ramp; re-roll a night, lock it, hand-pick its dinner,
  change who cooks or the time, or mark it a night off — and the grocery list under it
  follows every change. A hand-picked dinner may repeat a meal already on the window; a
  freezer meal with no portion left is not offered, and a meal taken out of the vault is
  refused in words (MM-19). Both phones on home wifi see the same ticks, and a change made
  after the shop gets a warning. Not yet tried on two real phones.
- **Kitchen projects and the freezer stash** (MM-12): when a project's "every X days"
  comes round (or it has never been done), the next plan puts it on the prep block in
  that window and its ingredients on that shop's list — `Carrots — 500 g (Mon prep: Big
  batch minestrone)`. On `/plan`, tap **Done** when it is made: the date is recorded and
  its portions go in the freezer count, once, however many phones tap it. Under the prep
  block, the freezer stash counts, with any meal at or under the low-stash warning in
  Settings (2 portions to start) flagged — and its project goes on the next prep block
  planned, ahead of its cadence. `milly:plan` says which projects went on the block.
- **The shopping-day post** (MM-9): the evening before each shop, the plan goes to the
  household Slack channel: each night's dinner, who cooks, how long they have, the kid
  off-ramp, the grocery list, and a link to `/plan`. It goes out once per shop, however
  often the scheduler runs, and a post Slack never confirmed can be re-sent on purpose with
  `--resend`. The link opens on home wifi, not on mobile data. Nothing has
  been posted to a real channel yet: that check is the household's (see
  [Slack](#the-shopping-day-post-slack)).
- **The kitchen dashboard** for the tablet by the fridge (`/dashboard`, MM-14): tonight's
  dinner, who is cooking and how the kids get fed, in letters you can read across the
  room; the rest of the week, with the shops marked; what to prep or thaw today and
  tomorrow ("Soak the beans — start by 6:00 pm, for Chili tomorrow"); the next shop and
  prep block; the projects on that prep block, done or not, and the freezer stash. Nothing to tap and nothing
  to sign in to: it redraws itself every 30 seconds, rolls over to the new day at
  midnight, and reloads itself if the app was down. Open it on the tablet in the
  browser's full-screen or kiosk mode with the screen set to stay awake. Not yet tried on
  the real tablet.

Not here yet:

- **The daily dinner and prep reminders in Slack** (MM-13) and the **alert when a post
  never went out** (MM-10) are ahead. The prep and thaw rule MM-13 will post is already
  the one the dashboard shows.
  The only scheduled job today is the shopping-day post.
- **A low freezer meal in Slack.** The stash is flagged low on `/plan` and the tablet,
  and its project goes on the next prep block, but nothing posts it (MM-13's reminders
  are where it would go).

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
| preview the Slack post, sending nothing | — | `docker compose exec app php artisan milly:post-plan --dry-run` |
| send the plan now, for testing | — | `docker compose exec app php artisan milly:post-plan --now` |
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

## The shopping-day post (Slack)

`milly:post-plan` posts the plan and the grocery list for a shop to the household
channel (MM-9). Posting is outbound only: the bot calls Slack over HTTPS, so the home
machine needs no inbound connection.

**What goes out, and when.** The evening before each shop, at `plan_post_time` (7:00 pm
by default, on the Settings page), the scheduler posts the window that shop covers: the
window is planned first if it has not been, and then each night's dinner, cook, time and
kid off-ramp, the list, and the link to `/plan`. The check runs every minute, so a
scheduler that was off at 7:00 pm posts as soon as it is back, even on the morning of the
shop, as long as the shop's own time (Settings → Shopping days) has not come. Each shop is
posted once: a record of the post is kept in `shopping_day_posts`, so a second run, or a
retry, cannot send it again. If the wifi is down at 7:00 pm and Slack cannot be reached,
nothing was sent, and the next minute tries again.

**Setting it up.** Once, by a person:

1. At <https://api.slack.com/apps>, create an app, and under *OAuth & Permissions* add the
   `chat:write` bot scope. Install it to the workspace and copy the **Bot User OAuth
   Token**, which starts with `xoxb-`.
2. In Slack, invite the bot to the household channel: `/invite @` followed by the bot's name.
3. In `.env`, paste the token into `SLACK_BOT_USER_OAUTH_TOKEN`, and name the channel in
   `SLACK_BOT_USER_DEFAULT_CHANNEL`. **Quote the channel**, as in `"#meal-plan"`: an
   unquoted `#` starts a comment in `.env`, and the channel would be read as empty.

Laravel reads `.env` on each run, so nothing needs restarting. Until the token is real,
every command that would post says so in one sentence and sends nothing.

**Trying it.** `--dry-run` prints the post exactly as it would be sent, and needs no token.
`--now` sends the next window's plan at once, and `--shopping-date=YYYY-MM-DD` sends the
one for a named shop. A shop that has been posted is refused with a sentence. A test post
with `--now` uses up that shop's one post, so test on a channel and a shop you don't need.

**When the post never arrived.** If Slack took the request but never answered (a timeout),
or the machine stopped halfway, the app cannot know whether the post landed, so it does not
send it again on its own. Every run then says so, and names the command. Look in the
channel. If the plan is not there:

```sh
docker compose exec app php artisan milly:post-plan --shopping-date=2026-01-11 --resend
```

with the shop's date. It asks you to confirm the plan is missing from the channel, and only
then sends it. It never re-sends a post Slack confirmed, and it waits two minutes after a
post started, in case it is still on its way. The runs' messages are in
`storage/logs/post-plan.log`.

**The link opens on home wifi, not on mobile data.** The plan page is on the home network
(see `docs/decisions.md`, MM-1), so the link in the post works from a phone on the home
wifi and nowhere else. The link is built from `APP_URL` in `.env`, so set that to the
machine's LAN address (for example `http://192.168.1.50:8000`) before the household uses
the post. Left as `http://localhost:8000`, the link points at the phone itself.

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

Scheduled work is declared in `routes/console.php`. The shopping-day post is there
(`milly:post-plan`, every minute, see [the Slack section](#the-shopping-day-post-slack));
MM-13 adds the reminders.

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
app/Livewire/            Livewire page components (Plan, Recipes, Kitchen, Settings, the editors, KitchenDashboard)
app/Planning/            The meal picker: one class per rule, no database (MM-6)
app/Grocery/             The grocery list: the merge, the sections, the text (MM-7)
app/Review/              What the plan page shows and says about one night (MM-8)
app/Vault/               What retiring or removing a recipe does to a plan (MM-15)
app/Settings/            HouseholdSettings: every setting's default in one place
app/Console/Commands/    milly:plan, milly:groceries and milly:post-plan
app/Slack/              The shopping-day post: when it is due, its text, the Slack call (MM-9)
app/Reminders/           What to prep or thaw on which day, and when the next shop and prep block are (MM-14)
app/Dashboard/           Everything the kitchen dashboard shows, read in one go (MM-14)
config/                  Laravel config; livewire.php, database.php and app.php are tweaked
database/migrations/     Laravel's own tables, then the household's (MM-3 onwards)
docker/                  Dockerfile support: Apache vhost, php.ini, entrypoint, MySQL init
resources/views/
  layouts/app.blade.php  The shared shell: head, header, nav, footer
  layouts/kiosk.blade.php The tablet's shell: no chrome, dark, reloads itself after an error (MM-14)
  components/            Blade components (navigation, page-heading, buttons, form fields, panels)
  livewire/              The page templates
routes/web.php           / redirects to /plan; the six nav pages and five editors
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

**`/dashboard` is the page the tablet keeps open** (MM-14). Tonight, the rest of the
week, the prep and thaws due today and tomorrow, the next shop and prep block, the
projects that are due and the freezer stash, sized for a 1280×800 landscape screen
read from across the room. It has nothing to tap, redraws itself every 30 seconds,
and reloads itself once the app answers again after an outage. On the tablet: open
`http://<the home machine>:<APP_PORT>/dashboard`, switch the browser to full screen or
kiosk mode (or add it to the home screen), and set the screen never to sleep.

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
