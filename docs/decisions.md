# Decisions

Shared context for every ticket. Read this together with `AppPlan.md`. When a ticket makes a decision that other tickets need, add it here.

## Decided

- **We build a custom app.** We don't use a spreadsheet or a no-code tool.
- **Household values live in Settings, not in code.** This covers who cooks each night, how much time there is, shopping days and times, the prep block, dinner time and reminder times. Each value has a starting default and can be changed on the Settings page (MM-4).
- **The tech stack, hosting, data storage, messaging and dashboard device are decided.** See "Tech decisions" below. MM-1 is done, so app code can start (MM-2).

## Tech decisions (answered by the household in MM-1)

| # | Question | Answer | Why |
|---|---|---|---|
| 1 | Language and framework | **Laravel** (PHP) | The household asked for Laravel; one framework covers the pages, the commands and the timed jobs. |
| 2 | Data storage | **MySQL**, running in the same Docker setup | Asked for by the household; a real server database that the app container talks to over the Docker network. |
| 3 | Hosting | **Local Docker on a machine at home** | Asked for by the household; no cloud bill and no account to manage. The trade-off is that the machine has to stay on, and the app is only reachable at home. |
| 4 | Group chat | **Slack** | Asked for by the household; the bot posts with a token over HTTPS, so it works from home with no inbound connection and no SMS carrier registration. |
| 5 | Kitchen dashboard device | **A spare tablet showing a full-screen web page** | Asked for by the household; hardware they already own, and it shows the same web app as the phones. |
| 6 | Login | **None for now** | Asked for by the household. It only works because the app stays on the private home network, so nothing is exposed to the internet. Revisit this if the app is ever reachable from outside (see "Open, not blocking"). |

### What follows from those answers

- **The app is private-network only.** Publish the web port to the home LAN and **do not port-forward it or put it on a public hostname** while there is no login. Plain HTTP on the LAN is fine; no public certificate is needed.
- **Outbound still works.** Slack posts, and any outside "missed post" check (MM-10), only need outbound HTTPS, which a home machine has.
- **Links in Slack posts only open at home.** The plan-page link (MM-9) points at a LAN address, so it works on home wifi and not on mobile data.
- **The tablet needs no sign-in.** It just opens the dashboard URL full-screen, so MM-14 does not need a "stays logged in" story.

### Derived defaults (MM-2 confirms or changes these)

These are not household answers; they are the small choices Laravel and Docker imply. MM-2 may change them, and should record what it picked.

- **Containers:** Docker Compose with `app` (PHP + web), `db` (MySQL 8.4) and `scheduler`. MySQL data lives in a named volume.
- **Scheduler:** Laravel's own scheduler, in the `scheduler` container, running in the household time zone. This is the scheduler MM-9 and MM-13 should use.
- **Queues:** the database queue driver, so nothing extra has to run.
- **Pages:** Blade, plus Livewire where a page needs to update by itself (the shared grocery checkboxes in MM-8, the self-refreshing dashboard in MM-14).
- **Tests, lint, format:** Pest (or PHPUnit) and Pint, run inside the container.
- **Data access:** Eloquent models with factories and seeders, instead of hand-written query functions.
- **Import (MM-5):** a YAML or JSON file loaded by an `artisan` command. *Changed in
  MM-29:* recipes come in as one JSON file per recipe, uploaded on `/recipes`; there is
  no artisan import (MM-5 closed without one). See "What MM-29 added".
- **Backups (MM-10):** a nightly `mysqldump` on a schedule, written outside the container and copied off the machine.

**Already on the dev machine** (checked in MM-1): Docker 29.5.3, Docker Compose v5.1.4, PHP 8.4.8, Composer 2.8.9, plus Node and pnpm for Laravel's asset build. MM-2 should not need new tooling.

### What MM-2 actually built

The skeleton is in place. The derived defaults above all held, with the specifics below. See the [README](../README.md) for the commands and `AGENTS.md` for the conventions.

| Choice | What MM-2 picked | Why |
|---|---|---|
| Versions | Laravel 13 on PHP 8.4, Livewire 4, Pest 4, Pint 1 | Current stable; PHP 8.4.8 is what the machine has. |
| `app` container | `php:8.4-apache` (Apache + mod_php), with Node 22 added | One process serves the pages, so "PHP + web" is a single service. Node is in the image so the asset build also runs in the container and the host needs only Docker. |
| `scheduler` container | The same image, running `php artisan schedule:work` (*changed in MM-10:* `docker/scheduler.sh`, `schedule:run` once a minute, see "What MM-10 added") | Nothing to keep in sync between two images. It waits for `app` to be healthy, so installs and migrations happen exactly once. |
| Published ports | **Only** the web port (`APP_PORT`, default 8000) | MySQL stays on the Docker network, as decided. Nothing else needs publishing, so the stack can't collide with another project's ports. |
| Asset tooling | **npm**, not pnpm | npm ships with Node, so the image needs nothing extra and there is one lockfile (`package-lock.json`) that the container and the host agree on. |
| Hot reloading | None. `npm run watch` (`vite build --watch`) instead | No Vite dev server means no second published port and no HMR setup; save a file, refresh the page. |
| `node_modules` | A named volume, not the bind mount | Vite's native binaries differ between macOS and the Linux container; each keeps its own copy. Everything else is bind-mounted, so edits apply immediately. |
| First boot | The container entrypoint creates `.env`, installs, generates `APP_KEY`, builds assets and migrates (*changed after MM-38:* on every start it also reinstalls dependencies whose lockfile is newer than the install, and rebuilds the assets when anything in `package.json`, `package-lock.json`, `vite.config.js`, `resources/` or `app/` is newer than `public/build/manifest.json`; `make refresh` runs the same steps in a running container, and `make update` pulls first) | Makes `docker compose up` on a fresh clone genuinely one command. It is idempotent, so restarts are cheap. Checking only for a missing build kept the pre-MM-34 CSS after a pull, so the redesign never showed on a machine that had run before it. |
| Test database | Real **MySQL 8.4**, in a companion `<DB_DATABASE>_test` database (the `mysql_testing` connection) | Not SQLite: migrations and planning queries get tested against the engine that actually runs them. `tests/TestCase.php` refuses any database whose name doesn't end in `_test`, so a test run can't touch household data. |
| Livewire components | Class-based (`app/Livewire/*.php` + `resources/views/livewire/*.blade.php`) | Livewire 4 defaults to single-file components with a `⚡` in the filename. A plain class is easier to unit-test and keeps filenames ASCII. Set in `config/livewire.php`. |
| Tables created | Laravel's own only: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | The session, cache and queue drivers are all database-backed, so these have to exist. **No `users` table and no auth scaffolding** — MM-1 chose no login. No household tables: MM-3 adds those. |
| Slack settings | `SLACK_BOT_USER_OAUTH_TOKEN` and `SLACK_BOT_USER_DEFAULT_CHANNEL` in `.env`, read by `config/services.php` (*changed in MM-31:* the token stays in `.env`; the channel is a setting on `/settings`, and the `.env` channel is only its fallback, see "What MM-31 added") | Laravel's own Slack notification channel already expects these names, so MM-9 can use it without rewiring. Placeholders only in `.env.example`. |
| Time zone | `APP_TIMEZONE` in `.env` sets Laravel's zone and both containers' clocks | One knob. `config/app.php` shipped with `'UTC'` hard-coded; MM-2 made it read the env var. |
| Scripts | A `Makefile` of thin wrappers, plus the same checks as `composer test` / `lint` / `format` / `build` inside the container | The README lists the plain `docker compose` command beside each target, so nothing depends on `make`. |

### Data model (decided in MM-3)

The tables, the models and the starting settings exist. Other tickets read and write
through Eloquent models in `app/Models`, and every entity has a factory.

- **Times are stored in UTC; the household time zone is applied on the way out.**
  `config('app.timezone')` is fixed at `UTC` and is deliberately *not* read from the
  environment, so every timestamp in MySQL is an absolute instant.

  This **changes what MM-2 recorded.** MM-2 set `APP_TIMEZONE=America/Toronto`, which
  made Eloquent write local wall-clock times into timestamp columns — two rows an
  hour apart can compare equal across a DST change, and the stored value means
  nothing without knowing the zone that wrote it. The household's time zone is now
  the `time_zone` **setting** instead, which is also where AGENTS.md says household
  values belong.

  What this means for later tickets:
  - **Displaying a time** applies `HouseholdSettings::timeZone()`. A page that prints
    a raw timestamp shows UTC and will be wrong by the offset.
  - **The scheduler** already fires on the household clock: Laravel reads
    `app.schedule_timezone`, `config/app.php` seeds it from `HOUSEHOLD_TIMEZONE` in
    `.env`, and `AppServiceProvider` replaces that with the `time_zone` setting. So
    `->dailyAt('15:00')` in MM-13 means 3:00 pm in the kitchen, with no extra work.
  - **A night is a calendar date, not an instant.** Plan nights, shopping dates and
    meal history are `date` columns, so they cannot slide a day when a zone is
    applied. `HouseholdSettings::at('18:00', $date)` turns a stored time plus a date
    into a real moment.

- **Settings are one row per value, with the value as JSON.** A setting can be a
  string, a number or a structure (the two shopping windows) without a migration per
  shape. Read through `App\Settings\HouseholdSettings`, which holds each setting's
  default in one place and returns typed values. Note that MySQL normalises JSON
  object key order, so don't depend on it.

- **The weekly cook schedule is seven rows,** in `cook_schedule_nights`, not a
  setting — each night is read and edited on its own. A plan night *copies* its cook
  and time from the schedule rather than joining to it, so editing the normal week
  never rewrites a plan that is already out. The one-off override for a single date
  lives on the plan night.

- **Enum columns are strings cast to PHP enums** (`app/Enums`), not MySQL `ENUM`s, so
  adding a case doesn't need a migration. `EffortTier` deliberately serves both sides
  of the picker's match: on a recipe it is the effort demanded, on a night it is the
  time available.

- **Ingredients are one polymorphic table** shared by recipes and kitchen projects,
  because the grocery list combines both and merging them is then one query. The
  trade-off: polymorphic relations carry no foreign key, so the two parent models
  delete their ingredients in a model event rather than relying on MySQL to cascade.

- **Store sections are free text,** not an enum: they depend on the household's store,
  which makes them data rather than code.

- **The grocery checklist is stored, not recomputed.** Both phones have to see the
  same ticks, and a re-roll must not rewrite the list someone is standing in the shop
  with.

- **The starting settings are seeded on every boot, and only ever added.**
  `HouseholdDefaultsSeeder` runs from the container entrypoint after `migrate` and
  uses `firstOrCreate`, so a value the household has changed survives a restart.
  `ExampleDataSeeder` holds the sample recipes from `AppPlan.md`; it is for
  development, and is not the household's data (MM-5 loads that).

### What MM-4 added (the Settings page)

Every value above is now editable at `/settings`, as one Livewire form
(`app/Livewire/Settings.php`). Other tickets keep reading through
`HouseholdSettings` and `CookScheduleNight` and need no awareness of the page.

- **The two cooks have names.** `cook_names` is a new setting: one structure keyed
  by `CookAssignment` value, starting as the placeholders "Me" and "Partner".
  Anything that shows a cook to a person goes through
  `HouseholdSettings::cookLabel()`, which returns the household's name for `me` and
  `partner` and the enum's own label for `together` and `nobody`, because those two
  are not people. Renaming a cook in Settings therefore renames them on the plan
  (MM-8), in the Slack posts (MM-9) and on the dashboard (MM-14).

- **The page writes both stores in one transaction** — the `settings` rows and the
  seven `cook_schedule_nights` rows — so a half-applied week is not a state the
  household can land in. A save that fails validation writes nothing at all.

- **Times are normalised to `"HH:MM"` before they are stored** (`App\Settings\TimeOfDay`).
  A typed "9:00" or a browser's "17:30:00" would each be read differently by
  `HouseholdSettings::at()` and by the scheduler, so there is one stored shape and
  one place that enforces it.

- **The prep block stays a single weekly block,** as MM-3 shaped it: one weekday
  plus a start and an end, validated to end after it starts. A household that wants
  two prep blocks in a week needs the setting to become a list, like
  `shopping_times` — a data-shape change other tickets read, so it belongs in its
  own ticket rather than in the page.

- **What validation refuses:** no shopping day at all (every plan window is derived
  from a shop), the same shopping day listed twice, a time that is not a time, a
  prep block that ends before it starts, a time zone PHP does not know, an unnamed
  cook, and a raw-split fridge life outside 1–14 days. A low-stash warning of `0`
  is allowed, and means "never warn".

- **Changing a setting affects the next plan, not the dinners already planned.** A
  plan copies its cook and its time budget when it is made (above), so this needed no
  new mechanism, and `SettingsPageTest` pins it down. **Qualified in MM-22:** three
  things are worked out on read, so a save reaches a plan already out at once without
  changing any dinner: the cooks' names, the aisle order, and the capped time beside a
  solo night's dinner. See "What MM-22 added".

### What MM-6 added (the meal picker)

The picker is in `app/Planning`. Every rule is a class that can be constructed with
plain values and called with no database and no framework boot, so the parts that
will be "wrong in a way nobody notices until dinner" are unit-tested on their own
(AGENTS.md). `MealPlanner` is the one door other tickets use; the classes behind it
(`ShoppingCalendar`, `WeeklyCookSchedule`, `NightBrief`, `NightPicker`,
`WindowPicker`, `MealPool`, `SeededRandom`) are where the rules actually live.

- **`MealPlanner` is the API the rest of the app calls.** MM-7, MM-8, MM-9, MM-11,
  MM-12 and MM-14 should go through it rather than re-deriving any of this:
  `nextWindow()`, `currentWindow()`, `windowFor()`, `planFor()`, `planWindow()`,
  `previewWindow()`, `picksFor()`, `rerollNight()`, `lockNight()`, `unlockNight()`,
  `chooseMeal()`, `setOverride()`, `clearOverride()` and
  `recordPastNightsAsCooked()`. A `Pick` is what a page or a message renders: the
  night, what was chosen, and why — `describe()` for the dinner,
  `explain(HouseholdSettings::cookLabel(...))` for the words underneath it.

- **A window is a span of calendar dates, and the shop's time is not part of it.**
  `ShoppingCalendar` derives "the next day through the next shopping day,
  inclusive" from the household's shopping **days** only. With the defaults, a
  Sunday shop covers Mon–Wed and a Wednesday shop covers Thu–Sun. A shop never
  covers the night of the shop before it, and any date produces a sensible window,
  so an unplanned mid-week shop still works. MM-9 needs the shopping *time* to know
  when to post; nothing about which nights a shop feeds depends on it.

  There is **no weekday name anywhere in the picker.** Change the setting to Tuesday
  and Friday and the windows follow.

- **The shopping days come back in weekday order, Monday first (MM-16).**
  `HouseholdSettings::shoppingTimes()` sorts by `Weekday::isoNumber()`, the same
  order `CookScheduleNight::week()` comes back in, so the app has one notion of
  week order. The order is settled on **read**, not on save: the Settings page
  appends a new trip where the household added it, and the rows already stored are
  unsorted — the starting defaults themselves are stored Sunday-then-Wednesday —
  so reading in order fixes what is in the database today and the stored shape,
  a list of `['weekday' => ..., 'time' => ...]`, needed no migration. Readers can
  rely on it rather than re-sorting: MM-6 derives each window from this list, MM-9
  and MM-13 "the evening before the shop". `ShoppingCalendar` still sorts the ISO
  day numbers it is constructed with, because a caller can hand it any list.

- **One night has one dinner, across every plan there is.** Changing the shopping
  days moves where the windows fall, so the plan already out can still claim
  nights that now belong to the window being planned. `planWindow()` takes those
  nights off the older plan — the shop that will buy the food wins — narrowing that
  plan's stored window to what it has left and deleting it outright if nothing is
  left. A night that has already gone by stays with the plan that fed it.

  **The night itself moves; it is not thrown away and built again.** The lock, the
  one-off override, the dinner and the freezer portion it holds belong to the
  night, not to the shop that paid for it — a lock survives a re-plan, so it
  survives the shopping days moving under it. The only night given up is one the
  new plan already has a row for, and then it is the duplicate that goes, with its
  portion handed back to the stash.

  MM-9's daily reminder and MM-14's dashboard can therefore read
  `plan_nights.date` and expect one row. Before this they could get two dinners
  for one night with no way to choose, and `recordPastNightsAsCooked()` wrote a
  history row for each.

- **Three more settings, not constants.** `variety_lookback_days` (21),
  `partner_solo_effort_cap` (15-min chaos) and
  `freezer_meals_on_chaos_nights_only` (true; MM-18 renamed it
  `freezer_meals_on_solo_or_chaos_nights_only` and changed what the gate reads, see
  "What MM-18 added"). `PlanningRules::fromSettings()`
  reads them, and the picker takes them as plain values so a rule can be tested at
  a setting the household hasn't chosen. MM-22 put all three on the Settings page,
  under "How dinners are picked" (see "What MM-22 added").

- **A solo night narrows the time available, never widens it.** A 60-minute
  Saturday that my partner is on her own for is still a 15-minute night, so she
  gets her quick meals or a freezer portion. That is `partner_solo_effort_cap`
  doing the narrowing, not a rule about Saturdays.

- **The freezer stash is counted, and a reservation says so itself.** A planned
  freezer meal holds one portion for as long as it is planned; a re-roll or a
  hand-picked replacement releases it. The holding is recorded on the night
  (`plan_nights.holds_freezer_portion`), not inferred from "the selection is a
  freezer item", and that flag is what a release is conditional on. So releasing a
  night twice, releasing a row a factory or an import wrote, or releasing a night
  that never reserved cannot move the count. `MealPlanner` is the only thing that
  takes a portion out; `PlanNight::releaseFreezerPortion()` the only thing that
  puts one back.

  `MealPool` is the ledger *within one roll* — it is what stops two nights of the
  same window spending the last portion — but it is in memory and lives only as
  long as the call. The durable count is `freezer_items.portions_left` plus the
  flag on the night.

  **Deleting a plan releases what its nights were holding**, in a `deleting` event
  on `Plan`. It has to be the parent: `plan_nights.plan_id` cascades in MySQL, so
  no `deleting` event on `PlanNight` can ever fire. A night that has gone by is
  not released, there or anywhere — `PlanNight::hasPassed()` is the one definition
  of the fence, and a portion on a night that has passed was eaten.

- **"Nothing fits" is a stored outcome, not a failure.** `NightSelection` gained a
  `NothingFits` case, and the rest of the plan still goes ahead. Nobody nights are
  not a failure either: they get no recipe on purpose.

  **A night nothing fitted is tried again on the next plain plan run**
  (`PlanNight::needsPicking()`). The reason it carries is advice — "add a quick
  recipe she likes", "restock the freezer" — so taking the advice has to be
  enough; before this only `--replan` filled the night, and that re-rolled every
  other unlocked night with it. The dead end is not a decision worth keeping,
  because what made it a dead end is exactly what the household has just changed.
  Nights that did fit are untouched, and a locked dead end stays as it is.

  `PlanNight::isPlanned()` still counts "nothing fits" as planned: it is the
  question "has the picker had a go", which is how a page tells "the rules ruled
  everything out" from "nobody has planned this yet".

  **The reason is stored as counts and worded on the way out.**
  `plan_nights.pick_reason` holds what the picker rejected and why
  (`App\Planning\NothingFitsReason`); `Pick::explain($cookLabel)` turns it into a
  sentence. It has to work that way round, because wording the reason means naming
  the cook, and the household's name for a cook is a setting they can change
  (MM-4) — a sentence written at pick time would still read "Partner" after she
  had been renamed, in a row nothing could repair. Keeping the cook as an enum
  also keeps `NightPicker` out of the database, which is what lets every rule be
  unit-tested.

  So **anything showing a reason to a person passes `HouseholdSettings::cookLabel(...)`**
  to `Pick::explain()` — MM-8's plan page, MM-9's post, `milly:plan`.
  `plan_nights.pick_note` is the planner's own words about the night ("Kept Chili:
  nothing else fits."), has no cook's name in it, and `explain()` returns it with
  the reason.

- **A re-plan keeps locked nights.** `planWindow(..., replan: true)` rolls every
  night that isn't locked and leaves the locked ones exactly as they are, which is
  what makes the plan page's lock worth having. A lock outranks the picking rules
  too: an override that narrows a locked night — my 60-minute Saturday becoming my
  partner's solo night — keeps the dinner the household asked for.

  **Unless the override leaves nobody cooking.** Then the meal goes and the
  freezer portion comes back, lock and all: a lock says "keep this dinner" and
  `nobody` says there isn't one, and the household typed the second one just now.
  The alternative was refusing the override, which would mean unlocking a night
  before being allowed to say you are eating out, and would leave MM-8, MM-9 and
  MM-14 rendering "Nobody cooking" against a dinner while a portion stayed held
  for a meal nobody would eat. The lock itself stands: a settled night off is
  still settled.

  **A lock keeps a dinner, so a locked night with no dinner keeps nothing**
  (changed in MM-8). The paragraph above leaves exactly that behind — the night
  off took the meal and the lock stayed — and `repickIfNeeded()` then short-
  circuited on "locked and somebody is cooking", so putting the night back on the
  normal week returned a cooking night with nothing to cook, nothing bought for
  it and no re-roll button, because a locked night is offered none. The
  short-circuit now needs a meal to protect.

  **A re-roll re-reads the lock inside its own transaction** (added in MM-8). The
  guard was read off the model the caller handed in, which says what it said when
  their page loaded it, so a lock landing milliseconds earlier on the other phone
  was missed and the dinner it had just settled was rolled away.

- **A night that has gone by is history, and the planner will not touch it.**
  "Until you shop, you can re-roll, lock or swap any night" — and only until then.
  The rule is `CalendarDate::hasPassed()`, asked of a row as
  `PlanNight::hasPassed()`, and it holds on every path:

  - `rerollNight()` and `chooseMeal()` refuse (`PlanningException::pastNight`);
  - `planWindow()` never rolls one, even with `replan: true` or a
    `--shopping-date` pointing at a finished window;
  - its cook and time are never refreshed from the week as it is now — the plan is
    the record of who actually cooked, and the dinner was chosen for that cook;
  - it is never invented. A window that starts in the past (which is what
    `currentWindow()` returns) would otherwise mint a second row for a night
    another plan is already the record of, and nothing could ever fill it;
  - it is never pruned when the shopping days shorten the window, and never
    claimed by another plan. A shorter window does not un-happen a night that was
    cooked, and the plan is the only record that it was;
  - its freezer portion is never handed back, wherever the release comes from.

  Tonight is not the past: the fence falls at midnight on the household's clock,
  so they can still change their mind at 8pm in Toronto where the server already
  says tomorrow.

  Two things depended on this and had nothing enforcing it. Re-rolling a past
  freezer night put a portion back in the stash that was eaten days ago. And
  re-planning a finished window gave its nights new dinners, after which
  `recordPastNightsAsCooked()` recorded both the meal the household ate and the
  one the re-plan invented — three dinners becoming six recipes suppressed for the
  whole lookback.

- **The seed is an argument, not a stored column.** The same seed gives the same
  plan, which is how the tests pin the rules down. Plans deliberately don't
  remember a seed: a re-roll the household asks for should be a genuinely fresh
  roll, not a repeat.

- **Variety is a weighted draw, not a ban.** Every eligible meal gets at least one
  ticket, plus one more for each day since it was last cooked, capped at
  `variety_lookback_days`; a meal never cooked gets the maximum. So a vault the
  household cooked straight through yesterday still produces dinner. **MM-11's
  bulk-buy pairing is a preference and has to work with this**, by leaning on the
  draw rather than overriding it.

  "No meal twice in one window" is the hard rule **for the picker**; being cooked
  recently is only a thumb on the scale. A hand-pick may repeat a meal (MM-19), so the
  rule holds for every draw and gives way to the household's own choice.

- **Meal history is written by `recordPastNightsAsCooked()`, not by planning.**
  Planning a night is not evidence anybody cooked it, so history is recorded once
  the night has passed — which is what the variety weighting reads.

  Its argument is an **instant**, read as the date the household is living in, the
  same as every other "now" the planner takes (`nextWindow()`,
  `currentWindow()`). Only a date-shaped argument — `windowFor()`'s shopping date,
  `HouseholdSettings::at()`'s date — is read without converting. The difference is
  a whole day: 8pm in Toronto is already tomorrow in UTC, so a scheduled
  catch-up passing `now()` after 7pm would otherwise record tonight's dinner as
  cooked before anybody ate it.

  *Changed in MM-21:* the catch-up runs inside `planWindow()`'s transaction and is a
  fixed number of queries. MM-13 does not have to schedule one; see "What MM-21 added".

- **`php artisan milly:plan`** prints the next window from the current data, with
  `--seed`, `--replan`, `--dry-run` and `--shopping-date`. It is the front door
  until MM-8 and MM-9 exist, and after that it is still how you see what the rules
  did and why a night came out empty. Anything it shows a person goes through
  `HouseholdSettings::cookLabel()`.

- **Still out:** nothing from this list. Bulk-buy pairing is in (see "What MM-11
  added"), and kitchen projects are on the prep block (see "What MM-12 added"); they
  change what is bought and the stash count, not the picker's rules.

### What MM-7 added (the grocery list)

The list is in `app/Grocery`. As with the picker, the rules are plain classes over
plain values — `MergeKey`, `IngredientNeed`, `GroceryLine`, `GroceryMerge`,
`GroceryBasket`, `GrocerySectionOrder`, `GroceryListText` — unit-tested with no
database and no framework boot, because a quietly wrong amount is only found out
at the till (AGENTS.md). `GroceryListBuilder` is the one door that touches the
database.

- **`GroceryListBuilder` is the API the rest of the app calls.** MM-8, MM-9,
  MM-11, MM-12 and MM-14 should go through it: **`currentFor()` to show the list
  to somebody**, `textFor()` for the same list as plain text, `listFor()` for the
  stored list exactly as stored, `isStale()` to ask whether it has fallen behind,
  `rebuild()` to make it again, `previewFor()` for what the window asks for
  without storing anything. A `GroceryList` is what a page or a message renders —
  store sections in order, each holding `GroceryLine`s, with the pantry basics as
  a separate section at the end. `GroceryLine::toArray()` is the structured form;
  `GroceryListText::post()` the plain-text one.

- **A list can fall behind without the plan changing.** The planner makes it again
  whenever a dinner changes, but editing a recipe's ingredients or the kid
  off-ramp inventory touches no plan at all — and MM-15 is adding screens for
  exactly that. So the read a page does is `currentFor()`, which makes the list
  again when `isStale()` says the window asks for something else, keeping every
  tick that still means something and stamping the plan so the
  after-the-shop warning still fires. `isStale()` compares what there is to buy —
  not the ticks — and writes nothing, for a caller that would rather warn than
  rewrite. `listFor()` is still there for "the list exactly as it is stored", and
  a window whose last night has gone by is never stale, because nothing can change
  it any more.

- **Two needs merge when the name and the unit match, and never otherwise.** The
  name is compared with its case and spacing ignored, so "Ground beef", "ground
  beef" and "Ground  beef" are one thing. The unit has to match exactly after the
  same normalising, and **nothing converts between units**: "1 lb" and "500 g"
  stay two lines. A pound is not 500 g, and a conversion table would be the app
  inventing household data — two lines on a list somebody reads anyway is the
  cheaper mistake. **MM-11's split notes and MM-12's project ingredients join the
  same list and inherit this key** rather than defining their own.

  What happens when two needs do merge:

  - **amounts add up** — "1 lb + 1 lb ground beef" is "2 lb", which is the whole
    point (AppPlan.md);
  - **a need with no amount still merges, and adds nothing to the number.** Both
    the amount and the unit are optional on an ingredient, for the things nobody
    measures. A line nobody measured shows **no amount at all** rather than a
    number the app made up — and not the bare unit either, because "Ground beef —
    lb" is not a thing to write on a list. A household that wants "a splash of
    soy" on the list says so in the ingredient's name, where it is a name and not
    arithmetic. The trade-off is a line that mixes a measured and an unmeasured
    need understates, so the tick rule below watches for it;
  - **the first spelling and the first real store section win,** so the earliest
    night of the window decides how a line reads. Two recipes that disagree about
    the aisle still make one line: merging the amount matters more than the aisle,
    and the recipe is the thing to fix;
  - **a line is a pantry basic only if every need says so.** If one meal treats it
    as something to buy, it belongs on the list proper — being wrong in the other
    direction hides a real ingredient in the short section nobody shops from.

- **A night with no recipe buys nothing.** A freezer meal was cooked and frozen
  weeks ago and the portion it holds is the record of that; a night off is
  leftovers, travel or eating out; and a night **nothing fitted** has no meal
  either — it is a real stored state (MM-6), and the household is being asked to
  add a recipe, not to shop for a dinner that does not exist.

- **The kid backup foods go on every list,** whatever is cooking, because that is
  what the off-ramp is (AppPlan.md, section 3). They are added last, so one a
  recipe measures the same way merges into that recipe's line and keeps its real
  section. Usually it can't: the off-ramp is stocked in packs — a bag of nuggets,
  a loaf of bread — and no recipe measures tortillas in bags, while
  `kid_backup_foods.quantity` and `.unit` are both nullable anyway. So the honest
  answer is **two lines that are read together**: every line for one ingredient
  takes the first real store section any of them gave, so a bag of tortillas sits
  next to the eight the tacos want instead of two sections away, where the
  household buys both and ticks one. The same rule covers a pound of beef beside
  500 g of beef, which is the same situation without a kid in it. A kid food
  nothing else wants groups under **`Kid backup`**, since the inventory has no
  store section of its own. The pantry basics are the **`Check you have`**
  section, and anything with no section at all lands in **`Other`**, last of the
  shopping.

- **An aisle is one section however it was typed.** Sections are free text a
  person writes on a recipe, so "Produce" and "produce" are one trip round the
  store and get one heading, with the first spelling the one the household reads —
  the same normalising a line's own name gets. Two headings a few lines apart is
  how the lettuce gets crossed off and the onion under the second one never seen.

- **The order of the sections is a household value, not a sort in code.**
  `store_section_order` is a new setting: the section names in the order they walk
  their store. It starts **empty**, because nobody can guess a store's layout, and
  an empty list means alphabetical — which at least puts the same section in the
  same place every week. Sections they haven't named follow the ones they have.
  MM-22 put it on the Settings page as "Your walk round the store" (see "What MM-22
  added").

- **The list is stored, and making it again preserves the ticks that still mean
  something.** MM-3 decided the checklist is stored rather than recomputed — both
  phones see the same ticks, and a re-roll must not rewrite the list somebody is
  standing in the shop with. That sits awkwardly beside "make the list again
  whenever the plan changes", so a rebuild **reconciles** line by line instead of
  replacing:

  - a line that is **still needed keeps its row and its tick**, even when the
    meals behind it changed. "We have this" does not stop being true because
    Tuesday's dinner did;
  - unless the plan now **asks for more of it** — then the tick goes, because "we
    have enough" was true of the old amount. Where one of the two amounts is
    missing, what settles it is whether another dinner has started wanting the
    line: an amount appearing for the same single meal is a recipe getting more
    specific, but an amount appearing alongside a **second meal** is a bigger shop
    hiding behind a tick. That case is the intersection of two rules that are each
    fine alone — an unmeasured need adds nothing to the total, and an amount is
    only compared with another amount — and it would have read "1 lb", crossed
    off, for two dinners' worth of beef;
  - a line **nothing wants any more is taken off**, ticked or not. It is not part
    of this shop;
  - a line **nothing had asked for before is added, unticked**, so the thing the
    re-roll means you still have to buy is the thing that stands out.

  A line's identity through all of that is its merge key, so changing a recipe's
  unit is a new line and a new tick — correctly, because "we have 1 lb" says
  nothing about 500 g.

- **`plans.grocery_list_changed_at` is stamped only when a line really moved,** so
  it means "the list changed then" and not "somebody looked at it then". With
  `Plan::shoppingMoment()` — the plan's shopping date at the household's time for
  that weekday — it answers `Plan::groceryListChangedAfterShopping()`, which is
  **the warning MM-8 owes the fridge**: the list someone carried round the shop is
  no longer the list the plan asks for. It says false when the household no longer
  shops that weekday, because "we can't tell" is not "it changed". Each row's own
  `created_at` says when that line appeared, for a page that wants to point at the
  ones added since.

- **A window whose last night has gone by is left exactly as it was shopped.** The
  planner will not change a night that has passed either, so there is nothing for
  the list to be out of step with, and rewriting it would only damage the record of
  what was actually bought. `Plan::hasPassed()` is that fence, next to
  `PlanNight::hasPassed()`.

- **`MealPlanner` keeps the list in step, so no caller has to remember.**
  `planWindow()`, `rerollNight()`, `chooseMeal()`, `setOverride()` and
  `clearOverride()` each make the list again **once the change is saved** (changed
  in MM-24 — it used to be inside the same transaction, which let a list failure
  undo the dinner; see "What MM-24 added") — including for a plan that just gave nights up to the window being planned, which
  is now buying for one night fewer. A rebuild is idempotent, so a change that left
  the meals alone (a note-only override, a lock) writes nothing and stamps nothing.
  Model events on `PlanNight` would have been the tempting way to do this and are
  the wrong one: the planner saves a night twice while rolling it — released, then
  filled — and a rebuild in the gap would delete a line and add it back unticked,
  throwing away exactly the ticks this is meant to protect.

- **Two columns were added.** `plan_grocery_items.meals` (JSON) holds which dinners
  want a line, in night order: "show which meals use each item" is part of the
  stored list rather than a view over the plan, so a ticked line cannot be
  re-labelled by a re-roll and MM-9 can render a line of text without joining the
  plan back in. `plans.grocery_list_changed_at` is above.

- **`php artisan milly:groceries`** prints a window's list — grouped, ticks shown,
  with `--shopping-date`, `--rebuild` and `--text` (exactly what MM-9 will post).
  It is the front door until MM-8 exists, and it is how you see what the merge did.
  Anything it shows a person goes through `HouseholdSettings::cookLabel()`.

- **Deliberately not here:** pantry tracking (the household crosses items off by
  hand — AppPlan.md is explicit), bulk-buy split notes (MM-11 added them on the
  line's `meals`; see "What MM-11 added"), and a due kitchen
  project's ingredients (MM-12 added them, labelled "Mon prep: …"; see "What MM-12
  added"). The ingredients table is polymorphic precisely so
  MM-12 can add a project's needs to the same merge; MM-7 reads the recipe side
  only, because deciding when a project is due is MM-12's job.

- **One line is one row, and MM-23 made the database say so.** A third column
  holds the line's identity — `plan_grocery_items.merge_key` is
  `MergeKey::stored()`, the merge key above hashed — with
  `unique (plan_id, merge_key)` over it. Nothing had stopped two rebuilds racing
  from each inserting the same line, because under REPEATABLE READ neither one's
  read sees the other's row, and two rows is two checkboxes for one thing on
  MM-8's page: tick one and the other stays unticked.

  **The stored key is the merge key and nothing else,** so what the merge folds
  into one line is what the index refuses to store twice, and the two cannot
  drift apart. `(plan_id, name, unit)` could not do the job: `unit` is nullable,
  MySQL counts nulls as distinct in a unique index, and a need with no unit is
  ordinary rather than an edge. It is hashed, in an `ascii_bin` column, because
  the table's collation is `utf8mb4_unicode_ci` — under which `'cafe' = 'café'` is
  true, so a text key would refuse two lines the merge calls different, and the
  household would lose one with nothing to show why.

  The writes follow from that. A rebuild reads the window's rows **for update**,
  so the second of two waits and then reconciles against the first one's work
  rather than a snapshot taken before it, and a line it has to store goes in as an
  **upsert on the key**, writing only the columns a line owns: a tick is never
  overwritten, and nobody is shown a duplicate-key error for owning two phones.
  `oneRowOf()` stays behind all of it as a backstop for a row from before the
  index, and now **logs** when it repairs one — still nothing said to the
  household, whose mistake it isn't, but a repair nobody can see is how this went
  unnoticed until MM-7 was reviewed.

### Open, not blocking

- **Reaching the app away from home.** *Decided after MM-10: Tailscale, no login* (see "Decided after MM-10" below); the rest of this entry is the history. Not decided. Today the answer is "you can't". If the household wants the plan page or Slack links to work on mobile data, the options are something like Tailscale (and then a login, because the app would be reachable from more places) or leaving it home-only. *MM-10 raised it again and left it open:* the home deploy binds the port to the LAN address only, so a VPN on the machine does not quietly expose it. Changing that is a new decision, and it needs a login first.
- **Which machine at home,** and keeping it awake and on a wired or stable connection. *MM-10 built everything else and wrote down what the machine needs* (see "What MM-10 added"); the choice, the address reservation and keeping it awake are the household's.

## Proposed defaults (the household can change these)

- **Weekly cook schedule:** for each night, Settings say who cooks (me, partner, together or nobody) and how much time there is (15, 30 or 60+ min). A single date can be changed on the plan page (MM-8), for example for travel, leftovers or eating out.
- **Shopping windows:** a shopping day covers every night from the next day through the next shopping day. With the defaults, Sunday covers Mon–Wed and Wednesday covers Thu–Sun.
- **Plan review:** the plan arrives the evening before shopping. Until you shop, you can re-roll, lock or swap any night.
- **Partner solo nights:** only her 15-min recipes (tagged partner or both), or a freezer meal.
- **Raw split:** pair meals that share a bulk ingredient. The second meal must fall within that ingredient's fridge life, counted from the shopping day. If it can't, the plan says "freeze the second half".
- **Variety:** no recipe twice in one window. Favor recipes that haven't been cooked recently.
- **Freezer stash:** this is the only thing we count.
  - A finished project adds portions.
  - A planned freezer meal uses one portion.
  - A thaw reminder goes out the night before.
- **No pantry tracking:** the grocery list shows everything the window needs, and the household crosses items off at the fridge. Pantry basics go in a short "check you have" section.
- **Ingredients have amounts and units,** so the list can merge them: "1 lb + 1 lb ground beef" becomes "2 lb".

## Starting settings (rough; change them in Settings)

| Setting | Default |
|---|---|
| Cook names | "Me" and "Partner" (placeholders until the household types its own) |
| Time zone | America/Toronto |
| Shopping | Sunday 10:00 am, Wednesday 5:30 pm |
| Prep block | Monday 8:00–9:00 pm |
| Dinner time | 6:00 pm |
| Who cooks | Every night: together, 30 min (until the household sets its week) |
| Plan post | 7:00 pm the evening before each shopping day |
| Daily dinner reminder | 3:00 pm (MM-13: sent until dinner time) |
| Prep reminder | 8:00 am: what to start ahead, from where the last one stopped until 8:00 am tomorrow (`prep_reminder_time`, added in MM-13) |
| Raw-split fridge life | 2 days |
| Low freezer stash warning | 2 portions: at or below it a freezer meal is flagged low and its project goes on the next prep block planned; 0 means never (MM-12) |
| Favourites come back round after | about 21 days (`variety_lookback_days`; 0 means "don't care") |
| The most time my partner has on her own | 15-min chaos (`partner_solo_effort_cap`) |
| Freezer meals kept for her solo nights and 15-minute nights | yes (`freezer_meals_on_solo_or_chaos_nights_only`) |
| Walk round the store | none written down, so the list is A to Z (`store_section_order`) |
| Thaw time for a new freezer meal | 24 hours: only pre-fills a new row on `/kitchen`; each freezer meal keeps its own (`default_thaw_lead_time_hours`, MM-25) |
| Prefer dinners that share a bulk pack | 10 times as likely, 1–50; 1 means no preference (`raw_split_preference`, MM-27; MM-11's constant before) |
| Slack channel | empty, meaning `SLACK_BOT_USER_DEFAULT_CHANNEL` from `.env` for as long as it stays empty (`slack_channel`, MM-31) |
| Unhealthy dinners in a row | 1, 0–7: how many are fine before Milly looks for something else; 0 turns the rule off (`unhealthy_dinners_in_a_row`, MM-48) |

## Parking lot (ideas, not tickets yet)

- Buttons in the chat: "we ate out", "cooked it", and re-roll a night.
- "Did the kids eat it?" feedback, to improve the kid off-ramps.
- Import recipes from links.
- Cooking stats, for example "we haven't made chili in 6 weeks".
- Portions (MM-43): servings on a recipe and a grocery list scaled to the household, then
  planned leftovers, then how much to put on each adult's plate from a daily calorie goal.
  See [`docs/kickoff/portions.md`](kickoff/portions.md).

## What MM-15 added (the edit screens)

Everything AppPlan.md's "What information does the system need to track?" lists can
now be added, changed and removed in the app, so MM-5's import file is a
convenience rather than the only way in. The screens are:

| Page | What it edits |
|---|---|
| `/recipes` | the vault: the list, and the only way out of it |
| `/recipes/{recipe}` | nothing: the recipe to read, with the editor behind Edit (MM-41) |
| `/recipes/{recipe}/edit` | every recipe field, its ingredients, its prep steps, its bulk-pack tags |
| `/recipes/bulk-ingredients` | the shared packs and each one's fridge life |
| `/kitchen` | the recurring projects, and the freezer stash counts |
| `/kitchen/projects/{project}/edit` | one project, what it yields, and what to buy for it |
| `/kid-foods` | the kid off-ramp inventory |

- **The navigation is one link per thing the household looks after,** which is how
  AppPlan.md divides it: Plan, Recipes, Kitchen, Kid foods, Settings. The editors
  underneath are reached from their list page rather than the nav, because nine tabs
  do not fit on a phone. `navigation.blade.php` carries a `match` pattern per link so
  the parent stays marked while you are in one of its editors.

- **Removing a recipe or a freezer meal retires it; it does not delete it.**
  This is the decision the ticket asked for, and it is forced by the schema:

  - `meal_history.recipe_id` is `cascadeOnDelete`, so deleting a recipe destroys
    every record of the household having cooked it — the only input MM-6's variety
    weighting has. A delete would quietly change what the picker favours.
  - `plan_nights.recipe_id` and `plan_nights.freezer_item_id` are `nullOnDelete`, so
    a delete leaves a night claiming `selection = 'recipe'` with no recipe. MM-8,
    MM-9 and MM-14 would each render that as a blank dinner.
  - a planned freezer meal also holds a portion out of the stash
    (`plan_nights.holds_freezer_portion`), so deleting the item leaves a reservation
    pointing at nothing.

  So `recipes.retired_at` and `freezer_items.retired_at` are what "remove" writes.
  The row stays, every reference to it stays true, and `MealPool::fromVault()` — the
  pool the picker draws from — reads `inTheVault()` only. Retiring is reversible from
  the same page.

  Deliberately **not** Laravel's `SoftDeletes`: a global scope would make
  `$night->recipe` and `$entry->recipe` come back null, which is exactly the blank
  dinner this avoids. The column is read through the `inTheVault` and `retired`
  scopes (`App\Models\Concerns\Retirable`).

- **What retiring does to a plan,** in `App\Vault\Retirement`, through `MealPlanner`
  so the fences stay MM-6's:

  - a night that **can still be changed is picked again**, so no night keeps a dinner
    the household has just removed. If nothing else fits, MM-6's own rule applies and
    the night keeps it with "Kept Chili: nothing else fits." — the shop for that
    window was planned around this meal, so a dinner with an explanation beats an
    empty night;
  - a **locked** night keeps the meal. A lock is the household's answer for that date
    (MM-6), and "we are making it one last time on Friday" is usually what retiring a
    recipe mid-week means. The warning says so before and after;
  - a night that has **gone by** is untouched, and a portion eaten on one is not
    handed back. That is `PlanNight::hasPassed()`, the one definition of the fence;
  - a freezer portion held by a **future** night goes back to the count. The portions
    are still in the freezer; they are just not planned around any more, so a retired
    item keeps its count.

- **The row itself is deleted only when nothing points at it at all** — no history, no
  plan night, and for a stash item no project restocking it. That makes the foreign
  keys' damage impossible rather than merely warned about: a recipe typed by mistake
  can be deleted, and one that has been cooked can only be retired. The refusal is
  checked again on the action, so a page left open while the plan moved on cannot
  destroy anything, and it writes nothing instead of silently retiring — the
  household asked for the destructive one, and the safe one is offered rather than
  done behind their back.

  **The re-check and the delete are one transaction, with the row locked** for the
  length of it. They were two statements with a gap in between, and a plan being made
  in that gap — the scheduler runs on its own (MM-13) — could claim the recipe after
  the check had said nothing pointed at it. The lock also puts the ingredient cascade
  inside the same unit of work, so a failure partway cannot take a recipe's
  ingredients without the recipe.

- **The warning names what it touches,** in sentences, before anything is written:
  which nights lose their dinner and which locked night keeps it, how many times the
  recipe has been cooked and that the record survives, what the stash will really be
  counting afterwards, and which project will go on restocking a retired stash item.
  `App\Vault\MealUsage` works that out from plain values, so the rules and the
  wording are unit-tested with no database (AGENTS.md); it asks `MealPlanner` for the
  current window rather than deriving one.

  The portion sentence counts **what will be there, not what is there now**: a portion
  held for a night that is about to be picked again comes back as part of the
  removal, so the warning adds it in and says which night it is coming from.
  Promising that "the count is left alone" put a number in the sentence that the card
  beside it contradicted.

- **The banner afterwards is the outcome, not the warning repeated.**
  `App\Vault\Removal` is a separate value, built by comparing each night before and
  after the re-pick, because the forecast is sometimes wrong in a way the household
  would catch: when nothing else fits, MM-6 keeps the meal on the night, and a
  sentence written from "these nights will be picked again" claimed the dinner had
  changed while the plan still read the recipe that had just been removed. A night
  that kept the meal is now said so in words, with the two things that can be done
  about it — add something that fits, or pick that night's dinner by hand.

- **The other three removals are plain deletes, and each says what it takes.** A bulk
  ingredient takes its tag off the recipes and nothing else (the recipes keep every
  field); a kitchen project takes its own ingredients, which are polymorphic and so
  go in a model event, and leaves the portions it has already frozen counted; a kid
  backup food just stops being added to the next list. Nothing on a plan points at
  any of the three.

- **The editors never touch the stored grocery list.** Editing a recipe's ingredients
  or the kid off-ramp inventory makes the stored checklist stale, and MM-7 decided
  that a read through `GroceryListBuilder::currentFor()` is what brings it up to date,
  keeping every tick that still means something. A page that rebuilt the list on save
  would rewrite the list somebody is holding in the shop.

- **A save writes everything or nothing.** Each screen validates first and writes in
  one transaction, as MM-4's settings page does — including the recipe's four stores
  (the recipe, the bulk tags, the ingredients, the prep steps). Ingredient rows and
  prep steps are rewritten wholesale rather than matched up one by one, because
  nothing points at an ingredient row by id: MM-7 copies the amounts into
  `plan_grocery_items` when it builds the list.

- **Removing a row is not part of the save.** A row that has never been saved is just
  dropped; a row that exists goes through its own confirmation and is removed on its
  own, immediately, leaving the rest of what the household has typed alone. Editing
  stays batched behind one save button, which is what makes bumping three freezer
  counts one action.

- **The stash form writes only the counts the household typed.** `portions_left` is
  the one number two things write: the household types it on `/kitchen`, and the
  planner spends and hands back portions as nights are planned, re-rolled and removed
  (MM-6). A form that posted every row's count back undid whatever the planner had
  done while the page was open — including the re-pick that the page's own removal
  had just set off, which put a spent portion back while the night was still holding
  it. So each row remembers the count it was loaded with, the save writes only the
  ones that differ, and a removal or a bring-back refreshes the rows the household
  has not typed into. A count they did type wins: they are the ones standing at the
  freezer.

- **An amount has to be more than zero,** on an ingredient and on a kid backup food.
  Zero is not "no amount" — it is a line on the grocery list that says to buy none of
  it. An empty box is how the household says they do not measure something, and that
  is still allowed.

- **The same ingredient and unit cannot be listed twice on one recipe.** MM-7 merges
  the list on exactly that pair, so two identical rows became one line of double the
  amount with nothing on the recipe explaining it. Two different units stay two rows:
  "2 clove" and "1 tbsp" of garlic are two things to buy.

- **Prep steps are numbered by the order they are shown in,** which is the only order
  the household has expressed. There is no drag handle: a step moves by being
  retyped.

- **New input bounds, all of them validation rather than household values:** an
  ingredient amount is `decimal(8,2)` and is refused past two decimal places rather
  than rounded silently; a prep step's lead time and a freezer item's thaw time stop
  at 168 hours (a week — longer is a typo, not a reminder); a project's cadence stops
  at 365 days; portions stop at 99, as MM-4's low-stash warning does. A bulk
  ingredient's own fridge life keeps MM-4's 1–14 day bound, and may be left empty to
  mean "use the `raw_split_fridge_life_days` setting". *MM-25:* the 1–14 days is now kept in one
  place, `BulkPack::SHORTEST_FRIDGE_LIFE_DAYS` and `LONGEST_FRIDGE_LIFE_DAYS`, which both
  pages and the pairing read; the 24 hours a new freezer meal's thaw time started at is
  now a setting. See "What MM-25 added".

- **A project's "last done" is validated against today on the kitchen clock,** not the
  server's. At 8pm in Toronto the server already says tomorrow, so `before_or_equal:today`
  would refuse the household recording this evening's batch of soup.

- **Store sections stay free text** (MM-3), and the editors suggest the ones already
  in use through a `datalist`. Suggesting matters without constraining: "Dairy" and
  "dairy " would be two headings on the grocery list.

- **Still out:** MM-12 tops the stash up when a project is done. *Settled in MM-12:* a
  retired freezer item is still topped up, as this page's warning promises (the soup is
  in the freezer), but it is never flagged low, so it never pulls its project forward;
  see "What MM-12 added". MM-8's plan page is where a locked
  night gets unlocked, which is what the locked-night warning sends the household to.

## What MM-8 added (the plan page)

`/plan` is now the page the ticket asked for: the nights of one shopping window
with everything the household needs to review them, and under that the grocery
list with checkboxes both phones share. `App\Livewire\Plan` is the page;
`App\Review\NightCard` is what one night offers and says, as a plain value with
no database behind it, so "a past night is read-only" is a rule with a unit test
rather than a condition in a template (AGENTS.md).

- **The page is about two windows, and opens on the one the next shop is for.**
  That is the window it is mostly used for: review the meals the evening before,
  tick the list off at the fridge in the morning. But on a Tuesday the household
  wants tonight's dinner, which is in the window they are cooking *out of*
  (`MealPlanner::currentWindow()`), so both are offered and the page opens on the
  next shop's window unless that has not been planned yet and the current one
  has. The current window is also the only place a night that has gone by ever
  appears.

  A window with no plan offers to roll one, because until MM-13 schedules it
  `milly:plan` is the only thing that makes a plan, and a page that could only
  show one would be useless the first time it was opened.

- **What it reads, and does not re-derive.** The nights come through
  `MealPlanner` — `planFor()` for the plan, `picksFor()` for the dinners — keyed
  by date, because `plan_nights.date` holds one row per night across every plan
  (MM-6). Cooks are named with `HouseholdSettings::cookLabel()`, and a night's
  explanation is `Pick::explain()` with the same labeller, so renaming a cook in
  Settings renames them here too (MM-4).

  The list is read with **`GroceryListBuilder::currentFor()`, never
  `listFor()`**. Editing a recipe's ingredients or the kid off-ramp inventory
  touches no plan at all (MM-15), so a page reading the stored list exactly as
  stored would show a list quietly older than the edit — and with nothing to warn
  about, because nothing stamped the plan. `currentFor()` corrects it, keeps every
  tick that still means something, and stamps. The after-the-shop warning is then
  `Plan::groceryListChangedAfterShopping()`, asked **after** that read; no
  timestamps are compared on the page or in the view.

- **What it writes.** Every change to a night goes through `MealPlanner`
  (`rerollNight`, `lockNight`, `unlockNight`, `chooseMeal`, `setOverride`,
  `clearOverride`), which makes the grocery list again after the change is saved
  (MM-24) — so "the list matches the plan" stays a property of the app rather than
  something this page remembers to do. A night off is `setOverride(cook: Nobody)`,
  which is what the plan records a night off as, and the page reads the outcome
  back off the night afterwards rather than promising one: a re-roll that found
  nothing better keeps the dinner it had, an override that no longer suits the
  meal changes it, and a night left with somebody cooking and nothing that fits
  says so instead of reading like a success.

  A tick is `PlanGroceryItem::check()`, which settles two phones in the database.
  **Crossing off and putting back are two actions rather than one toggle**, so
  what the household taps is what the request asks for: a toggle would send
  "whatever it is now, make it the other thing", and the phone whose screen was a
  few seconds old would take a line the other phone had just crossed off and put
  it back on the list.

- **Choosing a dinner by hand locks that night.** MM-6 says the household's own
  choice does not answer to the picking rules; the lock is what makes that true of
  the other phone as well. Without it a tab still showing the Re-roll button from
  a minute ago rolled the choice away, and a one-off change to who cooks had the
  picker quietly swap a 60-minute project off a 30-minute night — the rules
  undoing the household by the back door. A lock is exactly the sentence "this is
  the dinner for this date", which is what choosing one by hand means. The page
  says so when it does it, and the unlock is on the same card. The planner's own
  `chooseMeal()` keeps its `lock:` argument and its default: nothing else changes
  behaviour.

- **An empty reason box clears the reason.** `setOverride()` reads an empty
  string as "there is no reason any more" and null as "leave what is there" — the
  third state a text box needs. Without it a reason typed once could never be
  taken back, while the page reported a change it had not made. "Night off" with
  an empty box stores nothing at all: "Leftovers or eating out" is the page's way
  of describing the button, and writing it into the night as though the household
  had typed it put words in their mouth and came back in the box.

- **A grocery checkbox is keyed on its own tick.** Livewire patches the `checked`
  attribute, and a box the browser has already toggled keeps the state it was
  given — so a line the other phone put back could still show crossed off, and the
  next tap did the opposite of what the box showed, which is how something goes
  unbought. The key moves with the state, so the morph replaces the element. The
  page also polls **while a night's controls are open**: that phone is the one
  whose list would otherwise go stale. Nothing typed is lost, because a deferred
  `wire:model` holds the value on the phone and sends it with the next request,
  poll included.

- **A failure the household can do something about becomes a sentence**
  (`App\Review\Refusal`): the planner refusing, a row the other phone removed
  (`ModelNotFoundException`), and both phones writing at once — a deadlock or a
  lock-wait timeout against the rebuild holding the window's rows. Anything else
  is left to be a 500, because an error nobody can see is how a bug lives for
  months (MM-23). The read on every poll is covered too: `currentFor()` writes, so
  it can lose that race, and then the page shows the stored list **and says that
  is what it is showing** rather than a white screen on a timer. That is the one
  place `listFor()` is used, out loud.

- **The planner's refusals are written for a person**, so MM-8 put the dates into
  the format the rest of the app writes ("Mon 12 Jan", not "2026-01-12") and took
  the brackets off a freezer meal's name. MM-19 made the wider contract (see
  "What MM-19 added").

- **What it refuses, in words the household can act on.** Every change to a night
  that has gone by — including the lock and the one-off override the planner
  itself would allow. MM-6 lets the household record that they were away last
  Tuesday; this page does not, because the window it shows is one being reviewed
  and bought for, and a night behind the kitchen clock is the record of what was
  cooked. Past nights are rendered read-only with no controls at all, which is the
  other half of the same rule: nothing is offered that would be refused.

  The planner's own refusals are exceptions (`PlanningException`: a locked night
  re-rolled, the last freezer portion taken by the other phone), so the page catches
  that one type at its boundary and shows the sentence. MM-19 kept the exception and
  added the question to ask before the tap (`handPickChoicesFor()`); see "What MM-19
  added". A dinner retired while the picker was open, a line that has left the
  list, and a night id from another window are each refused the same way: a
  sentence, and nothing written.

- **A dinner the household retired stays visible, and says so.** A locked night
  keeps a retired recipe or stash item on purpose (MM-15), so the card carries
  "Out of the vault" or "Out of the stash" and says what is keeping it there —
  and offers the **unlock**, which is the control MM-15's locked-night warning
  sends the household to. Retired meals are not offered in the hand-pick, and
  neither is a stash item with no portions left.

- **Phone-first, and not yet seen on a phone.** Every control is a 44px tap
  target, every field is full width at 16px so iOS Safari does not zoom, a
  grocery checkbox's whole line is the target, one night's controls are open at a
  time, and a sticky bar keeps the way back to the list and the "n of m crossed
  off" count a thumb away. The page polls every 10 seconds so both phones agree
  about the ticks — it is LAN-only (MM-1), so this is a few requests on the home
  network. **Re-roll sits apart from the controls beside it**, last and 16px
  below them: it is the one control that changes what is for dinner, it has no
  undo, and on a phone the buttons stack where a thumb can miss. *(Changed in
  MM-37, by the household's choice of mockup in MM-30: Lock · Change · Re-roll are
  one row of three 48 px cells, Re-roll at the far end from Lock. See "What MM-37
  added".)*
  `PhoneLayoutTest` pins all of that in the markup, which is not the same as
  having looked at it: **somebody still has to open it on a real phone, with two
  of them, before this is trusted at the fridge.**

- **Deliberately not here:** the kitchen dashboard (MM-14), the Slack post and its
  link (MM-9), the reminders (MM-13) and bulk-buy pairing (MM-11). The page does
  not change any picking rule; it only calls the planner.

## What MM-20 added (telling the truth about a plan)

MM-6's command, and MM-8's page after it, said four things that were not quite true
about the plan they had just shown. None of them corrupted data. MM-9, MM-13 and MM-14
read the same fields, so each one is now settled here, before those tickets inherit
it. Demo: [`docs/demos/MM-20.md`](demos/MM-20.md).

- **A `Pick` carries the time the picker allowed: `$pick->timeAvailable`.** It is the
  night's budget after the solo cap (`PlanningRules::timeAvailableOn()`). It is
  **not** `$pick->night->timeBudget`, which is what the week or a one-off override
  gave the night. On my partner's solo Saturday the budget is an hour and the time
  available is 15 minutes. **Render `$pick->timeLabel()`**:
  `"15-min chaos (capped from 60-min+ project)"`, or just `"30-min workhorse"` when
  nothing narrowed the night. It returns null on a night nobody cooks, because a
  night off uses no time. `NightCard::cookAndTime()` is the page's version of the same
  thing. MM-9's post and MM-14's dashboard should print `timeLabel()` and never the
  budget alone.

  **The time available is worked out, not stored.** `Pick::fromPlanNight()` now takes
  the rules, and `MealPlanner::pickFor()` / `picksFor()` pass the household's. That
  makes it work like the cook's name: a third column would have to be kept in step
  with every path that changes a night's cook or budget (an override, the week
  changing, a night moving between plans), and the one that forgot would be this
  bug again. A night nothing fitted takes the time its stored reason was judged
  against, so the night always agrees with its own explanation. The trade-off: if
  the household changes `partner_solo_effort_cap`, a saved night with a dinner shows
  the new cap at once, which is the time a re-roll would use, while a night nothing
  fitted keeps its reason's time until it is tried again. That is an exception to
  MM-4's "next plan" promise, not an instance of it; MM-22 made the page say so (see
  "What MM-22 added").

- **The planner's words and the household's are two things, shown as two things.**
  `plan_nights.pick_note` / `Pick::$note` / `Pick::explain()` is the planner
  talking ("Kept Chili: nothing else fits."). `plan_nights.override_note` /
  `NightBrief::$note` is the household's reason for a one-off change ("Out for
  dinner"). A renderer shows both, labelled, and neither ever replaces the other:

  - `milly:plan`'s Note column puts the household's reason on one line, marked `*`
    like the Cook column, and the planner's under it. A legend under the table
    explains the star. On a night off the reason is already in the Dinner column
    ("Nobody cooking — Out for dinner"), so the Note column leaves it out and the
    star on the cook is the only mark;
  - `/plan` shows the planner's explanation under the dinner and the household's
    reason as "Just this date: …" (`NightCard::householdNote()`). On a night off
    the household's reason appears once, in "Nobody cooking — Out for dinner";
  - **nothing copies one into the other.** `Pick::nightOff()` no longer takes a
    note, because the planner has nothing to say about a night off. A data
    migration (`2026_12_02_000001`) clears the copies already stored on night-off
    rows and leaves `override_note` alone.

- **A date a person types is `YYYY-MM-DD` or it is refused.** `CalendarDate::parse()`
  is now strict: no relative words, no slashes, no time, no missing leading zero, no
  30th of February. It throws `InvalidArgumentException` naming the format.
  `milly:plan` and `milly:groceries` share the `--shopping-date` handling
  (`App\Console\Commands\Concerns\ReadsShoppingDate`) and refuse with *"--shopping-date
  takes a date written YYYY-MM-DD, like 2026-01-14. "tomorrow" is not one."*, exit
  code 1, nothing planned. Any later command or form that reads a date from a person
  goes through `CalendarDate::parse()`. The flag typed with no date at all
  (`--shopping-date` or `--shopping-date=`) is refused the same way, *"…and none was
  given."* The option alone cannot tell it apart from no flag, so the trait asks
  whether it was typed.

- **`plans.first_night` and `plans.last_night` are the first and last nights the plan
  holds, and nothing more.** The ticket asked whether they should mean that or be
  dropped. They stay, because they are right for what reads them: `Plan::hasPassed()`
  and ordering plans. But since MM-6 lets a newer plan take nights off an older one,
  a night taken from the middle leaves the older plan holding both ends, so **the
  columns are a bracket, not a list.** Anything that tells the household *which*
  nights a shop is for, or *how many*, reads `nights` through
  `App\Planning\NightRuns`, which says "Thu 3 Dec and Sun 6 Dec" over a gap rather
  than "Thu 3 Dec to Sun 6 Dec". `GroceryListText::post()` (so `--text`, so MM-9's
  post) and the `milly:groceries` header now do. **MM-9's post header and MM-14's
  dashboard must too**; `Plan::window()->label()` and `->nightCount()` are the span,
  and its docblock says so. This also corrects a plan made partway through its
  window: past nights are never invented (MM-6), so it holds fewer nights than its
  span.

- **`--text` carries the after-the-shop warning.** `GroceryListText::post()` takes
  `changedAfterShopping` and puts `GroceryListText::CHANGED_AFTER_SHOPPING` straight
  under the heading, where a chat preview still shows it.
  `GroceryListBuilder::textFor()` asks `Plan::groceryListChangedAfterShopping()`
  after its own read, so **MM-9 posting `textFor()` posts the caveat without having
  to remember it.**

- **`milly:groceries` with no flags still writes, and now says so.** The first look at
  a window's list makes and saves it, and a stale one is brought up to date. That is
  MM-7's decision, and it is the same read-through-`currentFor()` that MM-8's page
  does. It stays, because a list nobody has made is not one anybody is holding. The
  footer now says *"First look at this list, so it was made and saved just now."*,
  as it already reported a stale list being made again.

- **Known and accepted, not fixed** (MM-20 review):
  - **A Settings change can move the capped time shown for a dinner already
    picked.** The time available is worked out on read (above), so if the household
    changes `partner_solo_effort_cap` after a night was planned, the night shows the
    new cap, which is the time a re-roll would use, not the one the picker had. The
    dinner itself is not re-checked. MM-4's promise is about dinners, which this keeps;
    the time shown beside one does move, and since MM-22 the Settings page says so.
    Storing the time would trade this for a third column that every write path has to
    keep in step.
  - **`--shopping-date` checks the format, not the shopping day.** A real date on a
    day the household does not shop is accepted and plans the window a shop on that
    date would cover. MM-6 made that deliberate ("an unplanned mid-week shop still
    works").

- **Open: unit spellings.** "lb" and "lbs" are still two lines, because MM-7 merges
  on the exact unit and nothing normalises what is typed. This is left for its own
  ticket rather than done here. The fix touches what is stored:
  `plan_grocery_items.merge_key` is a hash of the normalised name and unit (MM-23),
  so folding "lbs" into "lb" changes the key of lines already on a list. A one-time
  re-key would be needed so their ticks are not lost. The two candidate shapes are a
  short normalising list inside `MergeKey` (a spelling table, not a unit conversion:
  it never turns pounds into grams) or a fixed unit picker on MM-15's editors. The
  household should choose, because the picker means they can no longer type a unit
  of their own.

## What MM-24 added (a list that cannot be made cannot undo a dinner)

The planner used to make the grocery list **inside** its own transaction, so an
exception while the list was written rolled back the dinner the household had just
chosen. The input that showed it is two dinners that each need the largest amount the
editors accept: `ingredients.quantity` is `decimal(8,2)`, the two sum to 1,999,999.98,
and the list's column could not hold that — MySQL raised SQLSTATE 22003 out of
`chooseMeal()`. The amount was garbage, so the realism was low; the coupling was the
finding. Demo: [`docs/demos/MM-24.md`](demos/MM-24.md).

MM-11 and MM-12 add work to the same list, so **this is the decision they build on**.

- **What the planner owes the list: the dinner first, the list after, and a failed
  list is reported rather than thrown.** Every change that can alter what is for
  dinner commits first. Then the list is made again in its own transaction
  (`GroceryListBuilder::rebuild()`, all or nothing). If that fails, the failure is
  reported, the dinner stays, and the stored list stays exactly as it was last made.
  The next read — `GroceryListBuilder::currentFor()`, which the plan page calls on
  every render — makes it again. If it still cannot, the page says so:
  *"The shopping list could not be made again just now, so this is the list as it was
  last made. Nothing you chose has been lost."* (`Refusal::listNotMade()`, MM-8's
  pattern). `MealPlanner::keepGroceriesInStep()` is the one place this happens.

  The options the ticket listed, and why this one:

  - *Keep the rebuild in the transaction and make it unable to fail.* Not possible
    for a sum, which nobody types. And every addition to that transaction (MM-11's
    split notes, MM-12's project ingredients) would be another way for a dinner to
    fail. Rejected.
  - *Throw after the commit and let each caller decide.* Rejected. The Retirement
    flow (MM-15) calls `rerollNight()` inside its own transaction, so a thrown
    exception rolls back the caller's work as well, and every future caller would
    have to handle "the dinner saved, but…". The household needs that sentence on
    the one page that shows the list, not in a stack of callers.
  - *Make the list after the commit and accept a stale list.* Chosen, with the
    failure reported and the staleness said out loud on the page.

- **The accepted cost: the list can lag, and the after-the-shop warning can be late.**
  A failed rebuild does not move the stored list, so `grocery_list_changed_at` does
  not move either, and MM-8's after-the-shop warning waits until a rebuild succeeds.
  The dinner is right at once; the shopping list is right when it can be made.
  `milly:plan` still saves the dinners and still exits 0, because the plan it
  printed is saved and right, but it now says on a footer line that the list could
  not be made and that `/plan` will try again. It asks `isStale()` for that, which is
  true exactly when the stored list is not what the window asks for. The failure
  itself is also in the log (`report()`). `milly:groceries` runs the rebuild itself,
  so it fails loudly.

- **The one exception: a true deadlock inside a caller's own transaction.** The
  planner can run nested in a caller's transaction (Retirement). A **deadlock**
  (MySQL 1213) makes MySQL roll that whole transaction back. Laravel then rethrows
  it as `DeadlockException` rather than rolling the caller back, so carrying on
  would commit the caller without the rest of its work. `keepGroceriesInStep()`
  therefore rethrows a deadlock, and the caller's own `DB::transaction` rolls back
  the change it made.

  A **lock-wait timeout** (MySQL 1205) is different. With `innodb_rollback_on_timeout`
  off, MySQL rolls back only the failed statement, so the caller's transaction is
  intact. Laravel nonetheless classes 1205 as a concurrency error and rethrows it as
  a `DeadlockException` when nested, so the class cannot tell them apart. Rethrowing
  on the class alone undid a removal the household had asked for (MM-24 review).
  So the planner reads the driver's number instead, through
  `App\Support\DatabaseErrors::isDeadlock()`: 1213, or the SQLSTATE 40001 every
  deadlock carries. A 1205 is reported like any other failure and the change stands.
  A `DeadlockException` with no driver number at all is still treated as a deadlock,
  because losing a caller's work on a guess is the worse mistake.

  `DatabaseErrors::isLockConflict()` covers both numbers and the class. It is what
  the page sentences use, so a removal that collides with the other phone shows
  "Nothing changed. Both phones were changing the plan…" on the recipe and freezer
  pages (`Recipes::retire()`, `Kitchen::retire()`, which now catch and show it)
  instead of an error.

- **Amounts: the list's column is wider, and the bound is written down, not guessed.**
  `plan_grocery_items.quantity` is now `decimal(12,2)` (migration
  `2026_12_03_000001`). The ingredient and kid-food columns stay `decimal(8,2)`, and
  the editors still refuse any amount past 999,999.99 where it is typed (MM-15), so a
  person still cannot enter an amount the app cannot store. The overflow was a *sum*,
  so the list's column has to hold the sum. `App\Grocery\AmountLimits::worstLine()` is
  the arithmetic: a window is at most 7 nights, a recipe at most 80 ingredient rows
  (`EditsIngredients`), the kid off-ramp at most 60 foods, each at 999,999.99, which is
  about 6.2 × 10⁸ and fits `decimal(12,2)` with room. `AmountLimits` holds the limits
  and the editors read them from there, so `AmountLimitsTest` moves when one of them
  does. Clamping in `toRow()` was rejected: it writes a shopping amount nobody typed,
  and says nothing about it.

- **For MM-11 and MM-12.** New work on the list goes through `GroceryListBuilder` and
  the planner's list step, not into the dinner's transaction, and the failure
  contract above then applies to it. **MM-12 revisited the bound:** `worstLine()` now
  counts every row of up to 40 projects (`AmountLimits::PROJECTS_MAX`, refused on the
  project editor); see "What MM-12 added".

- **`GroceryListBuilder` is no longer `final`,** so a test can stand in a list that
  cannot be made (`aListThatCannotBeMade()` in `tests/Pest.php`). The plan page takes
  its list from the container for the same reason.

- **What is proved, and where.** `tests/Feature/Planning/DinnerSurvivesListFailureTest.php`:
  a planned window, a re-roll, a hand-picked dinner (locked or not), a night off and a
  cleared override all survive the list failing; the next read makes it again; a
  dinner change inside the caller's transaction survives. The **real** rebuild, failing
  part way through its write (one line inserted, the next refused by the column), leaves
  the stored rows exactly as they were and keeps the dinner; the test counts the
  attempted writes, so it shows the failure came after one. Nested, a true deadlock
  (1213) is rethrown, and a lock-wait timeout (1205) is reported and the change kept.
  `tests/Feature/Vault/RetirementTest.php` pins both for the removal itself:
  a 1205 keeps the retirement, a 1213 rolls it back. `RecipesPageTest` and
  `KitchenPageTest` show the sentence on a collision, with the item kept.
  `tests/Feature/Console/PlanWindowCommandTest.php` has the `milly:plan` footer, and
  its absence when the list was made. `tests/Unit/Support/DatabaseErrorsTest.php`
  pins which numbers are which, `tests/Feature/Grocery/AmountColumnWidthTest.php`
  reads the real widths from the schema and checks them against `AmountLimits`.
  `tests/Feature/Grocery/GroceryAmountTest.php`: two dinners at the editors' maximum
  make a 1,999,999.98 line — the input that used to fail. `tests/Feature/PlanPageTest.php`:
  the page says the list could not be made and shows the one last made, not a 500.
  The amount refusal is tested where it is typed: recipe (`RecipeEditorTest`, already
  there), project (`ProjectEditorTest`) and kid food (`KidFoodsPageTest`).

- **Known and accepted, not fixed here.** A failing list is logged on every 10-second
  poll while it persists, which is noisy on purpose: the cause should be fixed, not
  hidden. Every test runs inside the suite's own transaction, so the planner always
  takes its "nested" branch under test; the top-level branch (a deadlock with no
  caller transaction, which is reported) is checked by reading the code, not by a test.

## What MM-18 added (the stash is spent the way the household would)

MM-6 made a freezer meal weigh as a recipe never cooked, which is the maximum, so it
came up on about 43% of a chaos night's draws on its own, and it was gated to 15
minutes while the solo cap was a separate setting. Two measured faults, both fixed
here: the stash drew at the ceiling on every night, and raising the solo cap to 30
minutes shut the stash ("freezer meals are kept for 15-min chaos nights" on a solo
night with five portions in the freezer). Demo: [`docs/demos/MM-18.md`](demos/MM-18.md).

- **"Recently cooked" for a stash item is the last night one of its portions was spent
  on, before the night being drawn.** The stash's recency is the nights that hold one
  of its portions (`holds_freezer_portion`), read per night: `FreezerOption::lastCookedBefore($night)`
  returns the latest of those nights **strictly before** `$night`, or nothing. A hold
  for the night itself or any later night is not a spend for it. `MealPool::fromVault()`
  loads the held dates per item. The weight is the recipes' own formula: one ticket per
  day since, up to the lookback, and the maximum for a stash item with no earlier spend.
  So a stash item draws like a recipe with the same history, and meal history, which
  never holds a night that has not come yet, needs no such check.

  **Why this record and not meal history.** It was the MM-3 question the ticket raised,
  and meal history is the wrong place for it:
  - `recordPastNightsAsCooked()` writes recipes only, and only for nights that have
    gone by (it skips freezer nights on purpose; see MM-21's row in
    `docs/use-cases.md`). A portion planned for Wednesday's night would therefore read
    as never eaten when the Thursday window is planned on Wednesday, which is the
    moment the stash drains. The reservation is known the moment it is planned.
  - The reservation is already the stash's record of spending: the count moves when a
    night is planned, and a re-roll or a deleted plan gives the portion back. A
    recency read off the same flag goes back with it. A history row could not be taken
    back on a re-roll without a second write path.
  - Making `meal_history` hold freezer rows would make `recipe_id` nullable and add a
    second writer to record what the holds already say.

  **Holds for later nights are not spends (MM-18 review).** An earlier version took the
  latest held night over every hold, so a portion held only for next Thursday drew as if
  it had been eaten yesterday, and a later hold hid an earlier real spend. The reviewer
  measured it for Thu 3 Dec, four recipes last cooked 24–30 Nov, 2000 seeds: spent 20 Nov drew 33.6%,
  held only for 10 Dec drew 3.2%, spent 2 Dec drew 7.2%. Now a later hold draws like no
  hold at all, and an earlier spend counts however many later holds there are
  (`FreezerOptionTest`, `NightPickerTest`, and the planner test for a window planned
  ahead of the one being drawn).

  **Known edges, accepted rather than fixed:**
  - Deleting a plan releases its holds, so a portion spent on a deleted plan stops
    counting. A plan is the record of who cooked, so deleting one forgets that.

- **The gate is "my partner's solo night, or 15 minutes", not "15 minutes".** It binds
  the picker only: a hand-pick may put a freezer meal on any night (MM-19).
  `PlanningRules::allowsFreezerMealOn(NightBrief)` opens the stash when the cook is
  my partner alone, and on any night with 15 minutes in it. AppPlan.md says the stash is
  "for my partner's solo nights or chaos nights", and it is the only place the freezer
  rule is written down. The gate no longer reads the solo cap at all: the cap sets how
  much time she has on her own, not whether it is her night.

  **So the two settings do not have to agree, and nothing needs validating together.**
  Raising `partner_solo_effort_cap` changes the time a solo night is given (and what
  the picker can fit), never whether the stash is open. On a solo night the time
  available is at most the cap, so "solo" covers every solo case. A shared night is
  gated as before: a 30-minute Together night still gets no freezer meal, whatever the
  cap says.

- **The setting is renamed `freezer_meals_on_solo_or_chaos_nights_only` (default `true`).**
  `freezer_meals_on_chaos_nights_only` could not say solo nights, and MM-22 would put
  the wrong words on the Settings page. Migration `2026_12_04_000001` moves a stored
  value to the new key, so a household that turned the rule off keeps it off. The old
  row's value always wins: whenever it exists it is written to the new key (creating it
  if needed) and the old row is removed, so a seed that ran before the migration (which
  writes `true` under the new key) cannot overrule the household. Running the migration
  again changes nothing. `down()` writes the new key's value back under the old key, so
  a rolled-back copy of the code keeps the household's choice (`FreezerSettingRenameTest`).
  Accessor `HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly()`; property
  `PlanningRules::$freezerMealsOnSoloOrChaosNightsOnly`. `partner_solo_effort_cap` keeps
  its name and its default (15-min chaos).

- **The reason says what the gate now is.** A night nothing fitted because the stash is
  shut reads "freezer meals are kept for solo nights and 15-min chaos nights". It names
  no cook, so it needs no labeller, and the stored reason is unchanged in shape.

- **For MM-22 (the Settings page), what it has to show:**
  - `freezer_meals_on_solo_or_chaos_nights_only`: a yes/no, default on, labelled for
    what it does: the freezer is kept for her solo nights and 15-minute nights, and
    turning it off lets a freezer meal come up on any night. It is seeded and read
    under the new key; the old key is gone after the migration.
  - `partner_solo_effort_cap`: say it is the most time she has on her own. Raising it
    does **not** close the stash any more, so the page need not warn about that.
  - The freezer rule is a "next plan" setting: it changes only the next draw. The cap
    is **not quite**, because `Pick::fromPlanNight()` works the time out on every read:
    a solo night with a dinner shows the new cap at once (the dinner stays), and a
    night nothing fitted keeps its stored reason's time until it is tried again.
    MM-22 words the page that way; see "What MM-22 added".

- **MM-20 stays consistent without new code.** The time a night is given is still
  `PlanningRules::timeAvailableOn()`, which this change did not touch. A stash meal on a
  raised-cap solo night reads `30-min workhorse (capped from 60-min+ project)` on
  `Pick::timeLabel()`, on `milly:plan`'s Time column, and on the `/plan` card. Tests pin
  all three (`MealPlannerTest`, `PlanWindowCommandTest`, `PlanPageTest`).

- **What it does not do, and what it does not settle:**
  - **How fast the stash is spent is now the rotation of the vault, not a fixed rate.**
    The demo (below) shows it: with four quick partner recipes the stash took two to
    three of four portions over 14 solo nights before this change and about the same
    after. What changes is the night after a spend: a portion spent last night is one
    ticket, not the maximum. AppPlan.md does not say how many portions a fortnight of
    solo nights should use. If the household wants a ceiling per week, that is a new
    rule for them to choose, and this ticket does not invent one.
  - Restocking the stash from kitchen projects is MM-12, and so is the low-stash
    warning.
  - Recipes still take recency from meal history, which is written only for nights that
    have gone by, so a recipe planned on the last night of one window is not yet in
    history when the next window is planned. This is MM-6's behaviour, not changed here;
    MM-21 owns the history write.
  - `milly:plan` and `/plan` show what the picker allowed, and a freezer meal is still
    chosen only by the weights that the ratio tests pin down (`NightPickerTest`: a stash
    item spent yesterday draws at about a tenth of a never-cooked recipe; spent three
    days ago, at the same rate as a recipe eaten three days ago; spent longer ago than
    the lookback, at the ceiling).

## What MM-19 added (a hand-pick overrides the rules, not the box)

MM-8's Choose button caught a `PlanningException` after the tap and showed a sentence,
so there was no 500, but nothing said what a hand-pick may override. The page learned
about a refusal only by tapping, and the refusal for an empty box did not say which
night it was. Two things were probed on `/plan` before this change: the same recipe
went on Thursday and Friday of one window with no mark, and a freezer meal drained under
an open panel was refused with "There are no portions of Frozen minestrone left to plan a
night around", without the night. Demo: [`docs/demos/MM-19.md`](demos/MM-19.md).

- **A hand-pick is the household saying what they want, so it outranks the picking
  rules.** The cook, the time, the solo-night gate on the stash (MM-18) and the no-repeat
  rule of the draw do not apply to a choice the household makes by hand. "Until you
  shop, you can re-roll, lock or swap any night" stays true, and so does MM-8's lock.

- **A hand-pick may repeat a meal in a window.** The same recipe may go on two nights of
  one window, and the same freezer meal may go on two nights while the box holds two
  portions. The reasons:
  - AppPlan.md does not ask for it. It asks that meals be randomised and matched to the
    cook and the time. "No meal twice" is how MM-6 keeps the draw varied, a rule on the
    picker and not on the household.
  - A repeat costs the household nothing physical. The grocery list sums the ingredients
    (two Chilis are two pounds of beef, which is right), and the household can see the
    repeat before it commits (below).
  - The picker still does not repeat on its own. A re-roll of one night avoids a meal the
    other nights hold, so the variety the draw gives is unchanged.

- **A hand-pick may not spend a portion that is not in the box.** This is the one rule
  that does not give way. The portion count is the only number the household cannot argue
  with, and a count that goes below nothing makes MM-12's low-stash warning measure
  something that never happened. The check reads the box under a lock inside the
  transaction, after the night has given up the portion it held. The list counts that
  portion as the night's own too (`HandPick::portionsAvailable()`, the same rule the
  refusal uses), so the two agree: a night holding the last portion lists its meal as
  choosable, shows it as "1 portion left", and takes it again. Refused with a sentence that
  names the meal and the night:
  *"There are no portions of Frozen minestrone left in the freezer, so it can't go on Tue
  13 Jan."*

- **A hand-pick may not put on a meal the household has taken out of circulation.**
  Retiring a meal (MM-15) is the household saying they are not making it again. Choosing it
  by hand would quietly bring it back. Refused with *"Quick Pasta is out of the vault, so
  it can't go on Wed 14 Jan. Bring it back to choose it."* (*the stash* for a freezer
  meal). The page already left retired meals out of the list; the planner now refuses them
  too, so a stale tab or a second caller gets the same answer.

- **A hand-pick may not change a night that has gone by.** That is MM-6's fence and is
  unchanged. A past night is refused before anything else is read.

- **Hand-picks bypass the freezer gate.** The solo-or-15-minute gate (MM-18) decides what
  the picker may draw. A freezer meal the household puts on a shared 30-minute night is
  the household's choice, the way a 60-minute project on a solo night is. The gate still
  binds the picker, and nothing about the picker changes.

- **The contract MM-8 and MM-11 build on: ask first, and the planner refuses in words.**
  - `MealPlanner::handPickChoicesFor(PlanNight $night): array` returns a `HandPickChoice`
    for every meal in the vault: `refusal` (null when the meal can go on the night, a
    sentence otherwise), `alreadyOn` (the other nights of the same window that already
    hold it, as "already on Mon 12 Jan", or several nights joined with "and") and, for a
    freezer meal, `portionsAvailable` (the box plus the portion this night holds). It is
    read without a lock, so it can be out of date by the time of a tap. Freezer meals with
    nothing available come back refused rather than missing, so the caller can say why. The
    Change panel polls it every 10 seconds, so it reads the kitchen clock once and the other
    nights with their meals in one query each; it asks the database eight questions whatever
    the vault holds (`HandPickChoosingTest`).
  - `MealPlanner::chooseMeal()` is the check that counts. It reads the meal again under a
    lock inside the transaction, recipe and freezer meal alike (`SELECT … FOR UPDATE`), so a
    retirement that commits on the other phone first is seen, and one that comes later waits
    for the pick to finish. It refuses with a `PlanningException` whose message is the
    sentence. A refusal writes nothing: the night keeps the meal it had, and so does the
    portion it was holding. `Refusal::of()` passes the sentence on, as MM-8 already does.
  - The Choose list on `/plan` leaves out a meal that would be refused, so the household is
    not offered a tap that fails. A meal already on another night of the window stays in the
    list, labelled "(already on Mon 12 Jan)", because a repeat is theirs to choose.
  - `PlanningException::noPortionsLeft()` now takes the night, so the refusal names it. The
    picker's own path still reaches it only if the count changes under it.

- **MM-11 (bulk-buy pairing) must not make a hand-pick refusal.** A pairing is a preference
  for the draw, like the no-repeat rule was. It can suggest a partner for a meal the
  household chose, and it can say why, but a hand-pick of a meal on its own still goes
  through, and a pairing never blocks one.

- **A note does not re-judge a night; a change of cook or time does (decided in the MM-19
  review).** A hand-picked freezer meal on a shared night was dropped by a note-only edit,
  because `setOverride()` ran the picker's fit check on every override, and the stash's
  gate, which is the picker's, said no. A note does not change what fits a night, so the
  planner now re-judges a meal only when the call changes who cooks or how long they have
  (`setOverride()`). Nothing else about the rule changes: on a locked night a change of cook
  or time keeps the dinner, as MM-8 wrote, unless the change leaves nobody cooking.

  The lock is the only record that the household chose a meal, so an **unlocked** hand-pick
  is the picker's to re-judge when its cook or time changes. That is what unlocking means,
  and the page says so: "Unlock it to give the night back to the picker". A caller that wants
  a choice to survive a one-off change locks it, and the page always does. `chooseMeal()`
  keeps `lock: false` as its default, so the rule has to be read off the lock, not off the
  call.

- **Known and accepted, not fixed here.**
  - Two phones can each see a freezer meal as choosable. The second tap is refused by the
    locked check, and the page says so. The list catches up on its next render, which is
    every 10 seconds while a night's controls are open.

- **What is proved, and where.** `tests/Unit/Planning/HandPickTest.php`: each refusal's
  sentence, its order (retired before portions), and the repeat note's wording.
  `tests/Feature/Planning/HandPickChoosingTest.php`: the same recipe on two nights kept; a
  picker re-roll still avoids a repeat; a freezer meal with two portions spent on two nights;
  a third refused with nothing changed and the night keeping its meal; an empty freezer
  refusal that puts back the portion the night held; a freezer meal on a shared night; a
  retired meal refused by name; the choice list's repeat marks and its refused meals; and a
  past night refusing every choice; a night holding the last portion lists and takes it
  (B1); the recipe row is read `for update` (B2, by capturing the SQL); the list asks the
  database the same eight questions however many meals the vault holds (N1); and a note
  alone keeps an unlocked hand-picked freezer meal (N2). `tests/Feature/PlanChangesTest.php`: the Choose list
  marks a repeat and the repeat is put on; an empty freezer meal is left out; a refusal
  after the stash drained on the other phone names the night. `tests/Unit/Review/RefusalTest.php`
  passes the freezer sentence on with the night named.

## What MM-9 added (the shopping-day post)

The plan and the grocery list go to the household Slack channel the evening before each
shop, once per shop. Demo: [`docs/demos/MM-9.md`](demos/MM-9.md). MM-13's reminders and
MM-10's missed-post alert build on the same job and the same record, so these are the
decisions they inherit.

- **When a post is due: the evening before the shop, at `plan_post_time`, until the shop's
  own time.** `PlanPostTiming` is the rule and it is unit-tested with no database. A shop on
  day S is due from `plan_post_time` on S-1 until S at its time in `shopping_times`
  (Sunday 10:00 by default). The post is therefore **late, never early**: a scheduler that
  was off at 7:00 pm posts when it is next up, even on the morning of the shop, as long as
  the household has not gone shopping.

  *Why the shop's time and not midnight* (decided in the MM-9 review). The first version
  stopped at midnight, so a machine that came back at 8:00 am on a 10:00 shopping day
  never posted, though the plan was still exactly what the household needed. The ticket
  asks for the plan "before each shopping day", and before the shop is the part that
  matters. The cost is that two shops can be due at once: shops on consecutive days with a
  post time earlier in the day than the first shop (an 8:00 am post, Monday and Tuesday
  shops at 10:00) make Tuesday's post due while Monday's still is. `PlanPostTiming::due()`
  returns both, the earlier first, and the scheduled run posts each on its own, so neither
  waits for the other and one's failure does not stop the next.

  *Clock changes.* A post time inside the spring-forward gap (2:30 am on the night Toronto
  skips 2:00 to 3:00) resolves to the hour after, 3:30 am: an hour late, never early. A
  post time that happens twice when the clocks go back is due from the first, and the
  record stops the second from posting again. Both are pinned in `PlanPostTimingTest`.

- **The scheduler runs `milly:post-plan` every minute, and decides for itself.** The
  alternative was `dailyAt(plan_post_time)`, which is read once when the schedule is
  built, so a change on the Settings page would wait for a restart. Read inside the
  command, the setting takes effect on the next minute, and a missed evening is caught up
  (above). Its cost is a settings read and a plan lookup a minute, which is nothing.
  Its output goes to `storage/logs/post-plan.log`. `schedule:work` would otherwise discard it,
  which would lose the one sentence that says why a post did not go out. A quiet run prints
  nothing, so the file only grows when something was said.

  It runs `withoutOverlapping(5)`: a run still waiting on Slack is not joined by the next
  minute's. The claim already stops a double post, so this is about not stacking runs. The
  lock expires after 5 minutes rather than Laravel's default of a day, because a run killed
  halfway (a container restart, out of memory) would otherwise stop every post until the
  next day.

- **A shop is posted at most once, and the record is its own table.** `shopping_day_posts`
  is keyed by the shopping date, not held on `plans`, so the record survives a plan being
  deleted and planned again. `ShoppingDayPost::claim()` takes the right to post with one
  `INSERT … IGNORE`, and falls back to an `UPDATE … WHERE claimed_at IS NULL` only for a
  claim that was given back. MySQL arbitrates a race on the unique key, so two runs cannot
  both be told yes. `ShoppingDayPost::claim()` is checked before the plan is made, the
  message is composed, or Slack is called, so a run started while another waits on Slack
  is refused (`PlanPostCommandTest`).

- **A claim is given back only when nothing can have reached Slack; otherwise it is kept.**
  Three outcomes, each with its own exception (`app/Slack/Exceptions`):
  - *Not posted, so give the claim back and the next minute's run sends it:* the token or
    channel is missing (checked before the claim, so nothing is claimed that cannot post);
    a planning or composing failure; **the connection was never made** (below); Slack
    answering `ok: false` (`not_in_channel`, `invalid_auth`, and so on, each with a sentence
    about what to fix); or a non-2xx HTTP status.
  - *Unknown, so keep the claim and do not send it again on a guess:* the request went out
    and no answer came back (a timeout waiting for the reply, a connection reset after
    sending), or a 2xx came back that is not Slack's own answer (a proxy's page, a cut-off
    body). The post may be in the channel, so only a person re-arms it (`--resend`, below),
    and the sentence names the command.
  - *Posted:* the record gets Slack's `ts` and never loses its claim.

  **A connection that fails before the request leaves is not sent** (MM-9 review, B1). The
  first version kept the claim for every connection failure, so a wifi drop at 7:00 pm
  (DNS failing, cURL error 6) locked the shop out for good: every later run was refused
  as "already under way" and nothing had ever reached Slack. `SlackBot::nothingWasSent()`
  now decides, and cURL's own number decides first: 5, 6, 7 (resolve, refused, could not
  connect), 35 and the other TLS-handshake numbers mean no byte of the request left. Error
  28, a timeout, counts as before only when Guzzle says it was the connect timeout
  (`ConnectTimeoutException`); a timeout waiting for the answer stays unknown. The number
  comes before the class because older Guzzle releases raised `ConnectException` for an
  operation timeout (28) and an empty reply (52) too, and those are after the request
  left. With no number at all, a Guzzle `ConnectException` is taken at its word.

  The one accepted gap: a Slack 5xx is treated as not posted, though Slack may in rare
  cases have accepted the message before failing. Treating every 5xx as unknown would make
  a person re-send after every bad moment at Slack's end, which is the more common case.
  Recorded here so it is a choice, not an oversight.

- **A post Slack never confirmed is re-sent on purpose, by a person, with `--resend`**
  (MM-9 review, B2). After a timeout, or a crash between the claim and the send (a
  restart, out of memory), the claim is kept, and before this the only way out was editing
  `shopping_day_posts` by hand. Now:
  - every refusal of such a shop names the exact command:
    *"A post for the shop on Sun 11 Jan was started at 7:00 pm on Sat 10 Jan, and Slack never
    confirmed it. Look in the channel. If the plan is not there, run: docker compose exec app
    php artisan milly:post-plan --shopping-date=2026-01-11 --resend (it asks before it
    sends)."* The command is never last in the sentence, because the console ends a sentence
    with a full stop and `--resend.` is not a flag anyone can paste;
  - `--resend` needs `--shopping-date`, so the person names the shop rather than getting the
    next one;
  - it asks *"Is the plan missing from the channel, so it should be sent again?"*, default
    no, after saying that sending it again would post it twice if it is there. With nobody
    to answer (no terminal, `-n`), it sends nothing;
  - it **never** re-sends a post Slack confirmed (`posted_at` set), and never a claim taken
    in the last two minutes (`PlanPost::IN_FLIGHT_MINUTES`), which may still be on its way:
    the Slack call times out at 15 seconds, so two minutes is past any send still running;
  - the re-arm is one statement (`ShoppingDayPost::releaseStale()`: no `posted_at`, claimed
    before the cut-off), and the send then claims again like any other, so a re-send racing
    the scheduler still posts the shop once.

  Re-arming is not automatic after some hours, on purpose: the whole point of keeping the
  claim is that the post may be in the channel, and only a person can look.

- **A list that cannot be made does not stop the post, and does not borrow an older list.**
  The dinners are saved first (MM-24), so the post carries them, the cooks and the off-ramps,
  and says in its place: *"The grocery list could not be made just now, so it is not in this
  post. Open the plan and it will try again there."* The failure is reported to the log. The
  post does **not** fall back to the stored list: it may be older than the plan, and a shopping
  list that is quietly out of date is what the household must not be given. The record's
  `list_posted` says whether the list was in the post, and the command warns when it was not.
  The alternative, holding the post until the list can be made, was rejected: the scheduler
  would then retry every minute until the shop, and a household that gets nothing at all is
  worse off than one that gets the dinners and is told where the list is.

- **A post too long for one Slack message is cut, and says where the rest is.** Slack takes
  about 40,000 characters and answers `msg_too_long` past that, which would be retried every
  minute and fail every minute. `PlanPostMessage::fit()` cuts the text at a line under
  `SlackBot::TEXT_LIMIT` (39,000, a margin under Slack's) and ends it with *"The rest of this
  post did not fit in one Slack message. Everything is on the plan: <link>"*. It measures the
  text as it is sent, after escaping, because an ampersand is five characters then. If Slack
  still says `msg_too_long`, the heading and that sentence go out instead, once
  (`PlanPostMessage::short()`), and the record says the list was not in the post. A real
  window is a few hundred lines at most, so this is a guard, not a feature.

- **Nothing in the post can ping the channel.** Dish names, kid off-ramps and notes are the
  household's own text. `SlackBot::prepare()` escapes `&`, `<` and `>`, which turns Slack's
  mention syntax (`<!channel>`, `<@U123>`) into plain text, and puts a word joiner after the @
  in a plain `@channel`, `@here` or `@everyone`, which reads the same and notifies nobody.
  The request also sends `link_names: false`. An email address and Slack's `*bold*`,
  `_italic_` and `~strike~` are left alone: they are only formatting.

- **The post says what `/plan` says, because it is built from the same card.**
  `App\Review\NightCardBuilder::for()` now builds each night's card, moved out of the plan
  page without change so that the page and the post cannot drift apart. The post prints the
  card's cook under the household's own name (`HouseholdSettings::cookLabel()`), its time
  (`timeLabel()`, never the budget alone, MM-20), the kid off-ramp (`PlanNight::kidOffRamp()`,
  moved from the page), the planner's note and the household's own reason as two lines. A
  night off gets no cook and no time, because its line already says who is not cooking.
  `milly:groceries --text` is unchanged: it does not carry the off-ramps, and this ticket does
  not change what it prints.

- **The after-the-shop warning and the nights are carried, as MM-20 asked.** The post prints
  `Plan::groceryListChangedAfterShopping()` under the heading, using the same constant as
  `--text`, and names the nights the plan holds with `NightRuns`, not the window's span.

- **The link comes from `APP_URL`, and opens on home wifi only.** `PlanPost::planUrl()` is
  `APP_URL` plus `route('plan')`, so no host is written into the code. The post says the link
  opens on home wifi, not on mobile data, and the README says the same. `APP_URL` has to be the
  machine's LAN address before the household uses the post; left at `localhost`, the link opens
  on the phone itself. This is the cost of the no-login, LAN-only decision (row 6).

- **The call is made with the Http client, not Laravel's Slack notification channel.** The
  notification channel reads the same two `.env` names (row 4) but does not return the message's
  `ts`, and the record of the post keeps it. `SlackBot` is the only place Slack is called, and it
  applies Slack's escaping of `&`, `<` and `>` at sending, so the preview shows the text as typed.

- **Missing or placeholder Slack settings fail with one sentence, before anything else.**
  `SlackBot::problemWith()` names the setting (`SLACK_BOT_USER_OAUTH_TOKEN` is not set, is the
  `.env.example` placeholder, or does not start with `xoxb-`; or `SLACK_BOT_USER_DEFAULT_CHANNEL`
  is empty). The command prints it as an error and exits 1, with no stack trace.
  **The channel must be quoted in `.env`:** `SLACK_BOT_USER_DEFAULT_CHANNEL="#meal-plan"`. An
  unquoted `#` starts a comment, and the channel is read as empty. The shipped `.env.example`
  had it unquoted, and that was found while walking this ticket.

- **`--dry-run` plans and composes inside a transaction it rolls back.** It is the same code as a
  real send (`PlanPost::preview()`, as `MealPlanner::previewWindow()` does for the picks), so it
  cannot disagree with the post. It needs no token, and it reports whether a real send would be
  refused. It rolls back everything it writes, including the meal-history catch-up that planning runs first.

- **`--now` and `--shopping-date` name a shop; the default is the one `milly:plan` plans next.**
  `--now` posts `nextWindow()`, the shop on or after today, so on a shopping day that has begun it
  is that day's window. That is what `milly:plan` would plan, and it is deliberate: the command is
  a test button, not a second scheduler. Anything that must name the shop should say so with
  `--shopping-date=YYYY-MM-DD`.

- **Known and accepted, not fixed here:**
  - Once a shop is due, a persistent Slack refusal is retried every minute until the shop begins,
    and each attempt is logged. So is a kept claim's refusal, which names `--resend`. That is
    noisy on purpose: the cause should be fixed, and MM-10's alert is the place to surface it to
    the household, since nobody reads `storage/logs/post-plan.log` on their own.
  - The post is not read back from Slack to check it arrived. The `ts` Slack returns is the
    record.
  - A post for a shop that has no plan makes one with the normal picker and no seed, as the
    scheduled `milly:plan` does; the household's own rolls are not reproduced.

- **What is proved, and where.** `tests/Unit/Slack/PlanPostTimingTest.php`: the due evening, the
  post time, each shop's own cut-off, a changed post time, back-to-back shops, two shops due at
  once, the spring-forward gap and the doubled hour, the kitchen clock against UTC.
  `tests/Unit/Slack/PlanPostMessageTest.php`: the message's format, the nights and cooks, the kid
  off-ramp, the notes, the caveat, the list-not-made sentence, the link, and the cut for a post too
  long (measured as sent). `tests/Unit/Slack/SlackBotTest.php`: the placeholder and missing-value
  sentences, escaping, the mentions, and which failures mean nothing was sent (DNS, refused, TLS,
  connect timeout, wrapped by Laravel) and which do not (an operation timeout, a reset, an empty
  reply, and an old Guzzle's `ConnectException` for either).
  `tests/Feature/Slack/PlanPostRecoveryTest.php` (the review's fixes): a DNS failure and a refused
  connection each followed by the next minute posting; a connect timeout given back; a timeout and a
  reset after sending kept, with the command named; `--resend` refused for a confirmed post and for
  one still on its way, sent after a yes, not sent after a no or with nobody to answer, and asking
  for the shop; the "never confirmed" refusal naming the command; `withoutOverlapping`; an
  unreadable 2xx kept; a 5xx and a planning failure given back; no mention reaching Slack; a long
  post cut; `msg_too_long` answered once with the short form; and the shop's own time as cut-off.
  `tests/Feature/Slack/PlanPostCommandTest.php` (Slack faked, nothing sent): a post with each
  night's off-ramp; send-now twice sends once; the scheduler at 6:59, 7:00 and twice in the
  evening; a missed evening caught up before the shop begins and not after; the post time read
  from Settings; a placeholder token that plans nothing; a Slack refusal giving the claim back;
  a connection with no answer keeping it; a second run during the first's Slack call; a list that
  cannot be made; dry-run saving nothing; `--shopping-date`; and the schedule entry.
  `tests/Feature/Slack/ShoppingDayPostTest.php`: the claim, its release, and that a sent post is
  never released.

## What MM-22 added (the picker's and the list's dials on the Settings page)

MM-6 and MM-7 added four settings and left the page half for later, so the household
could only change them with SQL. They are now on `/settings`, in MM-4's shape: the same
Livewire form, the same single transaction, validation that refuses nonsense, and a
"Right now:" line that reads the values back in words. The page now edits all 13
settings. Demo: [`docs/demos/MM-22.md`](demos/MM-22.md).

- **The four settings it covers,** which are every row `docs/use-cases.md` tagged MM-22:
  - `variety_lookback_days`, as "Favourites come back round after about… (days)";
  - `partner_solo_effort_cap`, as "The most time {her name} has on her own", one of the
    three tiers. Its hint says what MM-18 made true: it narrows a solo night's time and
    does not decide whether the freezer is open, so the page does not warn about that;
  - `freezer_meals_on_solo_or_chaos_nights_only`, as a box ticked by default, "Keep
    freezer meals for {her name}'s solo nights and 15-minute nights", with "Untick it to
    let a freezer meal come up on any night." Saved as a real JSON boolean;
  - `store_section_order`, as "Your walk round the store" (below).

  No new setting, and MM-18's key is used as MM-18 left it.

- **A lookback of 0 is allowed, and it means "don't care how recently we had it".** It is
  coherent: the weight is `1 + min(days since, lookback)`, so at 0 every dinner that fits
  gets the same one ticket, stash items included, and last night's dinner is as likely as
  one never cooked. The rule that nothing repeats inside a window is separate and still
  holds, and the hint says so. `NightPickerTest` pins the even draw at 0. **The ceiling is
  90 days.** Past about three months, the weekly vault has every recipe "recent" by the
  time it comes round again, so a larger number only flattens the draw towards never-
  cooked. Not an integer, negative or over 90 is refused in words.

- **The walk is an ordered list of free-text names, edited like the shopping days.** Each
  row is a text field (with the sections in use as suggestions), and Up, Down and Remove
  buttons, 44px each, so it can be reordered one-handed without dragging. Rules, in
  `App\Grocery\StoreWalk` (unit-tested):
  - a name is tidied the way the list reads it (`MergeKey::tidy()`), and a blank row is
    dropped on save rather than refused, because it carries no meaning;
  - **one aisle, one place:** "Produce" and "produce " are one aisle to the list (MM-7),
    so the second is refused, on the later row, with the name in the message. Taking it
    silently would have let the page accept a walk the list reads differently;
  - at most 40 sections (`StoreWalk::MOST_SECTIONS`), 60 characters each (the ingredient
    editor's limit for a section). "Add them all" and the Add buttons stop at 40 rather
    than build a walk that will not save, and say how many were left off; those still
    appear on the list, after the walk;
  - an empty walk is allowed and means A to Z, as MM-7 decided.

- **The sections already in use are offered, not typed from memory.** "Not on your walk
  yet" lists every section the household's ingredients use, one per aisle, first spelling,
  plus `Kid backup` when there are kid foods, since those are on every list. They are
  listed in the order the list will put them (A to Z, after the walk), because the list
  of them is `GrocerySectionOrder::unnamed()`, which is the list's own `sort()` with the
  named ones taken out. Each has an Add button, and "Add them all, A to Z" starts a walk
  that changes nothing until it is rearranged. **A section only pantry basics use is not
  offered**, because pantry basics are listed under "Check you have" whatever their
  section says, so nobody walks to it. A section left off the walk still appears on the
  list, after the walk, as MM-7 decided, and the page says so.

- **"Changes apply to the next plan" was not quite true, so the page now says what is.**
  Dinners, cooks, times and amounts already planned stay as they are until someone
  re-plans or re-rolls (MM-4's promise, and the new dials keep it: `SettingsPageTest`
  saves all three picker dials over a planned window and checks every night is unchanged).
  But three things are worked out when a plan is read, so they reach a plan already out
  straight away, and the save banner names them ("The cooks' names, the aisle order and
  the time beside a solo night's dinner change on them straight away."):
  - the cooks' names (MM-4, `cookLabel()`);
  - **the aisle order.** `GroceryList::of()` sorts sections on every read, so the stored
    list is put in the new order the next time it is opened. Nothing is added, removed or
    unticked, and `grocery_list_changed_at` is not stamped, so no after-the-shop warning
    fires (`SettingsPageTest` pins all three). That is the right behaviour: a re-ordered
    list is the point of the setting, and nothing about what to buy has changed;
  - **the time beside a solo night's dinner**, MM-20's accepted edge: `Pick::timeAvailable`
    is worked out on read, so a solo night that has a dinner shows the new cap beside it.
    **A solo night nothing fitted does not move**: it shows the time its stored reason was
    judged against (so the night agrees with its own explanation, MM-20) until the next
    plain plan run tries it again under the new cap. The cap's hint says both, and
    `SettingsPageTest` pins both.

  The lookback and the freezer rule change only the next draw: a new plan, a `--replan`,
  a re-roll, or a night nothing fitted being tried again (MM-6).

- **The server holds the shape, not just the values** (MM-22 review). The form only posts
  strings and a yes/no, but a hand-built request is answered rather than crashed on:
  - the walk and each row are put back into a plain list of strings on every update
    (`StoreWalk::rows()`), so a row posted as a list or an object, or the walk as a keyed
    object or a string, becomes empty rows the save drops, never a 500 while drawing;
  - the freezer box is required: a posted null is refused with "Nothing was saved."
    instead of falling back to yes. The trap was the property's declared default: with
    `= true`, a null set on the component had come back as `true` by the time `save()`
    ran, so the default is now null and `mount()` fills it. Saving without touching the box stores a JSON `true`.

- **Validation is plain where it can be.** The lookback and cap are Laravel rules on the
  component, like MM-4's numbers; the walk's tidy, repeat and contains rules are the plain
  class above. Messages use her name as typed on the form, as the week's pickers do.


## What MM-21 added (catching meal history up is cheap, and goes with its plan)

`MealPlanner::recordPastNightsAsCooked()` read every plan night ever written and asked the
database about each one (`firstOrCreate`), on every `planWindow()`. A year in, that was
371 queries to record three nights, and 368 to record none. It also ran before
`planWindow()`'s transaction opened, so a plan that then failed had already written history
for the nights of the plan it was replacing. Both are fixed. Demo:
[`docs/demos/MM-21.md`](demos/MM-21.md).

- **The catch-up runs inside the transaction that plans the window.** It is the first thing
  `planWindow()` does inside `DB::transaction()`. A plan that fails leaves no history; the
  next plan that saves writes it. The ticket offered two options, and this is the one chosen:
  - *Inside the transaction.* Chosen. The picker reads history (`MealPool::fromVault()`) a few
    statements later in the same transaction, so the plan is drawn against the history it
    just wrote, whether or not anything else ever ran. At three queries (below) there is no
    cost left to move off this path.
  - *A separate call owned by MM-13's scheduled job.* Rejected. The variety of a plan would
    depend on whether a cron job had run since the last dinner. The page's **Plan these
    nights**, `milly:plan` and MM-9's post would each draw against stale history whenever it
    had not. And MM-13 does not exist yet, so until it did, nothing would catch history up.

  **So MM-13 owns nothing here.** History is caught up whenever a plan is made: by the plan
  page, `milly:plan`, or MM-9's post making a missing plan. That is at least once per shop in
  practice. Between plans it lags, by up to one window. If MM-13 or MM-14 wants history
  current every morning, `recordPastNightsAsCooked(now())` can be called at any time. It is
  one atomic write, idempotent, and reads the instant on the kitchen clock (MM-6).

- **It costs three queries, however long the household has used the app.** The kitchen's
  time zone (which day is today), one question, and one write:
  - *The question:* which past recipe nights have no history row yet. It is one `SELECT
    DISTINCT … WHERE NOT EXISTS (meal_history row for that date and recipe)`, so the database
    answers it, not PHP night by night. A caught-up household gets an empty answer and pays
    two queries.
  - *The write:* one `INSERT IGNORE` of the answer, in date and recipe order. The answer is the
    nights that have gone by since the last catch-up, so a few rows. It is chunked at 1,000 rows only so an import
    with a huge backlog cannot outgrow one statement's placeholders.
  - *What MySQL still reads:* the question scans `plan_nights` and probes
    `meal_history`'s unique key once per past night. With a year of nights (369 rows)
    `EXPLAIN` shows exactly that, and it took 0.4 ms on the development machine. Rows grow by about 365 a year; queries,
    round trips and rows written do not. Accepted.

  **What that costs per minute, now that `milly:post-plan` runs every minute (MM-9).**
  Nothing on an ordinary minute: the command calls `planWindow()` only when a shop's post is
  due, it holds the claim, and the shop has no plan yet. That is once per shop, plus one retry
  a minute while a failure keeps giving the claim back. Each of those is three catch-up queries,
  not one per night ever planned, and when the plan fails the catch-up is rolled back with it.
  Before, a failing plan retried every minute ran the whole scan every minute, and wrote history
  outside the failure each time.

- **Why not the other ways to write it:**
  - *`INSERT … SELECT … WHERE NOT EXISTS`, one statement.* Rejected. In MySQL's
    repeatable-read mode that takes shared next-key locks on the `plan_nights` rows it reads,
    held to the end of `planWindow()`'s transaction. That includes the gap up to tonight's
    row, so a re-roll on the other phone could wait on it. A plain `SELECT` is a consistent
    read and locks nothing; the write locks only the new history keys.
  - *A plain `INSERT`.* Rejected. Two catch-ups racing (the page and the post in the same
    second) would have one fail its whole plan on a duplicate key for a row the other had
    just written. `INSERT IGNORE` on `(cooked_on, recipe_id)` writes each dinner once.
    Older data with two plans holding one dinner on one date also makes one row.
  - *A lower date bound: since the newest history row, or within the variety lookback.*
    Rejected. It would cut the scan, but either bound can silently skip a night: a plan left
    unplanned past the lookback, or history written out of date order by a seeder or an
    import. `MealUsage` counts history for "cooked N times" on `/recipes`, so a skipped night
    is a wrong number there. 0.4 ms a year is not worth that.

- **Unchanged, on purpose:**
  - *When a night counts as history.* At midnight on the household's clock, the same fence
    as `PlanNight::hasPassed()` (MM-6), not at `dinner_time`. Until midnight tonight's dinner
    can still be re-rolled or swapped. A history row written at 6 pm could then name a dinner
    the household swapped at 8 pm, and nothing takes a history row back.
  - *Freezer nights are not recorded.* MM-18 reads the stash's recency from the nights
    holding a portion, so a freezer night needs no history row. Nights off and nights
    nothing fitted have no recipe and are not recorded either.
  - *A recipe on two nights of one window (MM-19's hand-pick)* is two rows, one per night.
    History is one row per recipe per date.
  - *`--dry-run` and `previewWindow()`* roll the catch-up back with everything else, as before.
  - *`rerollNight()` and `chooseMeal()` do not catch history up*, as before (MM-6). A re-roll
    draws against history as of the last plan. Changing that is the variety rule's business,
    which this ticket leaves alone.

- **What is proved, and where.** `tests/Feature/Planning/MealHistoryCatchUpTest.php`. With
  360 recorded nights and three new ones, the catch-up records the three in three queries (the
  old code took 368) and then does nothing in two. Planning a window takes the same number
  of queries after a year of history as after a week, with three that touch `meal_history`.
  A re-plan that MySQL refuses partway (a foreign key, on Wednesday's write) leaves no history
  for the two nights that had gone by, and the next plan that saves writes them. A night is
  not history at 23:59:59 in Toronto, by the clock or by the instant passed in UTC, and is at
  midnight. Two hand-picked nights of one recipe are two rows, two plans holding one dinner on
  one date are one, and freezer nights and nights off stay out. The earlier tests in
  `MealPlannerTest`, `PastNightsTest` and `OneDinnerPerNightTest` pass unchanged.

## What MM-14 added (the kitchen dashboard)

`/dashboard` is the page the spare tablet by the fridge keeps open (MM-1, row 5): the
week at a glance, read from across the room, with nothing to tap and nothing to sign in
to. Demo: [`docs/demos/MM-14.md`](demos/MM-14.md).

- **The route is `/dashboard`, named `dashboard`.** Not under `/kitchen`, which is the
  projects and stash editor (MM-15), and not named `kitchen-*`, because the Kitchen tab
  marks itself on `routeIs('kitchen*')`. It is the sixth link in the navigation, and the
  one link that is a full page load rather than `wire:navigate`: it has its own layout,
  and the recovery script below must not follow the household back to a phone page.

- **It says what `/plan` says, because a night is the same card.** Tonight and the rest of
  the week are `NightCardBuilder::for($night, Pick::fromPlanNight($night, $rules))`, as
  on `/plan` and in MM-9's post: the household's name for the cook, `timeLabel()` (MM-20:
  "15-min chaos (capped from 60-min+ project)", never the budget alone), the kid off-ramp,
  the planner's note and the household's own reason as two things. A night off reads
  "Night off" with `Pick::describe()`'s "Nobody cooking — …" under it; a night nothing
  fitted shows "Nothing fits", the reason and `NightCard::deadEndAdvice()`.

- **"Tonight" is the kitchen's date, read on every redraw.** `CalendarDate::in(now,
  time_zone)`, so at 7:30 pm in Toronto (already tomorrow in UTC) it is still tonight,
  and at midnight in the kitchen the next poll shows the new day. The component holds
  no date, window or plan id between polls; there is nothing to go stale.

- **What it shows, and from where:**
  - *the rest of the week:* the six nights after tonight (`KitchenBoard::NIGHTS_AFTER_TONIGHT`
    — a screen size, not a household value), read by date from `plan_nights` (one row
    per night, MM-6), with a "Shopping Sun 6 Dec, 10:00 am" line where
    `ShoppingCalendar::windowCovering()` says the next shop's nights begin. A window is at
    most seven nights, so the rest of the current window always fits. A date with no row
    reads "Not planned yet";
  - *prep today and tomorrow:* below;
  - *the next shop and prep block:* `App\Reminders\NextBlocks`, from `shopping_times` and
    `prep_block`. A shop stays "next" through the minute it starts, then the next one
    is; a prep block stays "next" ("Now, until 9:00 pm") until it ends. Under the shop:
    the nights its plan holds (`NightRuns`, MM-20), or "No plan yet for …";
  - *projects due:* `KitchenProject::dueOn()` on the kitchen's date, oldest first, "never
    done" / "due today" / "due since Fri 9 Jan", and the next one coming when none is.
    **Read-only:** the done button, a due project landing on the prep block and its
    ingredients on the list are MM-12's. The view marks the spot;
  - *the freezer stash:* every item in the vault (`inTheVault()`, so a retired one is not
    counted) with `portions_left`, marked "low" by `FreezerItem::isRunningLow()`. All
    zero, or nothing kept, is "The freezer stash is empty."

- **The prep and thaw rule (for MM-13): start at dinner time on the night, less the lead
  time in real hours; it is due on the kitchen day that moment falls on.**
  `App\Reminders\AheadOfDinner`, plain PHP, unit-tested:
  - a recipe's prep step uses `recipe_prep_steps.lead_time_hours`, a freezer meal's
    thaw uses `freezer_items.thaw_lead_time_hours` ("Move Frozen minestrone from the
    freezer to the fridge"). A lead time of 0 is part of cooking and never a reminder;
  - so with dinner at 6:00 pm, Wednesday's 24-hour soak is due **Tuesday, start by
    6:00 pm**; a two-hour marinade **Wednesday, by 4:00 pm**; a 24-hour thaw the evening
    before. That is the "thaw reminder the night before" proposed above, worked out from
    the data rather than assumed;
  - **real hours across a clock change:** a 24-hour soak for a Sunday dinner on the
    spring-forward weekend starts at 5:00 pm Saturday on the kitchen clock; *(MM-13
    settled the autumn side: the start is the earlier of real hours and the kitchen
    clock counted back, see "What MM-13 added")*;
  - **the day is the kitchen's:** 11:00 pm in Toronto is the 12th even though UTC says
    the 13th;
  - `DueAhead::isAheadOfTheDay()` is true when the start falls on an earlier day than the
    dinner, read from the real start. That is **the "upstream prep nudge" MM-13 owes**.
    It supersedes `RecipePrepStep::isAheadOfTheDay()` (lead ≥ 24 hours), which ignores
    dinner time — a 20-hour step before a 6:00 pm dinner starts the evening before. The
    old method is left in place, still with no caller; *(removed in MM-13)*;
  - leads are capped at 168 hours by the editors, and the cap now lives at
    `AheadOfDinner::LONGEST_LEAD_HOURS` (the recipe editor and the stash form read it),
    so `lastNightToRead()` always reads far enough ahead.

  **MM-13 calls `PrepReminders::fromSettings()->dueOn($today, $tomorrow)`**: one read of
  the nights (three queries) and the rule, keyed by date. The dashboard reads its nights
  once for everything and calls `PrepReminders::tasksFrom()` and the rule itself.

- **A refresh is at most nine queries, whatever the data** *(MM-27: "at most", plus the
  session's read and write on a real poll; see "What MM-27 added")*. `HouseholdSettings::readingOnce(fn)`
  is new: it reads every setting in one query for the length of the call (a `set()`
  inside it is seen; nothing outside it is cached; it lets go on an exception). Without
  it each `cookLabel()` was a query per card. The rest is one read of the nights plus
  three eager loads, two for the next shop's plan, one for projects, one for the stash.
  `KitchenDashboardTest` counts the statements of one poll with a small week and with a
  year of plans, history, a 40-recipe vault with prep steps, 12 stash items and 10
  projects, and requires the same count, at most 10, with one `settings` query. What
  kinds of dinner there are can skip an eager load (no freezer night, no freezer query);
  how many there are never adds one. *MM-11 added one more, and four more on a board
  showing a dinner with a bulk pack; see "What MM-11 added".*

- **It refreshes itself and recovers by itself.**
  - `wire:poll.30s.keep-alive`. Livewire skips 19 polls in 20 while the browser says the
    page is hidden; a kiosk browser with a dimmed screen may say that, and the board must
    be current the moment someone looks. Walked: the poll fires every 30 seconds in a
    browser and showed a night changed from the command line with nobody touching it.
  - The kiosk layout swallows a poll answered with an error — no "This page has expired"
    box, no error modal waiting for a tap — and asks for the page until it gets a 200,
    then reloads. Walked: with the database stopped the poll got a 500, the page kept the
    last good board, and it reloaded itself within a minute of the database coming back.
    A poll that cannot reach the app at all (wifi, the machine off) is left alone and the
    next poll tries again.

- **Laid out for 1280×800 landscape, one screen, no scrolling.** A dark kiosk layout
  (`layouts/kiosk.blade.php`; light by day since MM-34, see "What MM-34 added") with no navigation, tonight's dinner at 60 px, the rest at
  20–30 px. The page is exactly one screen high (`h-dvh`, `overflow-hidden`): nobody is
  there to scroll it, so a week too long to fit loses its furthest nights at the bottom
  of "The rest of the week", never tonight. Prep shows two items a day, projects three
  and the stash five, each with "and N more". Checked at 1280×800 in headless Chrome
  with a capped solo night, a household note, a two-line freezer dinner, a night off and
  two shops in the week. **The real tablet, its browser's full-screen or kiosk mode and
  the screen staying awake have not been checked**; they are the household's.

- **Deliberately not here:** marking a project done, a due project reaching the prep block
  and the list, and the low-stash flag (MM-12 added them; the board's spot is now "On the
  prep block", see "What MM-12 added"); the reminders as Slack posts (MM-13); anything to
  tap. The dashboard writes nothing, and does not catch meal history
  up (MM-21 leaves that to planning).

## What MM-10 added (going live at home)

The app can run for real on a machine at home: home wifi only, back by itself after a
reboot, backed up every day, and watched from outside so a post that never went out is
noticed. Demo: [`docs/demos/MM-10.md`](demos/MM-10.md). The README's "Running it at home"
is the household's guide.

- *Replaced by MM-39 (see "What MM-39 changed").* **The home deploy is `compose.yaml` plus `compose.home.yaml`,** chosen with
  `COMPOSE_FILE=compose.yaml:compose.home.yaml` in that machine's `.env`, so every
  `docker compose` and `make` command uses both without a flag. One stack definition,
  not a second one to keep in step: the override only binds the port to the LAN address
  (`ports: !override`, because Compose appends port lists otherwise), sets every service
  to `restart: always`, and makes the database passwords required. It is still the dev
  image with the project bind-mounted; a production image was not worth a second build
  path for one household. Updating is `git pull && docker compose up -d --build`.

- **The port is bound to the machine's LAN address, not 0.0.0.0** (`APP_BIND_ADDRESS`).
  "Don't port-forward it" is not enough on its own: a machine at home is often on more
  than the home network — a VPN like Tailscale (the dev machine has a `100.x` address),
  a public IPv6 address that the router may let through, Docker's own bridges — and on
  Linux Docker's published ports bypass the host firewall. Bound to the LAN address, the
  app answers there and nowhere else, including `localhost`. Walked: on the LAN address
  `/up` answered 200; on `127.0.0.1`, the Tailscale address and the VM bridge the
  connection was refused. The cost: the address must be stable (a DHCP reservation), and
  if it changes, Docker cannot publish the port and the app does not start until `.env`
  says the new one. `milly:doctor` and the README's router-change list cover that.
  `compose.yaml` keeps 0.0.0.0 as its default, so a laptop is unchanged.

- **`restart: always` at home, `unless-stopped` on a laptop.** At home the stack must
  come back after a reboot even if someone stopped a container by hand to look at
  something. Walked: Apache exited inside `app` and Docker restarted it with nobody
  touching it. Not walked: a real reboot of the household's machine, which is theirs.
  Note that `docker kill` and `docker stop` count as a person stopping it, so Docker does
  not restart those until the next daemon start; that is Docker's rule, not ours.

- **Which machine is still the household's choice.** What it needs: Docker; on all the
  time, not sleeping, starting Docker by itself after a power cut (on a Mac: Docker
  Desktop starts at sign-in, so the user signs in automatically); a reserved address on
  the home network, preferably wired. The README lists the settings for a Mac and for
  Linux. The open question below stays open until the household names it.

- **The scheduler runs `schedule:run` once a minute, each a fresh process, instead of
  `schedule:work`** (`docker/scheduler.sh`; this changes what MM-2 recorded). Found while
  walking this ticket: `schedule:work` loads `.env` once into its own environment, every
  minute's `schedule:run` inherits that copy, and Laravel never overwrites a variable that
  is already set. So after the database password was changed the scheduler kept the old
  one, and every run was refused until someone restarted the container — the README's
  "Laravel reads `.env` on each run, so nothing needs restarting" (MM-9, for the Slack
  token) was only true of commands run by hand. The loop is a shell that never reads
  `.env`, so each minute's run reads it as it is now. Each run goes to the background, so
  a slow one does not push the next minute back; `withoutOverlapping()` keeps a job from
  running twice, as before. The missed-post alert caught it in the walk: no post, no
  ping, and the check went down at its post time plus grace.

- **Secrets are in `.env` only, and `compose.home.yaml` has no fallback for them.** The
  Slack token, the database passwords and the ping URLs live in the machine's `.env`,
  which is not committed; `.env.example` has placeholders and empties. Compose refuses to
  start without `DB_PASSWORD` and `DB_ROOT_PASSWORD`, and `milly:doctor` says when they
  are still the development ones. Changing a database password on a volume that has data
  goes through MySQL first (`docker/mysql/scripts/change-password.sh`, which asks for the
  password rather than taking it on the command line), then `.env`. Walked for both.
  `APP_ENV=production` and `APP_DEBUG=false` at home: with no login, an error page must
  not show the app's insides to anyone on the wifi, and production makes `make fresh`
  ask before it wipes the household's data.

- **The backup is MySQL's own `mysqldump`, copied into the image from `mysql:8.4`.**
  Debian's client is MariaDB's, whose dumps now open with a line MySQL's own client
  refuses to restore, and MySQL's apt repository has no arm64 build. The binary from the
  same image as the `db` service always matches the server's version and needs only
  libraries Debian has. The dump is `--single-transaction` (a consistent snapshot without
  stopping the app), carries no database name (so it restores into any empty database),
  takes its password from a 0600 defaults file rather than the command line, must end
  with mysqldump's "Dump completed" line, and is written under a temporary name and
  renamed into place. A failed or cut-short dump never looks like a backup, so it is never
  counted, copied, or allowed to push a good one out of retention.

- **One backup a day, at `BACKUP_AT`, or as soon as the machine is next up.** The
  scheduler runs `milly:backup --if-due` every fifteen minutes and it decides, like the
  post: due once the kitchen clock passes `BACKUP_AT` and no backup is dated today. A
  file is named for the moment it was taken on the kitchen clock
  (`milly-2026-01-11-033000.sql.gz`), which is what "dated today" and "newest" read.
  Its zone is `app.schedule_timezone` (the `time_zone` setting, falling back to
  `HOUSEHOLD_TIMEZONE`), so naming a backup needs no working settings table.

- **Retention is a count, `BACKUP_KEEP` (7), in each folder.** A count rather than an
  age, so a machine that was off for a fortnight comes back to seven backups, not one.
  Only files named like a backup are ever counted, copied or deleted, so the folder can
  be a shared one.

- **`BACKUP_AT`, `BACKUP_KEEP` and the folders are in `.env`, not on the Settings page.**
  This is the judgement AGENTS.md asks to have justified. They are not household values
  in AGENTS.md's sense: they describe this machine's disks and its night, as `APP_PORT`
  does. And they protect the database, so they must not live in it: a restore would
  quietly bring back an older retention with the older data, and a page that anyone on
  the wifi can open with no login must not be able to delete the backups by setting
  "keep" to 1. A household that wants to change them edits `.env`, as it does for Slack.

- **The off-machine copy is a second folder, `BACKUP_COPY_DIR`, that something else
  carries away.** The household has not chosen a destination, and the choices (a NAS
  share, a Dropbox / Google Drive / OneDrive / iCloud folder, a USB disk that leaves the
  house) all look like a folder to the machine. So the app copies to a folder and the
  folder's owner moves it: no cloud credentials in the app, nothing extra in the image.
  Each run copies whatever the folder is missing among the backups being kept, so a night
  the NAS was asleep is made up the next run. The folder has to hold a
  `.milly-backup-target` file before anything is copied to it (added in the review, below). `compose.yaml` mounts it at `/backups-copy`
  and sets `BACKUP_COPY_PATH` only when `BACKUP_COPY_DIR` is set
  (`${BACKUP_COPY_DIR:+/backups-copy}`), so the container knows container paths and
  `.env` keeps host ones.

- **Restores run in the `db` container, as root, from scripts in `docker/mysql/scripts`.**
  The app's user cannot create a database, and MySQL's own client is there.
  `make restore-check` restores a backup into an empty scratch database
  (`<DB_DATABASE>_restore_check`), counts every table's rows beside the live database's,
  and drops it; the household's data is only read. `make restore` asks for `yes`, takes a
  backup of the database as it is first, stops `app` and `scheduler`, replaces every table
  with the backup's (so no table newer than the backup is left behind), and starts them
  again, which migrates anything newer. Walked both: a plan and the kid foods deleted by
  mistake were back after the restore. *Changed in the review:* the backup is loaded into
  a scratch database first and swapped in atomically, the safety backup removes nothing,
  and the app is started again even when the restore fails (below).

- **The missed-post alert is a dead man's switch outside the house, pinged after each
  post Slack confirmed.** A machine that is off cannot raise its own alarm, so the alarm
  is the silence. `MISSED_POST_PING_URL` (`.env`, empty means not set up) is any
  healthchecks.io-style ping URL. The scheduled `milly:post-plan` run, after it has
  posted, pings once for **each shop whose post is due, that Slack has confirmed, and that
  has not been vouched for** (`PostCheckIn::owed()`, unit-tested). That rule gives:
  - one ping per shop, however often the scheduler runs — recorded in a new column,
    `shopping_day_posts.checked_in_at`, on MM-9's record;
  - never a ping for a post Slack refused or never confirmed, so every way a post can
    fail (machine off, wifi down, Slack refusing all evening, a timeout waiting on a
    `--resend`) ends in the same alert, which is what MM-9 left for MM-10;
  - a ping that fails is said in the log and tried again the next minute; the run is not a
    failure, because the post went out;
  - a post sent early by hand (`--now` on a Thursday) is vouched for when it falls due,
    which is when the service expects to hear. A ping at the wrong time would make a
    cron-scheduled check expect another one.

  The service is told the schedule as cron, on the kitchen clock: the post time on the
  day before each shopping day (`PostCheckIn::cron()`, "0 19 * * 2,6" with the starting
  settings), which `milly:doctor` prints with the time zone and a suggested one-hour grace.
  **It is not synced automatically:** when the household changes the shopping days or the
  post time, they paste the new schedule. Updating the service through its API would mean
  a second credential in `.env` for one paste a year; the README and `milly:doctor` say
  when to do it.

  Walked against a real healthchecks server in Docker (`docs/demos/MM-10-alert-walk.sh`):
  the check went down a minute after the post time while Slack refused the post (the token
  here is the placeholder), and its webhook fired; once the post was recorded as confirmed
  (a stand-in for Slack's answer) the next scheduler run pinged, once, and it came back up.
  Not walked: a real Slack post, and the household's own account and phone alerts.

- **`MISSED_BACKUP_PING_URL` does the same for the backup, once a day,** once today's
  backup exists on the machine and, when there is a copy folder, off it too. The kitchen
  date of the last ping is kept in the cache (`alerts.backup.checked_in_on`), so a ping
  that failed is tried again on the next run.

- **`php artisan milly:doctor` checks the home deploy against all of this,** in
  sentences, and exits non-zero while anything is left: the port bound to a home-network
  address and `APP_URL` pointing at it (same address, same port), the development
  passwords, `APP_DEBUG` and `APP_ENV`, Slack, the missed-post check and its schedule,
  the backups' age in both folders, and the missed-backup check. Its judgements are
  `App\Deploy\GoLiveChecks`, unit-tested. It is the first thing to run after a power cut
  or a router change.

- **Changed in the MM-10 review**, each from a way the first version could lose a backup,
  leak a secret or not come back:
  - *`make restore` never removes the backup it restores.* Its safety backup is
    `milly:backup --no-prune`: one dump, no copy, no pruning, no check-in. A full run
    removed the oldest backup once there were `BACKUP_KEEP`, which was the one being
    restored, and the restore then failed with the app stopped. It also checks the named
    file is there before anything else, and starts `app` and `scheduler` again whatever the
    restore did. Walked with `BACKUP_KEEP=6` and seven backups, restoring the oldest.
  - *The live database is never emptied on a guess.* `restore.sh` loads the backup into an
    empty scratch database and only then swaps its tables in, all in one `RENAME TABLE`,
    which MySQL does atomically (foreign keys follow a table across databases; checked).
    Walked with a backup that fails on its second statement: "The backup did not load, so
    milly was not touched", the data intact, the app and scheduler running.
  - *A backup is trusted only once it reads back whole.* `gzclose()` is checked, and the
    file is read back to its end and its gzip trailer (CRC-32 and length) compared with
    what went in (`GzipFile`; PHP's reader forgives a missing trailer, so the trailer is
    checked by hand), then `fsync`ed, then renamed. Temporary names carry a random suffix.
    The copy to the off-machine folder is compared by size and `fsync`ed the same way.
  - *The off-machine folder must say it is the real one*: a `.milly-backup-target` file
    the household puts in it once it is mounted. An unmounted NAS or USB disk leaves an
    empty folder at the same path (and Docker makes one if it is missing), so without the
    file nothing is copied and no check-in is sent. `milly:doctor` checks for it, and no
    longer makes a missing folder while it looks.
  - *The ping URL is a secret, and is kept out of the logs.* The HTTP client's error
    messages contain it; `CheckIn` replaces it with the setting's name, and does not chain
    the original exception.
  - *The scheduler finishes what it started on a stop.* On SIGTERM `docker/scheduler.sh`
    starts no new run and waits for those under way; `stop_grace_period: 2m`, and
    `stop_signal: SIGTERM`, because the php:apache image stops containers with SIGWINCH,
    which the loop would have ignored until it was killed. Walked: a stop during a
    20-second run waited for it and exited 0.
  - *No password on a command line:* `change-password.sh` pipes its `ALTER USER` into
    `mysql` from a shell builtin, and the `db` healthcheck uses `MYSQL_PWD`, not `-p`.
  - *A LAN address that is late at boot.* A container that cannot publish its port is left
    *Created*, and Docker does not retry it: `restart: always` only restarts a container
    that started (checked with a container bound to an address the machine did not have).
    The README's "Deploying" gives the fix: `net.ipv4.ip_nonlocal_bind=1` on Linux, and on a
    Mac `docker compose up -d` from cron every five minutes. Rebooting once and checking is
    a gate in the household's checklist.
  - *`APP_DEBUG` is `"false"` in `compose.home.yaml` whatever `.env` says* (checked:
    `.env` saying true, the app reading false; the suite is unaffected).
  - *The alert's schedule comes from the post's own rule*: `PostCheckIn` asks
    `PlanPostTiming::postsAt()` when each shop's post falls due, rather than working out
    "the day before" again, so the two cannot drift.
  - *AGENTS.md now names the exception* this ticket made: the machine's operations
    settings live in `.env`.
  - Left for later (review nits 10 and 13): a manual backup uses up a retention slot, and
    a Docker bridge address in 172.16/12 counts as a home-network address in `milly:doctor`.

- **What is proved, and where.** Unit: `tests/Unit/Alerts/PostCheckInTest.php` (which
  shops are owed a ping, the cron and its words, a Monday shop wrapping to Sunday),
  `tests/Unit/Alerts/CheckInUrlTest.php`, `tests/Unit/Backup/BackupRulesTest.php` (when a
  backup is due, the kitchen date against UTC, the catch-up, retention by count,
  copying, the daily check-in), `tests/Unit/Deploy/GoLiveChecksTest.php`. Feature, with
  HTTP faked: `tests/Feature/Alerts/MissedPostAlertTest.php` (a ping after the post and
  once only, none for a refused or unconfirmed post, a retry after an unreachable or 404
  service, a hand-sent post vouched for when due, not set up, a placeholder URL);
  `tests/Feature/Backup/BackupCommandTest.php`, with real dumps of the test database
  (the dump's contents, the daily catch-up, retention, the copy and a missing copy
  folder, the backup check-in and its retry, a failed and a cut-short dump leaving
  nothing, the password kept off the command line, a bad setting, the schedule entry);
  `tests/Feature/DoctorCommandTest.php`. From the review: `tests/Unit/Backup/GzipFileTest.php`
  (a gzip cut short, or missing only its trailer, is refused), the copy refused without
  the marker, `--no-prune` removing nothing, the ping URL kept out of the output, and the
  doctor neither passing an unmarked folder nor making a missing one.

## What MM-11 added (bulk-buy pairing, the raw split)

Two dinners in one window that share a bulk pack now split it: one big pack is bought,
half goes into the first dinner and the raw half back in the fridge for the second
(AppPlan.md, "Bulk Ingredient Synergy"). Demo: [`docs/demos/MM-11.md`](demos/MM-11.md).

- **The rule is one plain class, used by the picker and by everything that shows a
  plan.** `App\Planning\RawSplitPairing` over `PlannedMeal` (a recipe on a night) and
  `BulkPack` (the pack and its fridge life, already resolved), unit-tested with no
  database (`RawSplitPairingTest`, `BulkPackTest`):
  - the dinners on a window that use a pack split it **two at a time, in night order**:
    the first two share one pack, the next two the next. The ticket says "pair two
    meals", so a third dinner on the same pack is a pack of its own and gets no note.
    Night order is also the best pairing there is: if the second of two consecutive
    dinners is past the fridge life, so is every later one;
  - a dinner with two packs (tacos: beef and tortillas) is paired on each separately;
  - a hand-picked repeat (MM-19) pairs with itself: two bulgogis are one pack.

- **Fridge life is counted from the shopping day, as calendar dates.**
  `BulkPack::keepsRawOn($shoppingDate, $night)`: the shop is day nought, so a two-day
  pack bought on Sunday keeps for Monday's and Tuesday's dinners and not Wednesday's.
  It is `CalendarDate::daysBetween()` on dates, so a 23-hour day at a clock change or a
  shop late in the evening (already tomorrow in UTC) cannot move it. The fridge life is
  the pack's own `fridge_life_days`, or the `raw_split_fridge_life_days` setting when
  the pack leaves it blank (MM-15's editor, MM-4's setting), read once per plan read.
  The window's shopping day is `plans.shopping_date`.

- **The picker prefers a pair by bending its draw, not replacing it.** `NightPicker`
  takes a `WindowMeals` (the shopping day and the recipes on the window's other nights)
  and asks the rule what each candidate recipe would do:
  - **a recipe that would split a pack inside its fridge life gets
    `NightPicker::PAIR_PREFERENCE` (10) times its tickets.** *(MM-27 made it the
    household's `raw_split_preference` setting, 10 to start; see "What MM-27 added".)* Recency still counts: four
    dinners never cooked are a quarter each on their own, and with bulgogi on Monday the
    tacos come up on about 77% of Tuesday's draws; a partner eaten last night is two
    tickets, so twenty, against twenty-two for each dinner never cooked, about 23%. The
    same counts work for a first half: a re-roll of Monday with Tuesday's tacos staying
    prefers a beef dinner;
  - **a recipe that would be a second half past the fridge life is left out of the draw
    whenever another recipe fits the night.** When none does it stays in, because a
    dinner beats a preference; the plan then says to freeze the second half (below);
  - **the freezer's share of the draw does not move.** MM-18 said pairing must not
    quietly drain or close the stash, so only recipes are weighed against recipes: the
    stash's weights are scaled by the factor the recipes' total moved by. Steering away
    from a split past the fridge life therefore cannot hand a night to the freezer, and
    preferring a pair cannot starve it;
  - **when no candidate would split anything, the weights are untouched**, so every
    seed draws what it drew before MM-11. No existing seeded test moved.

  `WindowPicker` builds the window as it goes (kept nights first, then each pick), and a
  single re-roll builds it from the sibling nights. *(MM-27: kept and sibling nights are
  now read from the nights themselves, so a retired recipe on a lock pairs too.)* Only recipes the pool knows carry
  packs: a locked night holding a retired recipe still counts on the list and in the
  notes (below), but the draw does not pair against it.

  **Why a multiplier and not a setting** *(superseded by MM-27: it is a setting now)*. It is the shape of the draw, like "one ticket
  per day since it was cooked", which is not a setting either. The household's dial is
  the fridge life, per pack and in Settings. Ten makes a pair the likely outcome without
  making it certain, and lets variety still win against a partner eaten last night. If
  the household wants to turn pairing down or off, that is a new setting for MM-22's
  "How dinners are picked" section, not a change to this rule.

  **What "never planned past the fridge life" means.** The picker's own picks never
  put a second half past it while another recipe fits the night (`PairingPickerTest`:
  400 whole windows, every split keeps raw; the plain draw on the same vault lands a
  split past the fridge life in over 40 of them). When nothing else fits, the dinner is
  planned and the plan says to freeze the second half.

- **A hand-pick or a locked night past the fridge life is a note, never a refusal**
  (MM-19). `chooseMeal()` and `handPickChoicesFor()` know nothing about packs. The split
  reads as `keepsRaw = false`, and the first night says *"Ground beef: use half, then
  freeze the second half for White Boy Tacos on Wed 9 Dec. Raw, it only keeps until Tue
  8 Dec."*; the second night says *"Ground beef: the half frozen from Beef Bulgogi on Mon
  7 Dec. Thaw it the night before."* Pairing does not suggest a partner in the Change
  panel; that would be a page change for its own ticket.

- **The notes are the planner talking, worked out on read and never stored.** First
  half: *"Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 8
  Dec."* Second half: *"Ground beef: the raw half put back from Beef Bulgogi on Mon 7
  Dec."* `Pick::$splitNote` carries it, and `Pick::explain()` says it after the pick's
  own note and before the picker's reason, so it shows through `NightCardBuilder`
  identically on `/plan`, `/dashboard` and the Slack post, and in `milly:plan`'s Note
  column. It is not `pick_note`, which is what the picker said when it drew that night,
  and never `override_note`, which is the household's (MM-20).

  **Why on read.** A split belongs to two nights. Stored, every path that changes one
  night (a re-roll, a hand-pick, an override, a night moving between plans) would have to
  rewrite the note on the *other* night, and so would editing a recipe's packs or a
  pack's fridge life, which touch no plan at all. The path that forgot would leave
  Monday telling the household to keep beef raw for a Tuesday dinner that is no longer
  beef. It is MM-20's argument for the time available, again. `MealPlanner::picksFor()`
  and `pickFor()` attach it (`splitsFor()` is the splits themselves, and `readWindow()`
  both from one read, which is what the grocery list uses);
  `MealPlanner::splitNotesFor($nights)` does it for MM-14's board, whose nights span two
  plans. `PlanPost` now reads the window's picks once rather than night by night.

- **The grocery list names each half with its night, on the line's own `meals`.**
  `GroceryBasket::needs()` takes the window's splits and labels the need for the pack's
  ingredient "Beef Bulgogi Mon" instead of "Beef Bulgogi", so the merged line reads
  `Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)`, and `… White Boy Tacos
  Wed from frozen)` for a half that has to be frozen. That extends what MM-7 already
  stores and every renderer already prints (`GroceryLine::mealsLabel()`), rather than
  adding a second note beside it, so the page, `--text` and the post needed no change.
  - **The line is the ingredient named like the pack**, compared the way the list
    compares names (`MergeKey::normalise()`): "ground beef" on a recipe is the "Ground
    beef" pack. A recipe whose ingredient is called something else ("Lean ground beef")
    still gets the night notes, but its list line keeps the plain dinner names.
  - **Units still never convert, and one stored row is still one line** (MM-7, MM-23):
    the label is not part of the merge key.
  - **The amounts are untouched, so `AmountLimits::worstLine()` holds as it was**
    (MM-24). A split adds no need and no quantity; `GroceryBasketTest` pins that the
    split list's lines and amounts equal the plain list's.
  - **The list keeps up on its own.** The labels are part of what `isStale()` compares,
    so a pack tagged on a recipe after the plan was made relabels the line on the next
    `currentFor()`, and a tick survives the relabel because the amount did not grow.
    The one visible cost: the first read after this ships relabels any stored line that
    is already a split, which stamps `grocery_list_changed_at`. On a window already
    shopped and not yet over, `/plan` then shows the after-the-shop warning once for a
    list whose amounts did not change. Accepted rather than special-cased: it happens
    once, and a "the meals moved" change has always stamped.

- **What it costs.** `MealPool::fromVault()` loads each recipe's packs and reads the
  fridge-life setting (two more queries per roll). `picksFor()` eager-loads the nights'
  recipes' packs (one more, and the setting when a dinner has a pack). The
  dashboard asks one more question per refresh, whether any shown dinner has a pack,
  and four more (the plans, their nights, the recipes, the packs) only when one does,
  the same four however many plans and packs there are (`RawSplitTest`). The MM-14
  bound of at most ten per refresh still holds for a board with no pack dinner.

- **What is proved, and where.** `tests/Unit/Planning/BulkPackTest.php` (the fridge-life
  maths, day nought, a clock change, a late-evening shop), `RawSplitPairingTest.php`
  (pairing, the notes' wording, the list labels, `fitOf()`), `PairingPickerTest.php`
  (the ratios above, never past the fridge life over 400 windows, the stash's share
  unchanged both ways, the plain draw seed-for-seed when nothing pairs),
  `PickTest.php` (`explain()` order), `GroceryBasketTest.php` and
  `GroceryListTextTest.php` (the line). `tests/Feature/Planning/RawSplitTest.php`: the
  planner over 40 seeds never planning past the fridge life, the notes on a saved
  window, a hand-pick past it kept and noted, a re-roll taking the note away, per-pack
  and Settings fridge life, a re-roll preferring the partner, the list line and its
  frozen variant, the relabel after a pack is tagged and its tick kept, `/plan`, the
  dashboard on both nights, the Slack post, `milly:plan` and `milly:groceries`, no
  hand-pick refused on account of a pack, and the dashboard's fixed query count.

## What MM-12 added (kitchen projects on the prep block, and the freezer stash)

The loop AppPlan.md asks for is closed: a recurring project comes due, goes on the next
prep block, its ingredients go on the list for the shop that buys that block, the
household taps "done" on `/plan`, and what it made goes into the freezer count. A
freezer meal at or under the warning level is flagged and pulls its project forward.
Demo: [`docs/demos/MM-12.md`](demos/MM-12.md).

- **The rules are three plain classes in `app/Kitchen`, unit-tested with no database**
  (`tests/Unit/Kitchen`):
  - `ProjectCadence` — **when a project is due**: never done is due from the start;
    otherwise every X days from `last_done_on`, counted in calendar dates; and a project
    whose freezer meal is running low is due now, whatever the calendar says.
    `reasonBy($date)` says why (`ProjectDueReason`: `never_done`, `due`, `stash_low`),
    the calendar named before the stash.
  - `PrepBlockPlacement` — **where the prep block falls**: `prepDateIn($window)`, the
    night of a window on the prep weekday, and `nextBlockOnOrAfter($date)`, for a window
    that holds none. No weekday in the code: it reads `prep_block` (MM-4).
  - `BlockPlacements` — **which projects go on a plan's block** (*added in the MM-12
    review*; the first version tested `blockFor()`/`dueIn()`, which nothing called, while
    the real rule sat in the database class). `decide()` takes the block, today, the
    projects' cadences, the plan's own rows and the other plans' unfinished ones, and
    returns a `BlockChanges` (add, refresh, remove, take the block);
    `KitchenProjects::placeOn()` only reads, calls it, and writes what it says.
  - `DoneDay` — **which day "done" records, and when it is refused** (also the review; see
    "Done" below).
  - `StashLevel` — **the threshold**: low is at or below `low_freezer_stash_portions`,
    never at 0, never for a retired freezer meal; and the restock arithmetic, which stops
    at 99 (`StashLevel::MOST_PORTIONS`, the stash form's own limit, which now reads it).
  `App\Kitchen\KitchenProjects` is the one door to the database, the way `MealPlanner`
  and `GroceryListBuilder` are.

- **The window that buys for a prep block is the one whose nights include its date —
  exactly as a dinner on that date.** The ticket asked for a rule when a prep block sits
  between two shops. MM-6 already settled it for dinners: a window is calendar dates, the
  shop's time is not part of it, and a shop feeds the nights after it up to and including
  the next shopping day. So the prep block is fed like that night's dinner,
  `ShoppingCalendar::windowCovering($prepDate)`. With the starting settings (shops Sunday
  and Wednesday, prep Monday) Sunday's shop buys Mon–Wed and Monday's prep block. A prep
  block **on a shopping day** is bought by the shop before, like that night's dinner,
  even when the shop that day is earlier than the block: a Wednesday 8 pm block is on
  Sunday's list, not on the 5:30 pm Wednesday shop's. A window is at most seven nights,
  so it holds at most one prep block; a window with none (Wednesday's, with the defaults)
  buys for no project. This needed no household answer: it is MM-6's rule applied to one
  more thing that happens on a date.

- **A placement is stored, in `plan_projects`, not worked out on read.** The ticket asked
  for the choice to be made and recorded; MM-11 worked its notes out on read. Here the
  stored row wins, for three reasons:
  - **"Done" would take the ingredients off the list.** Derived from `last_done_on`, a
    project stops being due the moment it is marked done, so its lines would leave the
    list the household had just shopped with, and MM-7's after-the-shop warning would fire
    for a batch of soup they had just made. Stored, the row stays on the plan, done, and
    the list does not move (`ProjectGroceriesTest`).
  - **A low stash would make the list flap.** The stash moves whenever a night is
    re-rolled or a count typed; derived, a project would come on and off the list with it,
    after the shop as well as before.
  - **AppPlan.md makes it part of the plan:** "once the meals and any due Kitchen
    Projects for the window are set, the system outputs the combined ingredients". A plan
    night copies its cook and time when it is made (MM-3); a plan copies its projects the
    same way.
  One row per project per plan (`unique (plan_id, kitchen_project_id)`), with the prep
  date, the reason it was due (`ProjectDueReason`, a string cast to an enum), and
  `done_on`. Deleting a plan or a project deletes its rows by foreign key.

- **Placing happens in `planWindow()`'s own transaction, after the dinners.**
  `KitchenProjects::placeOn($plan, $window)` runs last in the transaction, so a plan that
  spends the stash down to the warning level puts the project that restocks it on its own
  block. A dry run rolls the placements back with everything else, and
  `previewWindowAndBlock()` hands them out first as plain `ProjectCard`s, so `milly:plan
  --dry-run` prints them ("Their ingredients would be on the list").
  It is part of the plan, not of the list, so MM-24's contract is unaffected: the list is
  still made after the commit, and a list failure cannot take a placement with it. Run
  again on a plan already out (`milly:plan`, which fills in a plan rather than replacing
  it), `BlockPlacements` re-judges: a project that has come due since is added, one not due any more
  comes off, **one already done stays**, and a block that has gone by is left as the
  record of what was on it. **The plan holding the block wins it** when the shopping days
  move (MM-6's rule for nights): an unfinished project on another plan's row for the same
  date comes off that plan. **A project is on one upcoming block at a time**: one still
  waiting on another plan's block, today or later, is not put on a second, so its
  ingredients are not bought twice.

  *So the household sees a change the next time a plan is made*, as MM-4 promised for the
  week's cooks: a project added on `/kitchen`, a cadence edited, or a stash that drops low
  after the plan is out reaches the next plan with a prep block (or `milly:plan` run
  again). Nothing rewrites a plan already out behind the household's back. With the
  default week the next plan with a prep block is made on Saturday evening (MM-9's post),
  so a stash that runs low during the week is on Monday's block.

- **The list: project needs join the same merge, and nothing new defines a key.**
  `GroceryBasket::needs()` takes the plan's project needs after the dinners' and before
  the kid backups, so a line a dinner also wants keeps the dinner's spelling and section
  (MM-7). Each need is labelled with its block: `Carrots — 4 (Chili, Mon prep: Big batch
  minestrone)`. Done or not, a placement's ingredients stay on the list: they were bought
  for it. `KitchenProjects::needsFor()` is two queries (the placements, the ingredients).
  Because the needs come from the placements, MM-7's `isStale()` sees an edited project
  ingredient and `currentFor()` brings the list up to date, ticks kept.

- **`AmountLimits::worstLine()` counts project rows, and the projects are capped at 40.**
  MM-24 asked MM-12 to widen the bound or cap what can be due. Both, in the only way that
  bounds it: `AmountLimits::PROJECTS_MAX = 40`, refused on the project editor ("You
  already keep 40 kitchen projects…"), each with at most 80 ingredient rows like a recipe.
  A project is on a plan at most once and a window holds at most one prep block, so the
  worst line is 999,999.99 × (7 × 80 + 40 × 80 + 60) ≈ 3.8 × 10⁹, inside `decimal(12,2)`.
  `AmountLimitsTest` and `AmountColumnWidthTest` still hold.

- **"Done" is on `/plan`, under the nights, on each project on the window's prep block.**
  It asks first, inline (the `/kitchen` removals' `x-confirm-panel`, not a browser
  dialog), and the question says which day is recorded: *"Mark Big batch minestrone done
  for the Mon 12 Jan prep block? It counts from that day. It adds 6 portions of Frozen
  minestrone to the freezer count."* (or *"…done today, ahead of its Mon 12 Jan prep
  block?"* before it) — because a mis-tap adds a whole batch and there is no undo; a wrong
  count is fixed on `/kitchen` and a wrong date on the project editor.

  **The day recorded is the block's, not the tap's (changed in the MM-12 review, B1).**
  The first version recorded the day of the tap, and the next due date counts from it:
  weekly hummus made on Monday night's block and tapped on Tuesday morning became due
  next Tuesday, missed next Monday's block and landed a fortnight out, with nothing
  saying why. `DoneDay` now records **the prep block's date when "done" is tapped on the
  block's day or after it**, and **the day it was made when that is before the block**
  (made early, it is due early, which can only bring the next block nearer). Of the two
  options the review offered this one was chosen over "measure due against the block's
  week", because it keeps `ProjectCadence` a plain "every X days from a date" and the
  stored `last_done_on` a real date the household can read and edit. **"Done" is refused
  before the shop that buys for the block** — the ingredients are not in the house, and
  the next shop's block can be a week away, so it is a mis-tap; `/plan` shows "Done can be
  marked once it is made, from the Sun 11 Jan shop on." instead of the button — **and once
  the block's window is over** ("Set when it was last made on its page under Kitchen"),
  since the page no longer shows it. Dates are the kitchen's (at 11:30 pm in Toronto it is
  still today).

  `KitchenProjects::markDone()` does it **in one transaction, on rows read under a lock**:
  the project first, so which freezer meal it fills is read under its lock and inside the
  transaction (*review*: the first version read it before), then that freezer meal (the
  planner takes it before it writes a placement, so the two cannot deadlock), then the
  placement; and adds `produces_portions` to `portions_left`, stopping at 99. **The second
  of two phones** waits, reads `done_on` already set, and is refused in a sentence through
  `App\Review\Refusal` (`ProjectException`): *"Nothing changed. Big batch minestrone was
  already marked done on Mon 12 Jan, so its portions are in the freezer count once."* (for
  a fridge project, just the first clause). A refusal is decided inside the transaction
  and thrown after it. A placement whose project was deleted on the other phone is a
  `ModelNotFoundException`, which `Refusal` already words.

- **A retired freezer meal is still restocked by "done".** MM-15 left this half-open:
  its "Still out" said MM-12 should skip a retired item, while the warning it shows on
  removal says the project "will go on doing so until you change that project". The
  warning is what the household was told, and it is also physically right: the soup is
  in the freezer, and the count is what is there (MM-15 kept a retired item's count for
  the same reason). So "done" adds the portions and says *"Frozen minestrone is out of
  the stash, so nothing is planned around it until you bring it back."* What a retired
  item does **not** do is run low: `StashLevel` never flags it, so it never pulls its
  project forward.

- **The picker, the hand-pick and the stash recency agree after a restock, with no new
  code in them.** The picker reads `portions_left` fresh in `MealPool::fromVault()` on
  every roll; MM-19's `chooseMeal()` reads it under a lock and `handPickChoicesFor()`
  reads it on every poll; and a restock is a plain `portions_left` write under the same
  row lock the planner spends under. MM-18's recency is read from the nights holding a
  portion, which "done" does not touch, so **a batch made is not a portion eaten**: soup
  spent last night still draws as eaten last night. `ProjectDoneTest` pins all four.

- **The threshold is MM-4's `low_freezer_stash_portions`, not a new setting.** The ticket
  asked for one "(default 2 portions)"; MM-4 had already added exactly that, seeded at 2,
  on the Settings page since MM-4, and its "Starting settings" row says "used by MM-12".
  Its hint was "Warn when the stash drops to this many portions. Zero means never warn",
  so the rule follows the words: **at or below**, and **0 means never** — which
  `FreezerItem::isRunningLow()` did not honour before (`0 <= 0` was low). It now goes
  through `StashLevel`, so the dashboard's "low" agrees. The hint now says what the value
  also does: *"Flag a freezer meal as low when it drops to this many portions, and put
  the kitchen project that makes it on the next prep block that is planned. Zero means
  never."* No new setting, so no seeder change.

- **What `/plan` shows, and what a poll costs.** Under the nights: **Prep block** (the
  block's date and time, each project with why it is on — "Never done before", "Due since
  Fri 9 Jan", "On early: Frozen minestrone is running low" — what it makes, and Done or
  "Done Mon 12 Jan"); a window with no block says when the next one is and which shop
  buys it. Then **Freezer stash**: every freezer meal in the vault, its count, "Low", and
  either the project that will restock it or "no kitchen project makes it". The page is
  now drawn inside `HouseholdSettings::readingOnce()` (MM-14's tool), and the time zone the
  view printed is read inside it too, so **a poll is 17 statements, down from 49** (35 of
  them were one-setting reads). The kitchen half is at most 7, the same with one project
  and with sixteen (`PlanPageProjectsTest`).

- **The dashboard's MM-12 spot is filled, still with nothing to tap.** "Projects due"
  became **"On the prep block"**: the projects the plan put on the next prep block, done
  ones included; before that block's shop is planned, what planning it will put there
  (the same rule, over the projects as they stand) and *"On the list once the Sun 11 Jan
  shop is planned."* Whether that shop is planned is read off the nights the board has
  already loaded, and the projects and their placements are one joined query, so the
  board is still at most 10 queries a refresh (`KitchenDashboardTest`), plus the
  session's read and write (MM-27).

- **`milly:plan` says what went on the block:** *"Prep block Mon 12 Jan: Big batch
  minestrone (Due Mon 12 Jan), Hummus (Never done before). Their ingredients are on the
  list."* — and `--dry-run` what would ("…would be on the list"). `milly:groceries`, `--text` and MM-9's post carry the ingredients with no change
  of their own, because they render the list.

- **Removing a project takes its placements with it, history included, and says so.**
  Something on a plan now points at a project, by a cascading foreign key, so a done
  placement on a past plan — the record of when it was made — goes too. The review asked
  for either a refusal (as recipes are refused) or a plain warning; **the warning was
  chosen**, because projects have no "retire", so a refusal would mean a project made once
  could never be removed. The `/kitchen` removal now says *"It comes off the prep block on
  Mon 12 Jan, and its ingredients off that shop's list."* for a plan still running, and
  *"The record that it was made on Mon 5 Jan goes with it. The portions it made stay
  counted."* (`KitchenPageTest`).

- **`/plan` wording (review):** the prep block reads *"Mon 12 Jan, 8:00–9:00 pm, bought for
  on the Sun 11 Jan shop, like that night's dinner."*, so a block on a shopping day shows
  which shop buys it. A time range that crosses noon is written *"10:00 am–1:00 pm"*
  (`NextBlocks::timeRange()`, which the dashboard uses too). A window with no block says
  when the next one is **counted from the window on screen**, not from now, so the next
  shop's tab never names a block that falls in the window being cooked out of.

- **Known and accepted, not fixed here:**
  - **"Done" has no undo.** A mis-tap is guarded by the confirmation; past it, the count
    is corrected on `/kitchen` and the date on the project editor. An undo would have to
    take portions back that the picker may already have planned.
  - **The stash form still refuses a count over 99**, and "done" stops there, so a very
    large freezer is under-counted rather than unsavable. 99 is MM-15's bound.
  - **A missed prep block in a one-shop-a-week household** (where each window holds a
    block) can wait a week: the next plan was made while the missed block was still
    upcoming, so "one block at a time" kept the project off it. With shops twice a week
    the next block's plan is made after the missed one.
  - **The low-stash flag is on the pages, not in Slack.** Nothing *pushes* "the soup is
    low" to anyone; MM-13 owns the posts. *MM-13: the prep block reminder now carries
    it, see "What MM-13 added".*
  - **Not seen on a phone or the tablet**: the walk was in a desktop browser.
  - **The dashboard's "before its shop is planned" list** is the cadence rule over the
    projects as they stand (`ProjectCadence::reasonBy()`), not the whole of
    `BlockPlacements`: it does not know about a project waiting on another plan's block,
    which only arises when two upcoming windows each hold a block.

- **What is proved, and where.** `tests/Unit/Kitchen/ProjectCadenceTest.php` (when a
  project is due: cadence, never done, low stash, the reason's order, a clock change),
  `BlockPlacementsTest.php` (placing it: due by the block, a done one kept, an undone one
  re-judged, one upcoming block at a time, taking the block from another plan, a block or
  a plan gone by, a window with no block), `PrepBlockPlacementTest.php` (where the block
  falls, the window that buys it — a shopping-day block included — and the next block
  after a window), `DoneDayTest.php` (the day recorded, and the two refusals), `StashLevelTest.php` (the threshold:
  at or below, 0 never, retired never, the restock cap), `ProjectCardTest.php` (the
  wording). `tests/Unit/Grocery/GroceryBasketTest.php` (project needs after the dinners,
  merged by MM-7's key, labelled), `AmountLimitsTest.php` (the widened bound),
  `tests/Unit/Review/RefusalTest.php` (the done-twice sentence).
  `tests/Feature/Kitchen/PrepBlockPlacementsTest.php` (the planner placing, re-judging,
  keeping a done one, one block at a time, the dry run, `milly:plan`),
  `ProjectGroceriesTest.php` (the list, `milly:groceries` and `--text`, a done project's
  lines staying with no stamp, a tick through a re-roll, a removed project),
  `ProjectDoneTest.php` (the date, the stash, done twice, the interleaved race with the
  locking reads captured, nothing read before the locks, a retired item, the cap, the
  picker, the hand-pick and the recency agreeing, and B1: done the morning after puts it
  on the very next block; done before the shop and after the window refused). `tests/Feature/PlanPageProjectsTest.php` (the page, the confirm, two
  phones, the refusals, the stash counts and flag, the poll's queries),
  `KitchenDashboardTest.php` (the spot, before and after the plan, the zero threshold,
  the query bound, a block across noon), `KitchenPageTest.php` (removal says the history
  goes), `ProjectEditorTest.php` (the 41st project refused),
  `SettingsPageTest.php` (the hint).

## What MM-13 added (the daily reminders in Slack)

Slack now says, without anybody opening the app, what to start ahead, when to shop,
what is on the prep block, and what is for dinner tonight. Demo:
[`docs/demos/MM-13.md`](demos/MM-13.md).

- **Four reminders, each one Slack message, each at most once per kitchen day.**
  `App\Enums\ReminderKind`, stored as strings:

  | Kind (`--kind`) | Due from | Until | What it says | Not sent when |
  | --- | --- | --- | --- | --- |
  | `prep` | `prep_reminder_time` (8:00 am) | midnight | every soak, marinade and thaw that has to **start** from where the last prep reminder sent stopped (normally 8:00 am today) until 8:00 am tomorrow, for a dinner still to come, in the dashboard's words: *"Soak the beans — Start by 6:00 pm today · for Chili tomorrow"*, *"Move Frozen minestrone from the freezer to the fridge — Start by 6:00 pm today · for dinner tomorrow"* | nothing starts in that span |
  | `shop` | the shop's own time, on a shopping day | midnight | "Shopping now, 10:00 am", or "Shopping today, 10:00 am — this reminder is late" when sent 5 or more minutes after it; the nights the list buys for (`NightRuns`), the kitchen projects on that plan's prep block, the link | never: a shop with no plan says there is no list yet, and where to make one |
  | `prep_block` | the block's start | the block's end | each project on the block with why it is there and what it makes (`ProjectCard`), and every freezer meal running low (`StashLine`) | never: an empty block says why (nothing due, or its shop has no plan) |
  | `dinner` | `daily_dinner_reminder_time` (3:00 pm) | `dinner_time` | tonight's dinner, the cook and the time, the kid off-ramp, the planner's note (with MM-11's raw split) and the household's reason | never (below) |

  The rule is `App\Reminders\ReminderTiming`, plain values, unit-tested; the wording is
  `App\Reminders\ReminderMessage`, also plain; `App\Reminders\DailyReminders` is the one
  door that reads the database for them.

- **The once-only key is the kind and the kitchen day: `reminder_posts (kind, day)`,
  unique.** `prep` + the day it is sent, `shop` + the shopping date, `prep_block` + the
  block's date, `dinner` + the night. No subject is needed, because each kind is at most
  one message a day. It is a table of its own rather than rows in `shopping_day_posts`,
  which is keyed by the shopping date alone and carries the post's own columns.

- **MM-9's claim is shared, not copied.** The claim itself moved into
  `App\Slack\PostClaim` (table + key): one `INSERT … IGNORE`, the `UPDATE … WHERE
  claimed_at IS NULL` fallback, `release()` only while nothing was confirmed,
  `releaseStale()` for `--resend`, `markPosted()`. `ShoppingDayPost` now delegates to it
  with no change in behaviour (its tests are untouched), and `ReminderPost::claimOn()`
  uses it. `App\Slack\ReminderSender` applies MM-9's rules to a reminder: Slack not set
  up is refused before anything is claimed; the claim is taken before Slack is called;
  it is given back on `PlanNotPosted` (Slack said no, or the connection was never made —
  `SlackBot::nothingWasSent()`), and **kept** on `PlanPostUnconfirmed`, with the
  sentence naming `milly:remind --kind=… --date=… --resend`, which asks first, refuses a
  confirmed reminder and one claimed in the last two minutes (`PlanPost::IN_FLIGHT_MINUTES`).
  Every post goes through `SlackBot::post()`, so the reminders get its escaping, mention
  guard, connect-phase rule and length guard; `post()` now takes what is being posted
  ("the prep reminder for Tue 13 Jan") for its sentences, defaulting to MM-9's "the plan".
  The exceptions keep MM-9's names.

- **Late, never early, as the post.** Each reminder is due from its time until it is no
  use: the dinner reminder until dinner (a reminder set at or after dinner time is due
  until midnight rather than never), the prep block until its end, the prep and shop
  reminders until midnight. None runs past midnight, so the only day a moment can be due
  for is the **kitchen's date** (`CalendarDate::in($now, time_zone)`): at 7:30 pm in
  Toronto, already tomorrow in UTC, it is still today's. A time the clocks skip is an hour
  late; a doubled one is the first, and the record stops the second. All pinned in
  `ReminderTimingTest`.

- **The prep reminder starts where the last one sent stopped, and runs to the prep time
  tomorrow** (*changed in the MM-13 review, B1*). Listing a day's starts at 8:00 am would
  miss a 12-hour overnight soak starting at 6:00 am; listing today and tomorrow, as the
  tablet does, would say everything twice. The first version listed "from today's prep
  time to tomorrow's", recomputed from the setting each day, and the review found the
  gap: Monday's 8:00 am reminder covered to Tuesday 8:00 am, the household moved the time
  to 8:00 pm, Tuesday's covered from 8:00 pm, and Wednesday's chili soak (Tuesday 6:00 pm)
  was never sent. Moving the time earlier listed the overlap twice, and a missed day lost
  the small hours after it. Now each prep reminder records the moment its list ran to,
  **`reminder_posts.covers_until`**, written with the claim (so a send Slack never
  confirmed counts too; one given back does not), and the next one starts there
  (`ReminderTiming::prepCovers()`, unit-tested; `ReminderPost::lastPrepCoverBefore()`):
  - **so every start is in exactly one prep reminder that was claimed for sending**, and
    none is skipped across a changed time or a missed day. With none sent before, it
    starts at today's prep time;
  - **a start already gone by when the reminder is sent says so**: *"Soak the beans —
    Overdue: it should have started by 6:00 pm today · for Chili tomorrow"*. That is what
    moving the time later past a start, or the machine being off, costs, and late is
    better than never for a soak whose dinner is still ahead;
  - **only starts for a dinner still to come are listed**, so after a week off the reminder
    does not recite last week's soaks. It never reaches back more than
    `ReminderTiming::LOOK_BACK_DAYS` (8: the longest lead and a day), which bounds the read;
  - a day with nothing to start records nothing, so the next one also covers that day's
    span: a soak a re-roll added there later is still said.
  The tasks are MM-14's rule (`AheadOfDinner` over `PrepReminders`, which the tablet shows)
  cut to that span, and worded with `forWhat()`, so a soak that starts the day before says
  "for Chili tomorrow" — `DueAhead::isAheadOfTheDay()`'s case in words. Because the text
  depends on when it is sent (overdue or not), the preview composes each reminder at its
  own time, and chains the prep reminders the way sending them would.
  **Why 8:00 am:** a new setting, `prep_reminder_time`, on the Settings page beside the
  daily reminder. The AppPlan example is "soak beans tonight for tomorrow's chili", and a
  24-hour soak or thaw for a 6:00 pm dinner starts at 6:00 pm the day before, so the
  reminder must come before that on that day; the morning gives the whole day to plan
  around it. An evening time would tell the household a day and a half early. It is a
  Setting, so a household that prefers otherwise moves it.

- **What each says when there is no dinner** (decided here, each tested):
  - *nothing planned tonight:* sent — *"Tonight, Thu 15 Jan: nothing is planned yet."* and
    the link. It is the evening the household most needs to know, and with the default
    week MM-9's post plans every window, so an unplanned night means something went wrong.
    It does **not** plan one: the reminders only read (below);
  - *a night off:* sent, one line, *"Tonight, Mon 12 Jan: Nobody cooking — Out for
    dinner"*, so the other partner knows too;
  - *nothing fits:* sent, with the cook and time, the picker's reason and *"Add something
    that fits, or put a dinner on by hand:"* and the link;
  - *nothing to start ahead:* the prep reminder is not sent ("nothing to soak" is not
    news), and nothing is claimed, so a soak added by a re-roll later that day still goes
    out (late, never early).

- **Slack says what the tablet says, because it is built from the same parts.** Tonight
  is `NightCardBuilder::for($night, Pick::fromPlanNight($night, rules)->withSplitNote(…))`
  with `MealPlanner::splitNotesFor()`, exactly as `/dashboard` builds it: the cook under the
  household's name, `timeLabel()` (never the budget alone), the kid off-ramp, then
  `Pick::explain()` (the planner's note and MM-11's raw-split note) and
  `NightCard::householdNote()` ("Just this date: …") as two lines — MM-20's rule that the
  planner's words and the household's are two things. The shop's projects are
  `KitchenProjects::onPlan()`, `/plan`'s; the block's are its `plan_projects` rows as
  `ProjectCard`s; the stash is `KitchenProjects::stash()`.

- **The low freezer meal is in the prep block reminder** (MM-12's idea, use case moved to
  built): under the projects, *"Freezer stash running low: • Frozen minestrone — 1
  portion. Big batch minestrone is on this block."*, or `StashLine::lowNote()` when the
  project that makes it is not on this block, or when nothing makes it. It fits there
  because the block is when the household can do something about it. There is no
  separate "stash is low" post: a count can drop on any re-roll, and a message per drop
  would be noise.

- **`milly:remind` runs every minute, on its own lock.** Like `milly:post-plan`: it reads
  the times from Settings on each run (a change takes effect the next minute), catches a
  missed time up, and logs to `storage/logs/remind.log` (a quiet run prints nothing).
  `withoutOverlapping(5)`, and its own command rather than a step inside
  `milly:post-plan`, so a post waiting 15 seconds on Slack does not hold a reminder up, nor
  the other way round. `--kind=dinner --date=YYYY-MM-DD` sends one now (still once);
  `--dry-run` prints what is due and claims nothing; one reminder's failure does not stop
  the next.

- **`milly:reminders` lists the next seven days without sending, claiming or planning
  anything.** Today and the six days after, each reminder at its time, its text as it
  would be sent, and where it stands: sent, being sent, never confirmed (with the
  `--resend` command), gone by, due now, or "goes out then, or late until …". It calls
  `DailyReminders::compose()`, the code the sender calls, and composing only reads.
  `RemindCommandTest` pins both halves: the week's preview, then the scheduler run a
  minute before and at each reminder's time, which must send nothing and then exactly the
  preview's text; and a listener that sees no insert, update or delete during a preview.
  The preview is the plan as it stands now: a night re-rolled on Thursday changes Friday's
  reminder, which is the point.
  A reminder already sent (or claimed and never confirmed) shows its state and not its
  text: composed again from today's plan and settings, it could say something it never
  said (found re-walking the review's fix).

- **The reminders stay out of MM-10's missed-post alert.** That check's schedule is the
  plan post's (the post time the evening before each shop, given to the service as cron),
  and a ping means "this shop's post was confirmed". A reminder pinging it would either
  vouch for a post that never went out or, between ticks, mean nothing; a second check
  for the reminders would be a second ping URL in `.env` and a second schedule to keep in
  step with four settings by hand. The post's check already proves twice a week that the
  machine, the scheduler and the bot work, which is what a reminder failing would mostly
  mean. A reminder Slack refuses is retried every minute and said in `remind.log`, as the
  post's are. If the household wants a daily heartbeat, a ping after the confirmed dinner
  reminder is the place, with its own URL; it is left as an idea.

- **The MM-14 review's three items:**
  - *(a) The clock changes.* `AheadOfDinner::startBy()` is now **the earlier of** the lead
    in real hours and the same kitchen-clock time counted back. Spring forward (Sun 8 Mar
    2026): a 24-hour soak starts at 5:00 pm Saturday (real hours; the beans still get 24).
    Fall back (Sun 1 Nov 2026): a 24-hour thaw starts at 6:00 pm Saturday, by Saturday's
    dinner, where real hours alone said 7:00 pm. So a task always gets at least its hours,
    and never starts later on the kitchen clock than counting back says; an hour longer to
    soak or thaw is harmless. Both pinned in `AheadOfDinnerTest`, and nothing else moved.
  - *(b) One function.* `App\Settings\TimeOfDay::on($time, $date, $zone)` is the one place a
    stored "HH:MM" becomes a moment; `HouseholdSettings::at()`, `AheadOfDinner::dinnerOn()`,
    `NextBlocks`, `PlanPostTiming` and `ReminderTiming` all call it.
  - *(c)* `RecipePrepStep::isAheadOfTheDay()` is removed, with the three test lines that
    exercised it.

- **Known and accepted, not fixed here:**
  - A plan changed after a reminder went out is not re-sent: a Wednesday re-rolled at 4:00
    pm keeps the 3:00 pm dinner reminder in the channel. The dashboard and `/plan` are
    current; a correction post would be a new kind with its own key.
  - The shop reminder is at the shop's time, as the ticket asked, not before it; MM-9's post
    the evening before is the one that carries the list. It stays due until midnight, so a
    machine back in the evening still says what was bought for which nights; past
    `ReminderMessage::ON_TIME_MINUTES` (5) after the shop it says "Shopping today, 10:00 am —
    this reminder is late" rather than "now" (MM-13 review). Ending it at the shop was the
    alternative; the late wording was chosen because the projects on the list are still news.
  - **A soak a re-roll adds after that day's prep reminder went out is not sent** when its
    start falls inside the span already sent: the next reminder starts where that one
    stopped. (Added on a day whose reminder had nothing to send, it is sent, because that
    day recorded nothing.) The dashboard shows it. Fixing it means remembering each start
    that was said, not a span; recorded rather than built (MM-13 review).
  - *(Fixed in MM-27: the thaw is now a task in `PrepReminders`, on the tablet and in the
    prep reminder the day before.)* The frozen half of a raw split (MM-11: *"Thaw it the night before"*) is in that night's
    dinner reminder only, not in the prep reminder the day before. `PrepReminders` makes
    tasks from prep steps and freezer meals, not from splits, so the tablet has the same gap.
    Closing it means a split-thaw task in `PrepReminders::tasksFrom()` with the window's
    splits read beside the nights; found while walking this ticket and left for its own.
  - MM-9's accepted gap holds: a Slack 5xx counts as not posted, so in rare cases a
    reminder could arrive twice.
  - **Slack's `msg_too_long` is answered once with a short form** (the first line and *"The
    rest of this post did not fit in one Slack message. Everything is on the plan: …"*), as
    MM-9's post does, rather than given back and refused every minute (MM-13 review). It
    is a guard: the text is already cut to `SlackBot::TEXT_LIMIT` before sending.
  - Not walked against a real Slack channel or on a phone; that is the household's (the
    demo lists the steps).

- **What is proved, and where.** `tests/Unit/Reminders/ReminderTimingTest.php` (each kind's
  span, a minute either side of every time, 7:30 pm Toronto against UTC, a late-evening
  reminder, a reminder set after dinner, changed settings, the spring gap, the autumn day,
  the key), `ReminderMessageTest.php` (each message, a night off, nothing fits, nothing
  planned, the soak and the thaw, a start after midnight, nothing to start, the shop with
  and without a plan, the block with projects, a done one, the low stash and an empty
  block), `AheadOfDinnerTest.php` (the autumn thaw and both clock changes), and
  `tests/Unit/TimeOfDayTest.php` (`on()`). `tests/Feature/Reminders/RemindCommandTest.php`:
  the soak and the thaw on their days and not a minute early, nothing sent for nothing to
  start, the dinner reminder, once-only over three runs, a run refused while another holds
  the claim, tonight across midnight UTC, the night off / nothing fits / nothing planned,
  the raw split and the household's reason, the shop and the block (with the low stash, and
  nothing after the block), a refusal and a connect failure given back, an unanswered send
  kept and `--resend` (no, yes, then refused), a placeholder token claiming nothing, bad
  flags, `--dry-run`, the times read from Settings, the schedule entry, and the preview
  (the week's contents, no writes, sent and unconfirmed states, and the preview against
  the sender at every reminder's time). `ReminderPostTest.php`: the claim on the new table.
  From the review: `ReminderTimingTest` (where a prep reminder starts after a send, a moved
  time either way, a missed day, the look-back bound, an empty span), `ReminderMessageTest`
  (overdue wording, the late shop, the short form), and `RemindCommandTest` (8:00 am to
  8:00 pm after a send still sends the 6:00 pm soak; 8:00 pm to 8:00 am sends it once; a
  missed day still sends the 6:00 am start; a dinner gone by is left out; `covers_until`
  recorded; the late shop; `msg_too_long` answered once).

## What MM-25 added (loose ends from the MM-15 review)

Five small things MM-15's review left. Four are fixed with a test; the fifth is the
household's to answer. Demo: [`docs/demos/MM-25.md`](demos/MM-25.md).

- **A model's clean-up no longer stops the listeners after it.** `Recipe` and
  `KitchenProject` delete their polymorphic ingredients in a `deleting` listener that
  was an arrow function, so it returned the delete count. `deleting` is a halting event:
  Eloquent stops at the first listener that returns anything but null, and a count is
  never null (0 included). So any `deleting` listener registered after it — an observer,
  a package, a later ticket — silently never ran. Both now return nothing.
  `RecipeTest` and `KitchenProjectTest` register a second listener and see it run, with
  ingredients and with none.

- **"That name is on the list twice" is one rule, `App\Support\ListedOnce`,** used by the
  bulk ingredients, the freezer stash and the kid foods through `EditsRows::notListedTwice()`.
  The three copies compared names by case only. The three tables are
  `utf8mb4_unicode_ci`, where accents do not count either, so "Crème fraîche" and
  "Creme fraiche" as two new rows passed the form and broke the save on the unique
  index: a server error (walked: `UniqueConstraintViolationException`, nothing written).
  The rule now compares the way the column does — case and accents ignored, trimmed, a
  space in the middle still counts, "ß" as "ss" — and marks both rows, as before. It is
  a close copy of the collation, not the collation; the save is one transaction, so a
  pair that ever slipped past would still write nothing. `ListedOnceTest` (unit) and
  `ListedOnceEditorsTest` (each page).

- **A new freezer meal's thaw time is a setting, `default_thaw_lead_time_hours`, 24 to
  start.** It is on `/settings` → "Planning rules" as "Thaw time for a new freezer meal
  (hours)", in MM-4/MM-22's shape: one form, one transaction, the same 0–168 range as a
  freezer meal's own thaw time (`AheadOfDinner::LONGEST_LEAD_HOURS`, so both refuse the
  same numbers in the same words), and a hint that says what it does not do. **It only
  pre-fills a new row on `/kitchen`.** Each freezer meal keeps its own
  `thaw_lead_time_hours`, which is what MM-13's thaw reminder and MM-14's dashboard read,
  so changing the setting changes no existing meal and no reminder (`KitchenPageTest`).
  `HouseholdDefaultsSeeder` adds the row on the next boot without touching the others
  (walked: `make seed` on a database from before MM-25 added it at 24). The 24 written
  into the factory and the example seeder stays: those are sample data, not a default.

- **The 7-day cadence a new kitchen project starts with stays in the code. Decided, not a
  setting.** A thaw time is a property of the household's freezer and how they thaw, so
  one usual value makes sense. A cadence is a property of each project — stock monthly,
  hummus weekly — and there is no household-wide "usual" to set. Seven is also the
  shortest cadence that means anything: there is one prep block a week (MM-4), so any
  cadence under seven days lands on the next block exactly as seven does. "Every prep
  block" is the honest starting guess, and the field is required and edited per project.
  If the household ever gets two prep blocks a week (the gap in `docs/use-cases.md`),
  revisit it then.

- **A raw split's fridge-life range is kept in one place, `BulkPack`.**
  `SHORTEST_FRIDGE_LIFE_DAYS = 1` and `LONGEST_FRIDGE_LIFE_DAYS = 14`. The Settings page
  (the default) and the bulk-ingredient editor (a pack's own) validate against them, put
  them on the box's `min`/`max`, and name the longest in the refusal; before, each wrote 14
  down for itself. MM-11 reads them too: **`BulkPack::fromModel()` reads a stored value
  outside the range as its nearest end** (`keepableDays()`), and so does
  `BulkIngredient::fridgeLifeDays()`. Only SQL or an import (MM-5) can store one, since
  both pages refuse it; the pairing then works to the numbers the pages enforce rather
  than keep beef raw for a month, and the page still shows the stored value and refuses
  it until it is fixed. `BulkPackTest`, `BulkIngredientTest`, `FridgeLifeBoundsTest`.
  MM-5's import should validate against the same constants.

- **Decided by the household in MM-5: a recipe with no ingredients is refused** (see
  "What MM-5 decided", below).

## What MM-5 decided (asked of the household)

- **A recipe needs at least one ingredient.** The recipe editor refuses the save with
  "Add at least one ingredient", and MM-5's import (and MM-29's recipe file, which it
  reads recipes through) must refuse it too, naming the recipe. The household's reason:
  a meal made only from the cupboard still has ingredients, they are just "check for
  them" rather than "go buy", which is the existing *Something we probably already have*
  tick (`pantry_basic`) and the list's **Check you have** section. Kitchen projects are
  not covered: soaking beans buys nothing, so an empty project list stays allowed.
  Recipes already stored without ingredients are not touched or hidden from the picker;
  the editor asks for one the next time they are saved. If a real use for an empty
  recipe turns up, the household will say so. `RecipeEditorTest`.
- **Loading the household's data leaves the sample recipes in place.** The import adds
  and updates by name and never deletes; the household retires the samples from
  `/recipes` themselves when they are ready.
- **MM-5 closed without an artisan import.** The household will load its recipes as
  recipe files written by the recipe agent (MM-32) and uploaded on `/recipes` (MM-29),
  so MM-29's file and validator are the one way in for recipes, and they keep the two
  rules above: at least one ingredient, and never delete. Kid foods, kitchen projects
  and the freezer stash are few enough to type in on their own pages (MM-15); no file
  format exists for them. A bulk import for those is a new ticket if it is ever wanted.


## What MM-27 added (the review leftovers from MM-11, MM-13, MM-14 and MM-22)

Twenty non-blocking findings from four independent reviews. Each is fixed with a test, or
settled here with the reason it stays. Demo: [`docs/demos/MM-27.md`](demos/MM-27.md).

### The frozen half of a raw split is thawed the evening before (from MM-13)

- **It is a prep task now, so the tablet and Slack both say it in time.** MM-11's note on
  the second night says *"Thaw it the night before"*, but only that night's own dinner
  reminder carried it. `PrepReminders::halvesToThaw($splits)` turns every half that has
  to be frozen into an `AheadTask::thawHalf()` (*"Ground beef: move the frozen half from
  the freezer to the fridge"*, *"for White Boy Tacos tomorrow"*), and `AheadOfDinner`
  places it like any thaw. `tasksFrom($nights, $splits)` takes the splits beside the
  nights; `dueOn()` reads them with `MealPlanner::splitsAcross($nights)`, which is also
  what `splitNotesFor()` now words, so the dashboard reads the splits once for its notes
  and its prep. Cost: the one "any pack?" question, plus four only when a dinner has a
  pack, as MM-11 measured for the notes.
- **The lead is 24 hours, `RawSplit::FROZEN_HALF_THAW_HOURS`, and it is not a setting.**
  It is the number in the note's own sentence: 24 hours before dinner is dinner time the
  evening before, which is "the night before" on every day of the year, and the
  `AheadOfDinner` rule keeps it so across both clock changes (5:00 pm Saturday in spring,
  6:00 pm in autumn) and on the kitchen's date (`SplitThawTest`). The note and the task
  cannot disagree because they are one number. `default_thaw_lead_time_hours` (MM-25) was
  not borrowed: it is "what a new freezer meal starts with" and its hint says it changes no
  reminder. If the household wants a different time for a frozen half, that is a setting
  for its own ticket, and the note's words would have to follow it.
- Tested: `SplitThawTest` (unit: the task, none when the raw half keeps, both halves, the
  evening before, 7:30 pm dinner past midnight UTC, both clock changes); `RawSplitTest`
  (the tablet's "Prep tomorrow", then "Prep today"); `RemindCommandTest` (Tuesday's 8:00 am
  prep reminder for Wednesday's tacos, and nothing on Monday).

### Bulk-buy pairing (from MM-11)

- **A locked night holding a retired recipe now counts in the draw.** `WindowPicker::pick()`
  takes `keptMeals`, the kept nights' recipes built from the nights (packs included) by
  `MealPlanner::plannedMealsOf()`, and a single re-roll builds its window from the sibling
  nights the same way. The pool no longer decides what the window holds, so a re-plan
  cannot put the second half of a split past the fridge life behind a retired bulgogi's
  back. `RawSplitTest`: 30 re-plan seeds and 30 re-roll seeds, never past it.
- **When the first dinner is itself past the fridge life, the pack is frozen on the
  shopping day.** Only a hand-pick or a lock can do it. Neither half keeps raw to its
  night, so "use half, then freeze the second half" was wrong advice. `RawSplit` now
  knows `firstKeepsRaw`, and says: *"Ground beef: raw, it only keeps until Thu 15 Jan, so
  freeze it in two halves on the shopping day, Wed 14 Jan, one for this dinner and one for
  White Boy Tacos on Sat 17 Jan. Thaw this half the night before."* and on the second
  night *"Ground beef: half of the pack frozen on the shopping day, Wed 14 Jan (the other
  half is for Beef Bulgogi on Fri 16 Jan). Thaw it the night before."* Both list labels
  say "from frozen", and `halvesToThaw()` gives both nights a thaw.
- **A half that has to be frozen for the very next night is frozen at the shop too**
  (MM-27 review, B1). The first dinner on the raw pack's last good day and the second the
  next night: the thaw starts at the first dinner, the very moment "use half, then freeze
  the second half" put it into the freezer, and by 7 pm the board called it overdue. (The
  first version of this ticket's demo walked into exactly that and called it the fix.)
  Now, whenever the thaw would start at or before the first dinner
  (`RawSplit::$frozenAtTheShop`: the nights at most `FROZEN_HALF_THAW_HOURS` worth of days
  apart, which on a dinner time shared by every night is the same thing), the half that
  will not keep is frozen on the shopping day: *"Ground beef: freeze half on the shopping
  day, Sun 11 Jan, for White Boy Tacos on Wed 14 Jan, and use the rest. Raw, it only keeps
  until Tue 13 Jan."*, the second night *"…half of the pack frozen on the shopping day, Sun
  11 Jan (the other half is for Beef Bulgogi on Tue 13 Jan). Thaw it the night before."*,
  the list *"White Boy Tacos Wed from frozen"*, and the thaw stays at Tuesday's dinner.
  With a night between them, nothing changes: freeze after the first dinner, thaw the
  evening before the second. `RawSplitPairingTest`, `SplitThawTest` (the note, the label
  and the task agree), `RawSplitTest` (the reviewer's soup/bulgogi/tacos week, on `/plan`,
  the list and the board).
- **What a split says never depends on the day it is read** (MM-27 re-review, B2). The
  first fix for B1 worded "freeze half today" from the date the note was read, so every
  split frozen at the shop said so on every day after the shop, beside the tablet's "take
  it out at 6:00 pm" — B1 again — and `milly:reminders` worded each future day's post
  against the real today. The note now always names the day: the shopping day, or the
  first dinner. `RawSplitTest` reads one plan on Mon 9:00 am, Tue 9:00 am and 7:00 pm and
  Wed, and gets the same notes each time.
- **Known limit, left as it is: a split formed after the day its half had to be frozen
  still says to freeze it then.** A late hand-pick, a re-roll, a lock, or a change to a
  neighbouring night that re-pairs the pack can make a split after the shopping day (for a
  half frozen at the shop) or after the first dinner. Its note still reads "freeze … on the
  shopping day" or "then freeze the second half", and the thaw still appears, for a half
  nobody froze. **The household should check the fridge** when they change a night after
  the shop. Detecting it needs a record of when a split formed; a per-night "dinner last
  written" stamp was tried in review (07d6e9a) and removed, because every path rewrites the
  dinner columns (a re-roll that keeps its meal, a re-pick after a retirement, a hand-pick
  of the same meal, a re-plan drawing the same recipe), so it flagged splits that had been
  frozen as told and took their thaw away, and a change to a third night re-paired a split
  without touching the stamp at all. Left for a follow-up ticket if the household hits it.
- **Halves in different units are two lines that name each other.** Units never convert
  (MM-7), so a pound and 500 g stay two lines; each now says whose the other half is:
  `Ground beef — 1 lb (Beef Bulgogi Mon, one pack with White Boy Tacos Tue)` and
  `Ground beef — 500 g (White Boy Tacos Tue, one pack with Beef Bulgogi Mon)`
  (`GroceryBasket::splitLabel()`). One unit, one line, nothing added.
- **What ships relabels some stored lists once, and that shows the after-the-shop warning
  once.** Two of the labels above are new: the ", one pack with …" on halves in different
  units, and " from frozen" on the *first* half when a pack is frozen on the shopping day.
  A stored list that already has either relabels on its next read, which stamps
  `grocery_list_changed_at`; on a window already shopped and not yet over, `/plan`, `--text`
  and the Slack post then say *"The plan changed after the shop. Anything unticked may still
  need buying."* once, for a list whose amounts did not move. Accepted, as MM-11 accepted
  its own relabel: it happens once per list, and a "the meals moved" change has always
  stamped. Ticks are kept, because no amount grew.
- **`/plan` reads the window once per click, for the list.** The sentences after an
  override, a return to the week and a re-roll only need the meal, the cook and the time,
  never the split note, so they use `MealPlanner::nightPick()` (no window read) instead of
  `pickFor()`. `PlanChangesTest` counts the pack reads of a click: the page's own drawing
  plus the list's rebuild, where it was three more.
- **The feature tests the review asked for:** a night off taking a split away (note and
  list label), a night locked past the fridge life unlocked and re-planned inside it, and
  one half retired — re-picked and the note gone, or kept by a lock and the note kept
  (`RawSplitTest`).
- **The preference is the household's: `raw_split_preference`, 10 to start, 1 to 50.**
  On `/settings` → "How dinners are picked", with the "Right now:" line and a hint, in
  MM-22's shape (one form, one transaction, `HouseholdSettings::defaults()` and so the
  seeder, `PlanningRules`).
  - **1 means "no preference", and there is nothing lower.** At 1 a dinner that shares a
    pack draws exactly like any other, seed for seed (`PairingPickerTest`). 0 is refused
    rather than read as "pairing off": the only thing below "no preference" is
    "avoid pairs", which nobody asked for, and "off" would suggest the fridge-life rule
    goes too. **It does not:** a second half past the fridge life is still left out while
    anything else fits, whatever the dial says, because that is about the beef keeping,
    and the fridge life is its own dial.
  - **50 is the ceiling:** past it a pair is all but certain whenever one fits (50/53
    against three dinners never cooked), so a bigger number changes nothing a person
    would notice.
  - Pinned with ratios: at 1 a quarter, at 4 about 57%, at 10 about 77%, at 20 about 87%
    (`PairingPickerTest`), and the planner reads it (`RawSplitTest`). Like the lookback, it
    changes the next draw, not a plan already out.
  - `PlanningRules::fromSettings()` now reads its four settings in one query
    (`readingOnce`), so adding the fourth did not add a query to the hand-pick list.

### The kitchen dashboard (from MM-14)

- **A stale board says so.** The board carries a hidden *"Last updated 9:38 am. The app
  could not be reached since, so this may be out of date."* bar. The kiosk script shows it
  once three polls in a row have failed, either way (an error answer or no answer), or when
  no poll has got through for that long (a hung connection); the next poll that gets
  through redraws it hidden. Three is the board's `data-stale-after-polls`, a screen
  behaviour like the 30-second poll, not a household value. Walked: database stopped, the
  bar was up within two minutes, and gone about a minute after it started again.
- **A reload during an outage recovers by itself.** `errors/500` and `errors/503` give
  `/dashboard` a kiosk page of their own (*"The kitchen board cannot reach the app just
  now."*) that asks for the board every 30 seconds and loads it when it answers; it reads
  nothing that could be down (no database, session or built assets). Every other page
  keeps Laravel's own error page. Only with `APP_DEBUG=false`, as at home (MM-10); a tablet
  that cannot reach the machine at all sees its browser's own page, which the app cannot
  change. Walked both: before, Laravel's "Server Error" stayed up; after, the kiosk page
  reloaded into the board once the database was back.
- **"Nine queries a refresh" was "at most nine".** Settings 1, the nights 1 and what hangs
  off them up to 3 (an eager load is skipped when no night needs it), the next shop's plan
  and nights 2, projects 1, stash 1; MM-11's "any pack?" 1 and four more with a pack
  dinner. On a real poll the database session adds its read and write, which
  `KitchenDashboardTest` cannot see (the tests' session is in memory). Corrected in place
  above and in `how-it-works.md`.
- **`KitchenBoard::hasAnyPlan()` is gone**: nothing called it.
- **A retired dinner on a locked night reads "Out of the vault"** under tonight and beside
  its row in the week, `NightCard::retiredLabel()`, the badge `/plan` shows. Not the
  plan's longer sentence about unlocking: the board has nothing to tap.
- **A start that has gone by is dimmed and says so** in the prep reminder's words: *"Overdue:
  it should have started by 4:00 pm"* (`DueAhead::isOverdueAt()` / `startLabelAt()`,
  which `ReminderMessage` now uses too, so the tablet and Slack share one rule: on the
  minute is on time).
- **A lead time over 168 hours is read as 168,** in `AheadTask`, so it shows a week ahead
  rather than falling outside what is read. The editors refuse more, so only SQL or an
  import (MM-5) can store it; read as the nearest end, like MM-25's fridge life.

### The Settings page (from MM-22)

- **"Check you have" is refused on the walk** — *"“Check you have” is always last on the
  list: it is what to look for at home, not an aisle."* — because the pantry basics are
  their own section after everything (MM-7), so naming it would change nothing
  (`StoreWalk::hasAFixedPlace()`).
- **"Other" is accepted, because it is not fixed.** It is where lines with no section go,
  and `GrocerySectionOrder` ranks the walk first, so a walk that names it moves those lines
  (`GrocerySectionOrderTest` already pinned it; `SettingsPageTest` now saves one). The
  review's premise was wrong for this one, and nothing changed.
- **The sections offered are the ones a list can show.** Kitchen projects' sections are
  offered (MM-12 put their ingredients on the list), and the page now says *"Your recipes
  and kitchen projects use these"*; a section only a retired recipe uses is not, since
  that recipe is never planned again — unless a night still to come holds it as its
  dinner (`selection` a recipe, as the list reads it) (a lock keeps
  a retired dinner, and its ingredients are on that list), in which case it is offered
  until that night has gone by (MM-27 review). They are distinct byte for byte
  (`collate utf8mb4_bin`), so "Épicerie" and "Epicerie", two headings to the list, are two
  buttons, and `GrocerySectionOrder::unnamed()` folds the rest the list's way.
- **`/recipes/bulk-ingredients` says what a save does:** *"Split notes and list labels on
  plans already out change straight away. Dinners already planned stay put until someone
  re-plans or re-rolls."* — true because MM-11 works both out on read (`BulkIngredientsPageTest`
  shortens a pack's fridge life over a planned window and sees the note turn to "freeze").
- **The dead `storeSectionOrder.*` `string` rule is gone,** with its message:
  `StoreWalk::rows()` makes every row a string on each update, so it could never fail
  (MM-22's shape tests still post a list and an object as a row).

### Out of scope

- A recipe with no ingredients (MM-25's open question) is still the household's.

## What MM-31 added (Slack on the Settings page)

The household can see from `/settings` whether Slack works, change the channel there,
and send a test post, instead of editing `.env` and waiting for 7:00 pm. Demo:
[`docs/demos/MM-31.md`](demos/MM-31.md).

- **The token stays in `.env`; the channel moves to Settings** (decided with the
  household). The bot token is a secret, and secrets live in `.env` (AGENTS.md), so the
  page says where it lives, which line to add and how to get one, and never shows,
  stores or edits it. The page's state never holds it either (`SlackSettingsTest`
  checks the rendered page and Livewire's snapshot). The channel is a household value,
  so it is a setting, `slack_channel`.
- **`.env`'s channel is the fallback, not the source.** `HouseholdSettings::slackChannel()`
  is the saved channel, or `SLACK_BOT_USER_DEFAULT_CHANNEL` while none is saved. The
  starting default is empty, so a household already posting keeps posting where it did
  with no migration. **An empty field stays empty** (*changed in the MM-31 review, B2*):
  the field shows only what is saved (`HouseholdSettings::savedSlackChannel()`), with the
  `.env` channel as its placeholder and in its hint ("Left empty, they go to
  SLACK_BOT_USER_DEFAULT_CHANNEL in .env, which is #meal-plan"), so saving any other
  setting never copies the `.env` channel in. The first version filled the field with the
  channel in use, so the first save, or the next save after clearing it, stored the `.env`
  channel in Settings and a later edit of `.env` silently did nothing. A channel typed and
  saved wins; emptied and saved, `.env` again. Every post reads the channel through
  `SlackBot::channel()`: the plan post, the reminders, the test post, and `milly:doctor`.
- **A channel is tidied, then checked by shape** (`App\Slack\SlackChannel`, unit-tested):
  "Meal-Plan", "meal-plan" and " #meal-plan " are all stored as `#meal-plan` (Slack's
  names are lowercase); a channel ID like `C024BE91L` is kept as typed, and `#C024BE91L`
  is read as that ID, not lowercased into a name. One word of
  letters, numbers, `-` and `_`, up to Slack's 80 characters; a space, a comma, an
  `@person` or a link is refused in words, and the whole save with it, as every other
  field. Whether the channel exists is Slack's to say, on the test post.
- **Checking the connection does not slow the page.** A token that cannot work (missing,
  the `.env.example` placeholder, not `xoxb-`) is said when the page is drawn, with no
  call. A token that might work is checked once the page has drawn (`wire:init`), and
  again from **Check connection**. **The whole check, every call in it, gets 8 seconds**
  (`SlackBot::CHECK_SECONDS`, *MM-31 review*): Livewire queues a Save behind the check,
  and the first version gave `auth.test` and each of five channel pages 10 seconds apiece,
  so a slow Slack could hold a Save for a minute. Each call gets what is left (5 s at most
  to connect), and no call starts with under a second left. The page
  says *"Connected as milly to the Krebs Kitchen workspace."*, or *"Token rejected: Slack
  did not accept the bot token in .env (invalid_auth)."* with how to get a new one, or
  *"Slack unreachable: this machine could not connect to slack.com."*, or that Slack had
  trouble (a 5xx, an answer that is not Slack's, or Slack's keys with the wrong shapes, such
  as an `error` that is a list: read as trouble, never cast to a string). The sentences are
  `App\Slack\SlackConnection`, built from plain values and unit-tested.
- **Whether the bot is in the channel, only if Slack says.** After a good `auth.test`, the
  check asks `users.conversations` for the bot's channels (up to 5 pages of 200) and says
  "The bot is in #meal-plan" or "Slack does not list #meal-plan among the bot's channels"
  with the `/invite @bot` line, **only when Slack has listed all of them**. That call needs
  `channels:read` (and `groups:read` for a private channel), which a bot that only posts
  does not have; then Slack answers `missing_scope` and the page names the scope Slack's
  own `needed` says is missing, and that the test post will tell. Anything else short of a
  full list is "Slack did not say" (null), never "not in the channel": a refusal such as
  `ratelimited` (HTTP 429), an answer that is not Slack's, more pages than the 5 read, or
  the 8 seconds running out.
  **The README's setup still asks for `chat:write` only**: adding a scope to read the
  channel list is the household's choice, and the test post answers the same question.
- **The test post goes through `SlackBot`, to the saved channel, and claims nothing.**
  `SlackBot::testPost()` refuses as the posts do when Slack is not set up, then calls
  `post()`, so it gets the same escaping, mention guard and failure sentences, with
  "Press Send a test post to try again" in place of "The next run tries again" (a new
  optional argument to `post()`). A channel typed but not saved is not tried on the
  side: the page says to save first, because the point is to test where the plan goes.
  It uses up no plan post and no reminder. Once a different channel is saved, the
  status's line about the bot and the channel is replaced with *"The channel is now
  #dinner-crew. Press Check connection to see whether the bot is in it."*, rather than
  calling Slack from Save, which has to work with Slack down. `slackStatus` and
  `slackTestPost` are `#[Locked]`, so a hand-built request cannot set them.
- *Changed by MM-39: on the home server, `docker compose up -d` after an edit, and the page
  now says so.* **No restart after editing `.env`.** Nothing passes the Slack values into the containers
  (compose sets only TZ, the backup paths and the port), the entrypoint clears the config
  cache, and the scheduler runs `schedule:run` afresh each minute, so the app reads `.env`
  on every page and every run. Walked: commenting the token out and reloading `/settings`
  changed the status with no restart. The page says so, rather than telling the household
  to restart.
- **Where the Slack times are.** Not duplicated: the section has one line read off the
  form, *"The plan at 7:00 pm the evening before each shop, what to start ahead at 8:00 am,
  tonight's dinner at 3:00 pm, and the shop and the prep block at their own times."*, and
  a link to "When things happen", where the inputs stay.
- **The suite cannot reach real Slack** (and nothing else outside). `phpunit.xml` forces
  both Slack values empty, so a machine's real token in `.env` is never read by a test,
  and `tests/TestCase.php` calls `Http::preventStrayRequests()`, so a request nobody faked
  fails the test instead of leaving the machine. Every `Http::swap()` in the suite now
  swaps in a factory that also prevents stray requests (*MM-31 review*: the shared Slack
  fakes in `tests/Pest.php` and the alert and backup tests had dropped the guard), and
  `NoStrayRequestsTest` checks it holds after the shared fakes.
- **`milly:doctor` keeps going when the database is down** (*MM-31 review, B1*). The
  channel is a setting now, so the doctor reads the database for it, and after a power cut
  or a password mismatch that read failed and stopped the doctor before the missed-post
  and backup sections. It now says *"Could not read the Slack channel from Settings, so
  this checked the one in .env, #meal-plan. (…)"*, checks that one, and goes on.
  `DoctorCommandTest` runs it against a database it cannot log in to.
- **Sentences that named `.env` for the channel now name the Settings page**:
  `SlackBot::problemWith()` (*"No Slack channel is set. Name the household channel on the
  Settings page, under Slack, like #meal-plan."*) and Slack's `channel_not_found`.
- **What is proved, and where.** `tests/Unit/Slack/SlackChannelTest.php` (tidying, IDs,
  refusals, finding the channel among the bot's) and `SlackConnectionTest.php` (each
  status sentence). `tests/Feature/SlackSettingsTest.php`, Slack faked: no token and the
  placeholder (no call), no call to draw the page, connected and in the channel, not in
  it, paged, `missing_scope`, token rejected and never shown, unreachable, the rest of
  Settings saving with no token or a bad one, the channel from `.env`, saved and tidied,
  cleared back to `.env`, refused, none anywhere, and the test post sent, refused
  (`not_in_channel`, `channel_not_found`), unreachable, without a token and with an
  unsaved channel. `PlanPostCommandTest` and `RemindCommandTest`: the saved channel is
  where `milly:post-plan` and `milly:remind` post, and no channel anywhere is refused.
- **Not walked:** a real token, a real channel and a real test post. That is the
  household's, and the demo note lists the steps.

## What MM-29 added (uploading a recipe file)

The household's own recipes come in as **recipe files**, one JSON file per recipe,
uploaded on `/recipes`. Their recipe agent in Claude writes the files (MM-32). The app
publishes the format and accepts files written to it, and never calls the agent. Demo:
[`docs/demos/MM-29.md`](demos/MM-29.md). Spec: [`docs/recipe-file-format.md`](recipe-file-format.md).

- **JSON, `"format": "milly-recipe/1"`, not YAML.** MM-2's derived default left "YAML or
  JSON" open. JSON wins for four reasons:
  - JSON Schema is native to it, so the format has one machine-checkable contract.
  - PHP reads it with no new dependency.
  - Claude writes it reliably.
  - It has none of YAML's surprises: `no` read as `false`, `1:30` read as a number,
    meaningful indentation.

  The `format` field is required, so a stray JSON file is refused as "not a format
  this app reads" instead of half-read.

- **One source of truth, generated, not copied.**
  - **The bounds** shared with the recipe editor live in `App\Vault\RecipeRules`. The
    editor's Laravel rules, `EditsIngredients`, the bulk-ingredients page and the file
    reader all read them, so a file can't store a recipe the editor would refuse to
    save. The constants are the name (120), kid off-ramp (1000), source (500), the 80
    ingredient rows and the amount ceiling (from `AmountLimits`), unit (40), store
    section (60), the 0.01 minimum and two decimals, 20 prep steps of 255 characters,
    the 168-hour lead (from `AheadOfDinner`), and a pack's name (120) and the 60 packs.
    The "same name and unit twice" key is `RecipeRules::ingredientKey()`, which the
    editor now calls too.
  - **The values** of the format (units, cooks, tiers, fields that can wait) live in
    `App\Vault\RecipeFile\RecipeFileFormat`.
  - **The schema.** `RecipeFileFormat::schema()` builds the JSON Schema from both, and
    `php artisan milly:recipe-schema` (`make recipe-schema`) writes it to
    `docs/recipe-file.schema.json`. `RecipeFileSchemaTest` fails when the committed
    file differs by a byte. It also fails when the spec's unit lists or its example
    drift from the code. And it checks, with `opis/json-schema` (a new dev
    dependency), that the schema and the reader refuse the same 48 broken files.
  - **The rule for later tickets.** A format change regenerates the schema, updates
    the spec, and updates the agent's copy (MM-32), all in the same commit.

- **The parser and validator is one plain class, `RecipeFileReader`.** It takes text
  in and returns a `RecipeDraft` or throws `RecipeFileRefused`, with no database and
  no framework, unit-tested in `tests/Unit/Vault/RecipeFileReaderTest.php`.
  `RecipeFileImport` is the only door from a draft to the database. Any later import
  (an artisan command, say) calls these two rather than writing them again.
  - **Every problem at once, named by its field** as the file spells it, counting from
    0, with the row's name: `ingredients[3].unit (Lime): "handful" is not a unit. Use
    one of: g, kg, …`.
  - **The headline names the recipe:** "Chicken Fajitas was not saved. The file has 2
    problems:". An empty ingredient list is refused in MM-5's words:
    `ingredients: the recipe has none. A recipe needs at least one: something already
    in the cupboard counts, with "pantry_basic": true.`

- **Three rules the file has and the editor doesn't**, because an agent guessing is
  not a person typing:
  - **Units come from a closed list:** `g kg oz lb ml l tsp tbsp cup count clove slice
    bunch head stalk can jar bottle tub packet bag box loaf`. The grocery list only
    adds up amounts whose units are spelled the same (MM-7), and an agent left alone
    writes "tbsp", "Tbsp" and "tablespoons". The list is part of the contract the
    agent carries a copy of, so it is a format constant and not a Setting. The editor's
    unit box stays free text.
  - **An amount and a unit come together, or not at all.** "lb" with no amount is
    nothing to buy, and "3" with no unit merges with nothing. `count` is the unit for
    things you count.
  - **Unknown fields are refused**, so `"ammount"` is reported rather than dropped.
    Every ingredient row has to carry all five keys, even when a value is null.

- **The household's calls (asked in MM-29):**
  - **A name already in the vault asks.** Names are compared as the column compares
    them (case and accents ignored), and retired recipes count. The page offers
    **Replace it with this file**, **Save as a different recipe** under a name typed
    there (refused if blank, too long or also taken), or **Cancel**. Nothing is written
    until they answer. Replacing keeps the row, so its history, the nights it is
    planned on, its name and its retired state stay. Fields, ingredients, prep steps
    and pack tags are rewritten, as an editor save rewrites them. Nothing is deleted
    (MM-5).
  - **Fields an agent can't know are saved and flagged, not refused.** A file lists
    them in `waiting_on_household` (`cookable_by`, `effort_tier`, `kid_off_ramp`), and
    may leave them null or give a suggestion. `"amount_guessed": true` marks a guessed
    amount. The recipe is saved with the editor's starting values (Both, 30-min) where
    none is given, and the household lands straight on its editor with each such field
    marked. The household asked for this so they fill those fields in as the recipe
    comes in. **Until they save it there, the picker skips it**: `MealPool::fromVault()`
    reads `Recipe::checked()`, so the picker never guesses who cooks a dinner. Saving in
    the editor counts as checking it. A hand-pick on `/plan` still offers it, because a
    hand-pick is the household's own choice (MM-19). When a file replaces a recipe, a
    field it leaves open keeps the household's existing answer and isn't asked again.

- **New columns** (`2026_12_08_000001_add_recipe_file_columns`):
  - **`recipes.source`** (500, nullable): where the recipe came from. The model had
    nowhere for it. It is now also a box in the editor.
  - **`recipes.to_check`** (JSON, nullable): what is left to check, as field names,
    plus `amounts`. Null means planned as usual.
  - **`ingredients.quantity_guessed`** (bool): the agent's guess, shown as "Amount
    guessed — check it." until the editor saves. Kitchen projects share the table and
    never set it.

- **Packs and store sections match what is already there.**
  - **A pack** is looked up by name through the column's collation, so "ground beef"
    is the "Ground beef" pack. A new one is created with no fridge life of its own (the
    Settings default applies). A new pack past the 60 the bulk page allows refuses the
    whole file.
  - **A store section** takes the spelling already in use, compared like
    `ListedOnce`. So "produce" lands under "Produce" rather than heading a second
    aisle.

- **MM-28 can add a per-row bulk mark without breaking a file.** *(Done in MM-28, as
  described here: see "What MM-28 added".)* Keep `bulk_packs` at
  recipe level. A later optional `"bulk_pack": true` on an ingredient row would mean
  "this row is a bulk pack named like the row", and the recipe's packs would be the
  union of the two lists.
  - **It is an addition, so the format stays `milly-recipe/1`** and every existing
    file still uploads. Only a change that makes an old file wrong moves it to `/2`,
    and the app should then go on reading `/1`.
  - **The agent block already asks for matching names** (a pack named exactly like its
    ingredient row), so files written today line up with that mark.

- **The format is readable in the app**, at `/recipes/file-format`. It is the spec
  rendered, with download buttons for the schema and both examples, taken from a fixed
  list. The household can copy the agent's instructions from a phone.

- **The button's method is `uploadRecipe()`, not `upload()`.** In the browser,
  `wire:submit="upload"` reaches Livewire's own `$wire.upload()` file helper, so the
  button only threw in the console. The Livewire tests call the method directly and
  passed. Walking it in Chrome is what found it.

- **Fixed in the MM-29 review:**
  - **A replace only keeps an answer the household gave.** A field still in the
    existing recipe's `to_check` holds a placeholder or a suggestion nobody has read,
    so it is asked again. Before this, uploading a video file, walking away, then
    replacing it with a revised file kept the placeholder "both" as "your answer".
    That cleared `to_check` and put the recipe in the picker unchecked. A file with
    no `source` keeps the recipe's.
  - **Two uploads of one new name at once** deadlocked on the gap locks of the
    missing row (or of a missing pack), and one phone saw a database error.
    `RecipeFileImport` now tries a save up to three times on a deadlock, a lock-wait
    timeout or a unique clash (`DatabaseErrors::isLockConflict()`). A retry reads
    what the other save committed, so it asks about the duplicate or reuses the
    pack. When it still doesn't clear, the household is told to upload again, and
    nothing is written. The 60-pack cap is counted under a lock on every pack row,
    so two uploads can't both take the 60th.
  - **The duplicate question can't be tampered with.** `RecipeUpload::$pending`,
    `$duplicateId` and `$duplicateName` are `#[Locked]`. The replace also refuses
    inside its transaction when the recipe's name no longer matches the file's
    (compared as the column compares), because a rename in the editor between
    question and answer means the yes was about another recipe.
  - **The schema and the reader agree both ways.** A test now checks the accept
    direction too, over 16 edge cases: what the schema accepts, the reader accepts,
    which MM-32's contract tests rely on. It also checks 48 refusals. The
    differences found were settled toward the schema:
    - `null` for a list is refused (use `[]`);
    - text length counts as written, end spaces included;
    - names must have a visible character and no control characters. This is
      `RecipeRules::tidyText()` and `hasControlCharacter()` in PHP, and the
      `NAME_PATTERN` in the schema. The pattern is written with the characters
      themselves (JSON-escaped), not regex `\u` escapes, which PCRE refuses. It
      reads the same in PCRE, ECMAScript and Python, all checked.

    The editor now trims invisible space the same way, so a name of one no-break
    space is refused there too.
  - **Versioning with closed objects:** the app moves first, and the agent's copy
    follows in the same commit. `milly-recipe/1` names a family of schemas that only
    grow. See the spec's "Changing the format".
  - **Smaller ones:**
    - The upload's `max:200` and the reader's limit are both 200 × 1024 bytes.
    - The temporary upload is deleted once read.
    - Nothing to check is always `null`, stored and read, and `checked()` also takes
      a stray `[]`.
    - `/recipes` counts only the recipes the picker can choose, and says how many
      wait for a check.
    - `/plan`'s hand-pick list marks such a recipe "(still to check: …)" and still
      offers it.
    - `ingredientKey()` collapses inner spaces as the grocery list does.
    - `hours_ahead: 1e30` says "more than a week".
    - The Replace panel says a planned night's list follows the new ingredients.
    - Factory states: `Recipe::factory()->toCheck()`, `->fromSource()`,
      `Ingredient::factory()->guessed()`.

- **Known and accepted:**
  - One file per upload.
  - No cooking method is stored: the vault never had one, and `source` points at it.
    *(Changed in MM-50: `cook_steps` stores it.)*
  - Names in a file are whatever the agent writes, so "Diced tomatoes" in one recipe
    and "Chopped tomatoes" in another are two grocery lines. The agent block asks for
    plain North American names, and MM-32 can pin a vocabulary if this bites.
  - Amounts never convert, so a file's `500 g` of ground beef and a typed `1 lb` are
    two lines (MM-7).

## Decided after MM-10: the app is reached over Tailscale, with no login

The household runs the app on its home server, published on that server's **Tailscale
address** (`100.70.28.100`, port 8011), and decided it needs **no login**. This answers
the open question "Reaching the app away from home" and changes what MM-1 row 6 rested
on ("only works because the app stays on the private home network"): the boundary is now
the household's tailnet rather than the home wifi.

- **Why no login still holds:** only the household's own devices are on the tailnet, so
  "nobody outside the household can reach it" stays true. It stops being true the moment
  anyone else can reach that port, so the conditions are part of the decision: no port
  forward, no public hostname, **Tailscale Funnel off for this port**, the machine not
  shared into another tailnet, and an ACL limiting the port to the household's devices if
  the tailnet ever holds anything else. A login is needed before any of those change.
- **What follows:** every device that opens the app needs Tailscale on, the kitchen
  tablet included. The Slack post's link works on mobile data, and says it opens with
  Tailscale switched on (`PlanPostMessage::whereItOpens()`, from whether `APP_URL` is a
  `100.64.0.0/10` address or a `*.ts.net` name). `compose.home.yaml` still publishes on one
  address only, so the app is on the tailnet and not also on the LAN or anything else.
- **`milly:doctor` accepts a Tailscale bind address** (`GoLiveChecks::isTailnetAddress()`)
  and says where the app is reachable from, with the Funnel and ACL reminder. Anything
  that is neither a home-network nor a Tailscale address is still flagged.
- **Boot order:** a Tailscale address comes up only once `tailscaled` has connected, which
  can be after Docker starts. `net.ipv4.ip_nonlocal_bind=1` (README, "Deploying") covers it
  on Linux, as for a late LAN address; reboot once and check.

## What MM-30 decided (how the app looks)

The household chose a visual direction before anyone restyles a page. The whole of
it (tokens, type, icons, components, the dashboard's priorities, the phone pages) is
[`docs/design.md`](design.md); the pictures and mockups are in
[`docs/design/`](design/), and the demo note is [`docs/demos/MM-30.md`](demos/MM-30.md).
**No production page changed in MM-30.** In short:

- **"Smart home tiles"**, after Home Assistant's dashboards, which the household pointed
  at: a neutral page, white tiles with a tinted icon circle, a badge row, section
  headings with an icon, rounded type. Chosen over "Farmhouse kitchen" (warm, serif)
  and "Market day" (bold outlines, a loud colour per cook).
- **Colour means something, or it isn't there.** Brand is **basil** (`#2f855a`); each
  kind of thing has one colour everywhere: dinner, shop, prep, thaw, kids, done, warn,
  and one per cook role. Tailwind v4 `@theme` tokens, listed in `design.md`.
- **Figtree** and **Material Design Icons**, both **self-hosted from npm** and bundled by
  Vite, so the tablet never fetches from the internet. "Instrument Sans", which
  `app.css` named but nothing loaded, goes.
- **Day and evening follow the device's own dark mode** (`prefers-color-scheme`). There is
  no toggle and **no setting**: the household chose the device's switch, so the value
  lives on the device, not in Settings. **This changes MM-14's dark-only kiosk**: the
  dashboard is light by day. The tablet's dark-mode schedule is for a person to set.
- **Food photos, one per recipe**, uploaded from a phone or pasted as a link that is
  downloaded once on save; stored at home and **added to the backup** (MM-10's is the
  database alone). No mascot.
- **The dashboard puts today first**: tonight's photo card and one tile per job due
  today, equally big, then tomorrow, with the week as a photo strip. It is read across
  the room and up close; the kids don't use it. MM-14's rules hold: the same words as
  `/plan` and Slack, nothing to tap, one screen.
- **Phone pages get a bottom tab bar** instead of the navigation that wraps onto two
  lines; the Dashboard link leaves the phone tab bar. "Remove" moves off the list rows
  into each editor. `/recipes` gains search and filter chips.
- **The follow-up tickets, in order:** MM-34 the theme (tokens, font, icons, day/evening,
  shared components, the phone shell), MM-35 recipe photos (can run beside MM-34),
  MM-36 the dashboard, MM-37 `/plan` and the list, MM-38 the other phone pages and the
  editors.
- **The mockups are throwaways**, static HTML under `docs/design/mockups/` with made-up
  data and photos hot-linked from Wikimedia Commons. No route serves them and nothing
  in the app reads them.

## What MM-34 added (the theme, and the parts every page is built from)

The foundation for MM-30's "Smart home tiles": the tokens, the font, the icons, day and
evening, and the shared Blade components. **No page was rearranged**; every page picked
up the look through the shared parts and a swap of its colour classes to the token
names. The component names are recorded in [`docs/design.md`](design.md) ("Components:
what MM-34 built"), and the demo note is [`docs/demos/MM-34.md`](demos/MM-34.md).

- **The `@theme` tokens from `design.md` are in `resources/css/app.css`**, word for word,
  plus one of MM-34's own: `--spacing-tab-bar` (the phone tab bar's height and the
  home-indicator strip), so sticky bars sit on it with `bottom-tab-bar` and the page leaves
  room with `pb-tab-bar`. Views use the names, never a hex value. The one exception is
  `errors/kiosk-outage.blade.php`, which must not load the built CSS (it is what shows
  while the app is down), so it writes the page/ink values inline.
- **Day and evening follow the device's dark mode**, through Tailwind's default `dark:`
  variant (`prefers-color-scheme`). No toggle and no setting, as MM-30 decided. Both
  layouts carry the `dark:` surfaces and a `theme-color` per scheme.
  **This changes MM-14's kiosk, which was dark at all hours: the dashboard is light by
  day now.** MM-14's reason for dark (no glare in the evening) is kept by the tablet's own
  switch; scheduling it (at sunset, or at a time) is for a person to set on the tablet.
- **Figtree and Material Design Icons are npm packages** (`@fontsource-variable/figtree`,
  `@mdi/font`) imported by `app.css` and bundled by Vite into `public/build`. The
  `bunny()` font entry in `vite.config.js` is gone: it would have fetched Instrument Sans
  from bunny.net at build time, and no page ever loaded it. The icon font is the one big
  file (about 400 kB as woff2, loaded once and cached), and the CSS grows to about
  370 kB (63 kB gzipped) because it carries a class per icon; on the home network that
  costs nothing worth trimming yet.
- **What a colour means lives in one place: `App\View\Meaning`**, an enum with the
  icon and the full class names (text, 15% tint, fill, border, words on the tint) for
  dinner, shop, prep, thaw, kids, done, warn, me, partner, together, plus `primary` and
  `plain`. Components take `tone="prep"`, never a colour; `Meaning::forCook()` maps a
  `CookAssignment` to its role colour. It lives in `app/View`, not `app/Enums`, because
  nothing stores it. Pinned by `tests/Unit/View/MeaningTest.php`.
- **Meaning colours are not used for words** (corrected in the MM-34 review). As text
  most of them fail WCAG AA's 4.5:1, not only orange, cyan and yellow: warn is 4.2 on
  white, done 3.3, shop 3.7. So words on a tint (chips, notices) are always ink, and only
  three meanings are written in colour, through word tokens added for it:
  `primary-deep` / `night-primary` for links and the current tab, `warn-deep` /
  `night-warn` for an error or a remove, `done-deep` / `night-done` for "done", each at
  least 4.5:1 by day and evening (`Meaning::words()`; the measured ratios are in
  `design.md`, "Words in colour"). Tonight's card on the dashboard is all in full ink,
  since the soft ink is 4.38 on the dinner tint. "Low" is a prep chip, not red; red
  (`warn`) is the error under a field, "Nothing was saved", a failed upload and the
  remove panel.
- **The phone shell:** a slim sticky app bar (the basil logo tile, the page's title, room
  for one primary action in an `app-bar-action` section), and the **main navigation as
  a bottom tab bar** below `sm`: Plan, Recipes, Kitchen, Kid foods, Settings, each with
  its icon, the current one in a basil pill. It is still one `<nav aria-label="Main">`:
  from `sm` it sits in the app bar as a row (icons only from `sm` to `md`, where six
  names do not fit, then icon and name), and the **Dashboard link is in that row only**,
  never a phone tab. `wire:navigate` and MM-14's full page load for the Dashboard hold.
- **The app bar says the page heading's own title.** `x-page-heading` hands it over in
  the `app-bar-title` section, so an editor says "Edit Chili", not "Recipe"; on a phone
  the heading's `<h1>` is kept for screen readers only, since the bar already shows it.
  Both app-bar sections (`app-bar-title`, `app-bar-action`) are rendered once, outside
  the Livewire component: the action must be a link (`as="a" href wire:navigate`), and
  the title is the one the page opened with. A successful save in either editor goes
  back to its list, so only an unsaved or failed rename leaves the bar behind the
  heading.
- **x-button has four tones:** `primary` (basil, round, one per screen at most),
  `secondary` (a card-coloured pill with a line border: today's stacked button rows),
  `plain` (the design's "secondary": soft words and an icon, no border, for a card's
  own button row in MM-37) and `danger`. All round, all at least 44 px, as before.
- **The save bar and the plan's list bar are one component, `x-action-bar`**: the dark
  ink bar (light in the evening), sticky just above the tab bar on a phone and at the
  bottom of the window from `sm`. `PhoneLayoutTest` now looks for `sticky bottom-tab-bar`
  instead of `sticky bottom-0`.
- **Deliberately not here:** rearranging any page (MM-36 the dashboard, MM-37 `/plan`,
  MM-38 the other pages and the editors), photos (MM-35), search on `/recipes` (MM-38).
  The dashboard kept its MM-14 layout; only its colours moved to the tokens.

## What MM-35 added (recipe photos)

Every recipe can have a photo of the dish, uploaded from a phone or downloaded once from
a link, kept on the machine at home and in the nightly backup. Only the recipe editor
shows it so far; the dashboard (MM-36) and the phone pages (MM-37, MM-38) put it where
`design.md` says. Demo: [`docs/demos/MM-35.md`](demos/MM-35.md).

- **Files on the machine, a key in the database.** `recipes.photo` is a ULID; the
  files are `<key>-large.jpg` and `<key>-small.jpg` on a `photos` disk,
  `storage/app/photos`, served by the app's own `GET /photos/{file}` (only names shaped
  like a photo file, so no path from the request reaches the disk; no session, so a
  picture writes no session row). `recipes.photo_link` keeps what was pasted, as a note
  only. Chosen over storing the pictures in MySQL, which would have put them in the dump
  for free, because the ticket and MM-30 asked for files in the backup, and a dump that
  grew by every picture every night would make the database's own backup and restore
  slow for the sake of files that never change; the cost was the photo half of the
  backup, below. (Laravel streams the file, not Apache; with a year's immutable cache
  each picture is fetched once per device.)
- **A photo file is never rewritten.** A new photo gets a new key; the old key's files are
  deleted after the save commits (the key the *database* held, in case another phone
  changed it meanwhile), and a failed save deletes the new ones. So a key in any backup
  means exactly one picture, and the browser may cache `/photos/…` for a year. The row is
  locked for the save, so two phones saving at once can't both read the same old key.
  Deleting a recipe for good (MM-15) deletes its photo after the commit.
- **Two sizes, both JPEG:** large fits 1600 px (tonight's card is about 720 css px on the
  1280×800 tablet), small is the middle square at 320 px (48 px circles at up to three
  device pixels a pixel). Never enlarged. GD, with EXIF read so a phone photo held
  sideways comes out upright, and everything else in the file (the location included)
  dropped by re-encoding. The Dockerfile gains `gd` (JPEG, WebP) and `exif`.
- **Limits, refused in a sentence** (`App\Photos\PhotoRules`, not Settings: what this
  machine can resize, like `AmountLimits`): JPEG, PNG, WebP or GIF; up to 20 MB
  (php.ini allows 24M and Livewire's temporary upload 20480 KB, so the refusal is ours, not
  PHP's); up to 50 megapixels (GD holds about four bytes a pixel against the 512M
  memory limit); at least 200 px a side, which also turns away a site's logo. HEIC, AVIF,
  SVG, PDF and web pages are named in the refusal. iPhones convert HEIC to JPEG when a web
  page asks for a photo, so HEIC should only arrive as a file picked from Files.
- **Nothing changes until Save**, like every other field. A picked photo is checked at
  once (a refusal shows in the photo section, not as "Nothing was saved", because nothing
  was) and previewed from Livewire's temporary upload; a link is fetched only once the rest
  of the form is valid, so a typo never costs a download. A photo that cannot be used
  refuses the whole save. Save waits while a photo is still uploading, rather than saving
  the recipe without it, and **Cancel the upload** lets go of one that never finishes (a
  phone that left the wifi). The last choice wins between a picked photo, a link and Remove.
- **A link is the picture, or a page that names one.** A web page is read for
  `og:image` (then `og:image:secure_url`, Twitter's card, `image_src`), because recipe
  sites set it for link previews and nobody should have to find a picture's address on a
  phone. One hop only; only http(s), redirects followed (5 at most), 20 s, stopped as
  soon as the size passes 20 MB. Nothing of a page is kept or shown. Walked against a real
  Wikimedia Commons file page and a BBC Good Food recipe. **Some big recipe sites
  (Allrecipes, Serious Eats) turn away anything that is not a person's browser** (402 to
  any user agent): the refusal says to copy the image's own address or upload it. Not
  worked around: pretending harder to be a browser is a fight with their bot protection.
  No private-address filtering: the app is home-network only with no login (MM-1), and a
  response that is not a picture is never shown, so a link can't read anything back.
- **The backup: a tar of the photos beside each dump.** `milly-2026-01-11-033000.photos.tar`
  goes with `milly-2026-01-11-033000.sql.gz`. The dump is still *the* backup: the
  retention, copy and check-in rules (`BackupRules`) count dumps only, unchanged, and
  `BackupFolder` copies the photos *before* their dump and deletes them *with* it, so a
  dump that exists anywhere has its photos beside it. The photos are archived first and
  removed again if the dump then fails. **Photos never cost the database its backup**
  (from the review): if they cannot be archived (a full disk, an unreadable folder) the
  dump is still made, the run then fails saying both, nothing is copied or checked in,
  and the next run archives today's photos beside today's dump and carries on. A photo
  removed while tar runs is skipped (`--ignore-failed-read`), and the read-back compares
  with what is still there. Plain tar (JPEGs don't compress), written under a
  temporary name, listed back and compared, fsynced, renamed, like the dump. No photos, no
  file, so a household without photos has the same backups as before. Each backup holds
  every photo (about 180 KB per recipe), rather than an incremental mirror: simpler to
  reason about and restore, at roughly 150 MB per folder for seven backups of 100 photos.
  The race: a photo replaced in the seconds between the tar and the dump would be named
  by the dump and missing from the tar. At 3:30 am that is accepted; `make restore-check`
  would catch it. The catch-up has the opposite edge: a photo added later in the day can
  land in that day's tar if the dump's photos had failed or there were none then; the
  restore only adds files, so an extra one is harmless.
- **Restore only ever adds photo files.** `milly:restore-photos` (run by `make restore`
  before the database swap, and as `make restore-photos` on its own) unpacks beside the
  photo folder (as the restoring user, with ordinary permissions, handed to the owner of
  `storage/app` so the web server can keep adding photos on a Linux host) and moves in the
  files that are missing, and only plain files that start like a JPEG: a link or folder
  named like a photo in a tampered archive is ignored, and `/photos` serves no links. It
  never deletes or overwrites one,
  because a file never changes under its name. So it is safe before, after or without the
  database restore, and twice. The cost: photos the restored database no longer names stay
  on disk as unused files. Nothing tidies them yet; it is a few hundred KB each.
- **`make restore-check` proves the photos come back:** it unpacks the tar into a scratch
  folder in the `db` container and checks that every recipe the restored database says has
  a photo finds both files there, each starting like a JPEG; a missing one fails the
  check. A backup with photo keys and no tar fails too, and so does a restored database
  whose photo keys cannot be read (only a backup from before the photo column counts as
  having none). Walked: a tar with one file
  removed failed, naming it.
- **A recipe whose files are missing shows the placeholder**, not a broken picture
  (`Recipe::hasPhoto()` checks the large file), so a restore without its photos degrades
  to icons.
- **One component for a dish's photo, `x-recipe-photo`**, built from MM-34's parts and
  listed in `design.md`'s components table, so MM-36 to MM-38 put photos in with one tag:
  a circle (`size` 36–56, the small file) or `size="card"` (the large file). No photo is
  the dinner meaning: an `x-icon-dot` with `silverware-fork-knife` for a circle, a
  dinner-tinted 4:3 tile for the card. The editor's Photo card uses `x-settings-section`
  (camera icon, dinner tone), `x-card`, `x-button` and `x-notice`, and the word tokens for
  the refusal (`warn-deep` / `night-warn`). The upload button opens a hidden file input,
  since `x-button` is a button or a link, not a label.
- **The recipe file (`milly-recipe/1`) does not gain a photo link here.** MM-32's agent
  keeps a byte-for-byte copy of the schema under MM-29's contract-test rule, and MM-32 is
  not merged, so changing the schema now would mean editing its unmerged files. **Follow-up,
  once MM-32 is on `main`:** an optional `photo_url`, downloaded on upload exactly like a
  pasted link (a failed download should save the recipe without a photo and say so, not
  refuse the file), with the agent's schema copy and contract test changed in the same
  commit.
- **What is proved, and where.** Unit: `tests/Unit/Photos/PhotoImageTest.php` (the two
  sizes, every EXIF orientation, PNG/WebP/GIF in and JPEG out, no enlarging, EXIF gone,
  each refusal), `PhotoGeometryTest`, `PageImageTest` (finding and resolving the page's
  picture), and the photos' name in `BackupRulesTest`. Feature, with the photo disk faked
  and every link faked: `tests/Feature/RecipePhotoTest.php` (upload, link, a recipe page,
  the source going away, replace, remove, keep, last choice wins, each refusal, nothing
  downloaded while the form is wrong, the route), and in `BackupCommandTest` the photos
  in the backup, the copy and the pruning, a failed dump, and `milly:restore-photos`. All
  pictures are drawn in the tests; none is committed.

## What MM-37 added (`/plan` and the grocery list in the new look)

`/plan` rearranged into MM-30's "Smart home tiles" on a phone, built from MM-34's parts
and MM-35's photos. Every behaviour of MM-8, MM-19, MM-20, MM-23 and MM-24 is unchanged:
the same methods, the same sentences, the same refusals. The demo note with the
pictures, day and evening, is [`docs/demos/MM-37.md`](demos/MM-37.md); the new parts are
in [`docs/design.md`](design.md), "Components: what MM-37 added".

- **The two shops are a segmented control** (`x-segmented`, a shared component MM-38
  may reuse), still a `<nav aria-label="Shopping window">` with the shown one
  `aria-current`. Each option is the name over the nights ("Next shop" / "Mon 14 Dec
  to Wed 16 Dec"), read as "Next shop: Mon 14 Dec to Wed 16 Dec", the words it had.
- **A badge row** above the nights: "Shop Sun 13 Dec, 10:00 am", "16 to buy" and "2
  projects". **"To buy" is the store sections' lines not yet crossed off**
  (`GroceryList::toBuyCount()`), so it counts down as the list is ticked; the pantry
  basics are "look, don't buy" and never count. So it differs from the bar's "0 of 29
  crossed off", which counts every line. The projects badge shows only when the window
  has a prep block ("No projects" when it is empty).
- **One card per night**, with the dish's photo (`x-recipe-photo`, 56 px; a freezer
  meal, a night off and "Nothing fits" keep a tinted icon), the day, the dish, and the
  cook and the time as **two chips** in place of MM-8's "Together · 30-min workhorse"
  line: the cook in their role's colour, the time grey (dinner orange for a project, a
  lightning bolt for 15-minute chaos), with the same words, the capped time included.
  "Cooked", "Locked", "Just this date" and "Out of the vault" are chips too
  (`NightCard::chips()`, the same words as `badges()`).
- **Two things are new on the card, both asked for by the ticket:**
  - **What to start ahead.** A recipe's prep step with a lead time is a tinted line with
    its day: "Marinate the beef — Start by 4:00 pm on Mon 14 Dec", "Overdue: it should
    have started by …" once that has gone by. It is AheadOfDinner's rule, the one the
    dashboard and the Slack prep reminder use, so the three agree: the tasks are
    `PrepReminders::tasksFrom()`'s, and **`App\Reminders\PrepLines`** (a plain class,
    unit-tested in `tests/Unit/Reminders/PrepLinesTest.php`) keeps the recipe steps with
    a lead time and words them with `DueAhead::datedStartLabelAt()`. A night that has
    gone by shows none. **A freezer
    meal's thaw is not on the card** (only the prep steps were asked for); it stays on
    the dashboard and in the prep reminder. One more query per poll (the recipes' steps),
    still inside `PlanPageProjectsTest`'s 20.
  - **The raw split on its own line.** The split note used to be inside the planner's
    words. `NightCard` now carries it apart (`splitNote`) and the rest of those words
    without it (`plannerNote`, from `Pick::explain($label, withSplit: false)`), so the
    page prints it once, on a tinted line with the split icon. `explanation` is unchanged,
    so the Slack post, the reminders, the dashboard and `milly:plan` read as before.
- **Lock · Change · Re-roll are one row of three labelled 48 px buttons**
  (`x-button tone="plain" shape="cell"`), replacing MM-8's stacked buttons with Re-roll
  16 px below. The household chose this row in MM-30's mockup. Re-roll is still last, at
  the far end of the row from Lock; on a locked night it is **shown greyed out
  (`disabled`, no `wire:click`)** instead of left out, so the row keeps its shape and the
  "Locked" chip beside it says why. A screen reader hears "Re-roll Mon 14 Dec: unlock
  it first". "Change this night" is **"Change"** on screen (the mockup's word) and
  still "Change this night: Mon 14 Dec" to a screen reader; "Done" closes the panel as
  before. The change panel, its fields and its words are as they were, now inside the
  card under the row.
- **The grocery list:** one card per store section (and the "check you have" section),
  each row the whole tap target at **56 px with a 28 px box**, up from 44 and 24. A
  crossed-off row is tinted done green with its words struck through in soft ink and a
  green check. The keys, the two actions (tick / untick) and the sticky "0 of 28 crossed
  off · Go to the list" bar are MM-8's.
- **The prep block and the freezer stash** follow the same parts (section titles with
  icons, project cards with a prep icon circle, the stash as one card of rows); their
  words and the "Done" confirm are unchanged.
- **Tests:** `PhoneLayoutTest` now asks for a 44 or 48 px target on every plan button,
  a 56 px row around every checkbox, the row of three with Re-roll last, and the greyed
  Re-roll on a locked night. `PlanPageTest` reads the cook and the time as two chips and
  the aisles by `data-grocery-section`, and pins the badges, the prep line, the split
  line and the photo (decorative, `alt=""`: the dish's name is printed beside it).
  Unit tests pin the card's colours (`NightCardTest`), "to buy" (`GroceryMergeTest`),
  the dated start (`AheadOfDinnerTest`), the card's prep lines (`PrepLinesTest`) and the
  split left out (`PickTest`). `ThemeTest` pins `x-segmented`'s `aria-current` (as a
  nav) and `aria-pressed` (as a group), and `x-button`'s `words` and `shape="cell"`.

## What MM-36 added (the kitchen dashboard in the new look)

`/dashboard` laid out as `design.md` ("The kitchen dashboard") draws it: the badges on
top, tonight's photo card on the left, Today then Tomorrow as tiles on the right, This
week along the bottom. MM-14's rules hold: every word is `KitchenBoard`'s or the night's
`NightCard`'s, nothing to tap, one screen, the 30-second keep-alive poll, the kiosk
recovery, and the same fixed number of queries per redraw (`KitchenDashboardTest`, no
more than before). Demo: [`docs/demos/MM-36.md`](demos/MM-36.md).

- **A day's jobs are `App\Dashboard\Job`s, in time order.** `KitchenBoard` builds
  `todayJobs` and `tomorrowJobs`: the shop on that day, each prep step or thaw due
  (`AheadOfDinner`, unchanged), and the prep block if it falls that day, sorted by the
  moment each is due (a stable sort, so the block's projects stay under it). The words
  are the ones the board already had ("Start by 6:00 pm · for Chili tomorrow", "Overdue:
  it should have started by 4:00 pm", "No plan yet for Thu 15 Jan to Sun 18 Jan").
  Unit-tested in `tests/Unit/Dashboard/JobTest.php`.
- **Today's shop is the strong tile until its minute has gone by**, counting down ("in
  19 min", "in 2 h 5 min", "now"; whole minutes, as `NextBlocks` counts a shop for its
  whole minute). After that it stays in Today as a plain tile, "Gone by · for Thu 15 Jan
  to Sun 18 Jan", so the column still reads in time order; the badge moves to the next
  shop. Tomorrow's shop is plain, with no countdown. "Gone by" is `NextBlocks`' answer (a
  shop before `nextShop()` has gone by), handed to `Job::shop()`, so there is one rule
  for it, not two.
- **Projects follow their prep block.** Under tonight's block, a tile each with the plan
  page's status ("Never done before", "Done Mon 12 Jan" in done's words with the tick);
  under tomorrow's, their names on the block's tile. A block further off shows only as
  its badge. "Nothing due on the prep block. Next: Hummus, due Sun 18 Jan." and "On the
  list once the Sun 11 Jan shop is planned." stay, on the block's tile, tomorrow's too:
  "Big batch minestrone · Fresh hummus. On the list once the Sun 11 Jan shop is
  planned." (every Sunday morning before the shop is planned).
- **The freezer stash is a badge, not a list**: "Freezer 5 · 1 low" (portions in the
  stash, meals running low by the Settings warning), "Freezer empty". The names are on
  `/kitchen`. This is the design's badge; the board's own list of the stash is gone.
- **The week strip marks only the next shop**, before the first night it buys for, as the
  design has it; MM-14 marked every window change. "Tonight is the last night of this
  shop." is gone: the strip then opens with the shop tile.
- **Badges and the strip say things short:** "Shop tomorrow 8 am", "Prep block Mon 8 pm",
  "Prep block now, until 9 pm" (`KitchenBoard::shortDay()`, `shortTime()`), and "Tue" for
  a night in the strip. A badge a week away is dated, "Prep block Mon 19 Jan 8 pm":
  after Monday's block has ended, "Mon" on a Monday evening would read as tonight. The tiles keep the full times. The top bar is one row; a long
  date beside long badges ("Wednesday 30 September", "Prep block now, until 10:30 pm")
  ends the shop and prep badges in "…" rather than push the clock off.
- **One screen, by limits rather than luck.** Four of today's jobs, then two of
  tomorrow's (one when today is full), each column ending "and N more".
- **Today first, when a column is full (MM-36 review, the board's call).** What is behind
  us gives up its place first: a shop gone by and a project done, earliest first, only
  as many as needed (`Job::fitting()`, `spent`). Then the latest are left for "and N
  more", and what is shown keeps its time order. A step that is overdue but not done
  still counts as still to do. So the morning's shop cannot push tonight's 8:00 pm block
  off the screen. Unit-tested in `JobTest`.
- **A quiet column** is one calm tile: "Nothing due today" / "Nothing due tomorrow",
  "Nothing to prep or thaw today, and no shop." (`KitchenBoard::quietDay()`). The board's
  few fixed labels ("Cooking", "Time to cook", the strip's "Shop") are its constants, so
  no word is made up in the view. A tile's title
  and state are one line each (cut with "…"), two each while the column holds no more
  than two jobs. Tonight's photo gives up height first; the dish is one line at 48 px.
  Checked at 1280×800 in every walked case, both themes, with nothing scrolled or cut.
- **Tonight's card is a white card** with the photo inside it, no longer the dinner tint,
  so the soft ink is allowed on it again. The raw split and the kids' line are rows of
  their own; "Nothing fits" says why and what to do on a warn-tinted row, in ink. The
  household's free text (the split, the kids' line, a night off's reason) is held to two
  lines, the planner's note to two and "Nothing fits" to three, each ending in "…", so a
  long one never pushes the card's last line off.
- **A night looks as it does on `/plan`**: the colours and icons are its `NightCard`'s
  (MM-37: `dishTone()` / `dishIcon()` in the photo's place, `cookTone()`, `timeTone()`),
  and the raw split and the planner's other words are its `splitNote` and `plannerNote`,
  so the board has no rules of its own about how a night looks. A date with no row at
  all is a grey blank calendar.
- **Photos**: the recipe's `photoUrl('large')` on tonight's card and `photoUrl()` in the
  strip, read off the `recipe` the board already loads, through `x-recipe-photo`, and
  decorative (`alt=""`) as on `/plan`, since the dish's name is printed beside them.
  Checking that a photo's files exist is a file check, not a query.
- **Shared components grew, additively** (`design.md`, "Components"): `x-tile` `scale`
  (`md` / `lg` / `xl` for the dashboard's sizes) and `title` / `state` slots; `x-badge`
  `size="lg"` and `shrink`; `x-section-title` `tone` and `size="lg"`; `x-icon-dot`
  `solid`. Their defaults draw exactly what they did.

## What MM-38 added (the rest of the phone pages in the new look)

`/recipes`, the recipe editor, `/kitchen` and the project editor, `/kid-foods`, the bulk
ingredients page and `/settings` in MM-30's look, built from MM-34's parts and three new
ones (`x-list-row`, `x-row-group`, `x-settings-row`; [`design.md`](design.md),
"Components: what MM-38 built"). Every rule and message of MM-4, MM-15, MM-22, MM-25,
MM-29 and MM-31 is unchanged; what changed is the look, the search and chips on
`/recipes`, and where Remove sits. Demo: [`docs/demos/MM-38.md`](demos/MM-38.md).

- **Remove moved from the list rows into the editors**, behind the same confirm panel
  with the same warnings and sentences. A recipe's removal (`retire`, `deleteForGood`)
  is `RecipeEditor`'s now, a project's (`remove`, its warnings) `ProjectEditor`'s; the
  vault and the kitchen no longer have those actions. A removal that works goes back to
  the list and says there what it did (the same sentence, as the flash the list already
  showed after a save); one that is refused (a stale "delete for good", two phones
  colliding) stays in the editor and says why beside the Remove button. The question
  names the recipe or project as it is saved, not what is typed in the name field.
- **The short lists edited in place stay one form with one save** (the freezer stash,
  kid foods, bulk ingredients: MM-15's "bump three counts, press save once"). Their
  "editor" is the row itself: a list row that opens to its fields, with Remove as the
  last thing in it. This was the reading of "Remove moves into each editor" for items
  that have no page of their own; giving each its own page would have broken the one
  save. Bulk ingredients follow the same pattern, though the brief only named the other
  three. A row with an error, a new row and a row being asked about are always open.
  `EditsRows` holds which saved rows are open (`$open`, by id); toggling one is a
  Livewire round trip, which on the home network is not felt.
- **"Bring back" stays on a retired row**, beside it rather than in it: bringing one back
  only adds to what the picker can choose. "Delete" for a retired recipe is in its
  editor; for a retired stash meal (which has no editor), in its opened row.
- **Search and filter on `/recipes` are `App\Vault\VaultFilter`**, a plain class pinned
  in `tests/Unit/Vault/VaultFilterTest.php`: every word typed in the name or a bulk
  pack's name, case and accents aside; "<cook> can cook" keeps their recipes *and* the
  ones tagged for both; "15 min" is the chaos tier; "Splits a bulk pack" is any pack.
  Chips narrow together; one cook chip at a time. Only the vault is filtered ("Out of the
  vault" is listed whole), nothing is stored, and the picker never reads it. The search
  and the chips are in the address (`?q=`, `cook`, `quick`, `splits`), so Back from a
  recipe lands on the same list.
- **The recipe-file upload kept its place** above the vault list (the brief: "keeps its
  place and flow"), so on a phone the search sits under it. If the household would
  rather have the search first, it is a move of one line.
- **The week's time chip says minutes** ("15 min", "30 min", "60+ min"), so a night fits
  one phone line; the select's values are the tiers, and every other place keeps the
  tier names. The cook chip takes the cook's colour as soon as it is changed (Alpine),
  before the save, which is still the only thing that writes.
- **`x-form.input` and `x-form.select` take `bare`**, and `select` takes `chip`, for the
  settings rows; their contract (`field` is the property, the id and the error key) is
  unchanged.

## What MM-28 added (marking an ingredient as a bulk pack)

Each ingredient row in the recipe editor has a **Bulk pack** box, so a recipe goes into
the raw-split pairing (MM-11) without a trip to `/recipes/bulk-ingredients`. A recipe
file marks a row the same way. Demo: [`docs/demos/MM-28.md`](demos/MM-28.md).

- **A mark means "this row is a bulk pack named like the row".** Ticking "Ground beef"
  tags the recipe with the pack called Ground beef, made on save if there is none.
  Names compare as the `bulk_ingredients` column compares them (`ListedOnce`: case,
  accents and end spaces ignored, an inner space counts), so "ground BEEF" is the
  Ground beef pack and two recipes that mark it share one. A new pack has no fridge
  life of its own (the Settings default applies) unless one is typed on the row.

- **Decided: a row does not store its pack.** No `bulk_ingredient_id` on `ingredients`.
  The mark is read from the recipe's tags (`bulk_ingredient_recipe`) when the editor
  opens and written back to them on save. Why:
  - **One truth.** The tags are what the picker, the pairing, the split notes, the
    dashboard and the post already read (MM-11). A stored row link would be a second
    copy that every door has to keep equal to the tags: the editor, the file import,
    the bulk page's delete and rename, and the kitchen-project editor, which shares
    the table. The editor also rewrites its rows on every save (MM-15).
  - **The grocery list already links by name.** MM-11 labels the line that is "the
    ingredient named like the pack" with both nights. A marked row is named like its
    pack by construction, so the label works with no change.
  - **The file format said so.** MM-29 defined a row's `bulk_pack` as "a pack named
    like the row".
  - **No migration.**

  **So the grocery list merge (MM-7) and the split note (MM-11) are unchanged.** There
  is no stored link for them to use. The one cost is a rename: a pack renamed on the
  bulk ingredients page no longer matches the rows named like its old name. The
  recipe keeps the tag (nothing is lost; the pack moves under "Other bulk packs"), but
  the row shows unmarked and the list line loses its night labels, as it did before.
  Filed as **MM-33** (offer to rename the rows with the pack).

- **Decided: the checkbox section stays, as "Other bulk packs it splits", and never
  shows a pack a row is named like.** Each pack has exactly one control on the page,
  so the two cannot disagree:
  - a pack named like one of the recipe's rows is the row's mark;
  - any other pack is a checkbox below the ingredients: "Lean ground beef" drawing on
    the Ground beef pack, a pack renamed since (above), and the bulk page's
    hand-made packs.

  Removing the section would have dropped those tags silently on the next save.
  `BulkMarks::reconcile()` runs on every change: a ticked pack that a row is renamed
  to match is moved onto that row, marked, rather than left in two places.

- **One name is one pack.** Rows of the same name (garlic in cloves and in a jar) share
  a mark: ticking or unticking one does the same to the others (`BulkMarks::set()`).
  Otherwise unticking one leaves the pack tagged, and it comes back marked on reload.
  The first marked row of a name carries the fridge-life box. The others say "The same
  pack as ingredient 1."

- **The fridge life on a row is the pack's own, shared by every recipe that splits
  it,** and the row says so ("The Ground beef pack. Its fridge life is shared by every
  recipe that splits it."). It has the bulk page's rule and refusals: blank, or a whole
  number from 1 to 14 (`BulkPack::SHORTEST/LONGEST_FRIDGE_LIFE_DAYS`). The box is
  filled from the pack when the row is marked or renamed, and **only a change is
  written** (`BulkMarks::writesFridgeLife()`). This is the stash form's rule (MM-15):
  a recipe left open in one tab cannot undo a fridge life changed on the bulk page in
  another. A pack another save made in the meantime is written only if something was
  typed.

- **One transaction, as the editor always saved.** The recipe, any new pack, the tags,
  the rows and the prep steps go in together. A refusal writes nothing, including no
  pack. The refusals:
  - a marked row with no name: "Name the ingredient: a bulk pack is named after its
    row." A marked row is kept even when every box is empty, so it is asked about
    rather than dropped;
  - a fridge life that is not one, in the bulk page's words;
  - a new pack past the 60 the bulk page allows (`RecipeRules::BULK_PACKS_MAX`). This
    is checked in validation and again under a lock inside the transaction. Reusing a
    kept pack is always allowed.

  Two saves marking the same new name at once meet on the unique index or on a
  deadlock. The editor tries again up to three times, as the file import does
  (MM-29), and the retry finds the other save's pack. Finding or making a pack is one
  class, `App\Vault\BulkPackShelf`, used by both doors.

- **The recipe file, `bulk_pack` on an ingredient row** (optional boolean; the format
  stays `milly-recipe/1`):
  - **The recipe's packs are `bulk_packs` and the marked rows together**, each pack
    once (`BulkMarks::union()`, `RecipeDraft::packs()`), in that order, keeping the
    first spelling. So a row both marked and listed is one pack, not a refusal. The
    reader still refuses the same pack twice *within* `bulk_packs`, as before.
  - **`bulk_packs` stays valid, for a pack no row is named like**, and every file
    written before MM-28 uploads as it did. The spec, the agent block and both
    examples now mark the row and leave `bulk_packs` as `[]`. A file and the editor
    then describe a recipe the same way, and opening an uploaded recipe shows its
    row marked.
  - A refusal points at where the pack was named: `ingredients[0].bulk_pack (Chicken
    thighs): "Chicken thighs" would be a new pack…`, or `bulk_packs[0]: …`.
  - The schema is regenerated. `RecipeFileSchemaTest` adds three refusals (text, null,
    a pack name as the value) and five acceptances (a marked row with no `bulk_packs`;
    a marked row also listed; `false`; a pantry basic with no amount, marked; two
    units of one name, both marked), and checks them in both directions.
  - `tools/recipe-agent/` (MM-32) was not on `main` when this landed, so its copy of
    the schema follows when MM-32 merges.

- **The rule is one plain class, `App\Vault\BulkMarks`**, unit-tested with no
  database (`tests/Unit/Vault/BulkMarksTest.php`). It covers `namedLike()`, `open()`,
  `set()`, `reconcile()`, `leads()`, `union()` and `writesFridgeLife()`. The pages are
  in `RecipeEditorBulkMarksTest` (made inline, reused by name, shared by two recipes,
  unmarked, renamed, a tick moved onto a row, the refusals, the cap) and
  `RecipeUploadTest` (a marked row in a file, `bulk_packs` alongside it, a file and a
  typed recipe sharing one pack). `PhoneLayoutTest` covers the box and the fridge
  life at thumb size.

- **Known and accepted:**
  - The pack takes the row's spelling as typed, so a file's lowercase "pork shoulder"
    makes a lowercase pack. Rename it on the bulk page (and see MM-33).
  - A kitchen project has no bulk mark: projects have no packs (MM-12).

## What MM-39 changed (how the home server is deployed)

The home server was running a stack of its own, written by hand: MySQL 8.0, `php artisan
serve` as root, no scheduler, nothing on a volume but the database, and port 8011 open on
every network the server is on. There is now one home deploy, the `local-deploy` process
the household's other apps use. This replaces MM-10's `compose.home.yaml`, and the
`deploy-home.sh` script and `post-merge` hook that came after it. All three are gone.
Demo: [`docs/demos/MM-39.md`](demos/MM-39.md).

- **A production image after all.** MM-10 ran the development image at home because a second
  build path was not worth it. It is now, because the server's hand-written one had already
  drifted: no GD (so a recipe photo could not be saved), PHP 8.5, no starting settings. The
  `Dockerfile` has one `base` (PHP, extensions, `mysqldump`) and two images on it: `dev`,
  which `compose.yaml` names, and `prod`, the default. What the tests run on and what the
  server runs differ only above `base`.
- **`prod` runs as `www-data`, on 8080, with the code read-only.** `www-data` takes the
  server user's id, as in development, so the backups are files that user can read.
- **The scheduler is not behind a compose profile**, unlike the shared template. Milly
  without it looks fine and posts, reminds and backs up nothing, which is what happened.
- **Photos and logs are on volumes; the backups are a folder**, `~/docker/mealplanner-milly/backups`,
  shared with the dumps `deploy.sh` takes. Milly only ever counts and prunes `milly-*`
  files, so it leaves those alone, and nothing prunes them.
- **MySQL 8.4 has a volume of its own, `mysql84-data`.** The template's name, `db-data`,
  was the 8.0 volume, which 8.4 would have upgraded in place with no way back. The data went
  over by dump and restore. The 8.0 volume (`mealplanner-milly_db-data`) stays until the
  household says it can go.
- **Migrating is `deploy.sh`'s job, after its backup**, not something the container does on
  start. So is `HouseholdDefaultsSeeder`, which only adds. The cost: putting an old backup
  back by hand needs `artisan migrate` afterwards (README, "Backups").
- **Settings files: `.env` for compose, `app.env` for Milly.** The configuration is cached
  when the container starts, so an edit needs `docker compose up -d`. Settings → Slack used to
  say "nothing needs restarting"; it now names the file and the command.
- **Going back stops at MM-39**: earlier versions have no `prod` image.

## What MM-32 added (the recipe agent)

The household's recipe agent is a Claude skill in `tools/recipe-agent/`. They install
it in their own Claude, and it writes `milly-recipe/1` files from a web page, a YouTube
video, pasted text or a recipe-card photo. In use it never calls the app, and the app
never knows it exists. Demo: [`docs/demos/MM-32.md`](demos/MM-32.md). How to install:
[`tools/recipe-agent/README.md`](../tools/recipe-agent/README.md).

- **The contract rule: a format change updates the agent in the same commit.** This
  extends MM-29's "the app moves first". The agent's copy is the whole folder:
  - `reference/recipe-file.schema.json`, byte for byte the app's;
  - `SKILL.md` and `reference/rules.md`, which together name every field, unit,
    cook, effort tier and waitable field `RecipeFileFormat` has;
  - `reference/rules.md`, which is also the spec's "Instructions for the recipe
    agent" block, word for word;
  - `scripts/check_recipe.py`, the agent's own checker;
  - `examples/`, which must all upload.

  `tests/Unit/RecipeAgent/RecipeAgentContractTest.php` fails when any of them falls
  behind. A new field in `RecipeFileFormat` (MM-28's `bulk_pack`, say) fails it until
  the schema copy is replaced and the instructions say how to fill the field. A new
  unit fails it until `rules.md` lists it. Both were tried on this branch and failed
  as they should. `tests/Feature/RecipeAgentExamplesTest.php` uploads every example
  through the upload's own Livewire component into the seeded vault.

- **The agent checks its own files, and the app's suite checks the checker.**
  `check_recipe.py` is plain Python 3 (standard library), so it runs in Claude's
  sandbox. It validates against the schema copy with a small JSON Schema reader, and
  adds the three rules a schema can't say (two decimals, the same name and unit
  twice, the same pack twice). It refuses to run (exit 3) on a schema keyword it
  doesn't know, so a richer schema can't slip past it. The contract test runs it on
  the reader's own edge cases, both ways, so "the checker says OK" means "it uploads".
  It is stricter than the app in one place: an empty `source` is refused, because the
  household wants the source always filled.
  - **So the app image carries `python3`** (Dockerfile). Only the test suite uses it.
    The image tag `mealplanner-milly/app:local` is shared by every compose project on
    the machine, so the next rebuild elsewhere picks it up. A project still on an old
    image gets a clear failure from the contract test until it runs
    `docker compose build`.

- **The household's calls (asked in MM-32):**
  - **One dinner, one file.** A video with three dinners gives three files, and two
    recipes sharing an ingredient is a coincidence, not a link.
  - **A bulk pack only when it is one they already keep.** The agent can't see the
    app, so the household's packs are listed in the skill's `bulk-packs.md`. It starts
    with "Ground beef" and the household keeps it in step with the Bulk ingredients
    page. The agent never starts a new pack. The checker warns when a file names one
    that isn't listed. This replaces the agent block's "a main protein" rule (MM-29's,
    then MM-28's).
  - **A twist on a classic says so in its name**: "Cauliflower Chicken Alfredo", so a
    classic alfredo can still come in under its own name.

- **Shared ingredient names live in the skill, not the app.**
  `reference/ingredient-names.md` gives about 130 common ingredients one North
  American name, a store section and a pantry-basic value, with the other names it
  replaces ("Tomato purée" → "Tomato paste", "Beef mince" → "Ground beef"). The names
  match the ones the seeded recipes use. Ambiguous words ("coriander", "oregano") are
  left to context rather than listed. The checker warns on another name, and the
  contract test refuses an example that uses one. If the recipe editor should ever
  suggest these names too, the list moves into the app as editable data, and this
  file becomes a tested copy like the schema. Not built.

- **YouTube is read, not watched.** `scripts/youtube_source.py` runs `yt-dlp
  --skip-download` for the metadata and the creator's captions (or the automatic
  ones), and prints the description first, then the links in it that look like a
  written recipe, the chapters and a de-duplicated transcript. The skill reads the
  description first and follows a linked written recipe, whose amounts are not
  guesses. Without `yt-dlp`, or in a sandbox that can't reach YouTube, it asks for
  the description and transcript to be pasted.

- **What counts as a guess**, beyond MM-29's rules: an amount the cook says aloud or
  the linked recipe gives is not a guess. A buyable amount for a garnish (1 bunch of
  cilantro) is a guess, and so is a cooked amount turned into what to buy (6 cups of
  cooked rice is 2 cups). Effort is left to the household when the sources disagree
  (a video's "under 30 minutes" against the page's 10 + 30).

- **Known and accepted:**
  - The examples were written by Claude following the skill in this session (Claude
    Code), not yet by the household's own installed copy.
  - The upload on `/recipes` was walked over HTTP, through Livewire's own upload
    endpoints, because the browser tool can't drive a file chooser. Choosing a file
    with the real button is in the demo's "Still needs a person".
  - The spec's own example (`docs/examples/recipe.json`) says "Flour tortillas" and a
    "Chicken thighs" pack, which the agent's checker would warn about. It is the
    app's example of the format, not the agent's output, so it is left alone.

- **MM-28 merged first, so MM-32 took its format change** (the brief's "whichever
  merges second"). The schema copy now has `"bulk_pack"`, and the rules mark a kept
  pack on its row with `"bulk_pack": true`, leaving `"bulk_packs"` as `[]`. The
  household's rule still holds: only packs in `bulk-packs.md`, so MM-28's "a main
  protein" wording in the agent block is replaced. The checker warns on a marked row
  that isn't a kept pack. Its "same pack twice" check stays on `"bulk_packs"` alone,
  as the reader's does. Nana's Shepherd's Pie marks its Ground beef row.
  - **Found by the household's own file.** Their Claude made
    `mama-phat.json` (Mama Phat, from a YouTube video) before MM-32 merged, most
    likely from main's agent block, since only main had the row mark. It uses `"bulk_pack": true`, which this branch's checker refused
    until the merge, so the contract held from one side only until now. That file
    also marked "Pork loin" (not a kept pack) and wrote "Green onions" and "Chili
    flakes" (other names on the shared list): the checker now warns on all three.

## What MM-43 decided (portion control, for now, is a health rating)

The household asked for portion control. In the kickoff that turned out to mean calories,
plate sizes and leftovers, and the household then chose something much smaller to start
with. The full record, with a worked example, is
[`docs/kickoff/portions.md`](kickoff/portions.md). **Nothing is built in MM-43.** In short:

- **Each recipe is rated healthy, medium or unhealthy** (MM-46). A recipe nobody has rated
  counts as medium and says so. Nothing rates the existing recipes by itself.
- **The recipe agent rates what it writes** (MM-47), as an optional `"healthiness"` in
  `milly-recipe/1`. The rating doesn't put the recipe on hold, and replacing a recipe
  keeps a rating it already has.
- **Milly avoids unhealthy dinners in a row** (MM-48), across a shopping day too. It is a
  strong preference: if nothing else fits the night, she plans the unhealthy one. Healthy
  and medium are treated the same.
- **A new setting, "Unhealthy dinners in a row"** (MM-48), starts at 1. 0 turns it off.
- **A pick by hand always stands, with a warning** (MM-49).
- **Freezer meals and nights off never count as unhealthy.** Milly may therefore use a
  freezer meal to avoid a second unhealthy night, which moves MM-18's balance a little.
  The household was told.
- **The health rule goes before the raw split** (MM-11). A second half past its fridge life
  can be frozen, so a split is the easier one to give up.
- **No servings, no scaling, no calories.** The grocery list keeps buying what each recipe
  says, and the agent's "do not scale" rule stands.
- **Milly won't work out a weight-loss plan.** A free NIH tool already helps with that, and
  body weights don't belong in an app with no login.

## What MM-41 added (a recipe opens on a card to read)

Tapping a recipe used to open its editor. It now opens a read-only card, and the editor is
behind Edit. The look, and what the household said while picking it, is in
[`docs/design.md`](design.md), "The recipe card".

- **`/recipes/{recipe}` takes numbers only** (`whereNumber`). So `/recipes/new`,
  `/recipes/bulk-ingredients` and `/recipes/file-format` win wherever they are declared, and
  so will the next fixed page.
- **An edit comes back to the card; a new recipe still goes to the vault**, where the next
  one is added. Removing a recipe goes to the vault, as before (MM-38).
- **The way back keeps the search and filters.** The browser's Back does it through the
  address (MM-38). After an edit, Back would lead into the editor again, so the card has its
  own "Back to the recipes", and `/recipes` keeps its last filters in the session for it.
- **The card never states a recipe file's stand-in as a fact.** A file that doesn't know who
  cooks a dish is stored with a placeholder (MM-29), so the chip says "Who cooks: to check".
- **"To buy" and "Check you have" are the grocery list's own split** (`pantry_basic`), and a
  long list's sections are the recipe's own store sections in `store_section_order`. Nothing
  new is stored. For spices to have their own heading, give them the section "Spices".
- **8 ingredients is where a list folds and splits** (`IngredientCard::LONG`). It is how a
  page is laid out, not a household value, so it is a constant.
- **The card says "the night before", never a time.** It is about the recipe, not a night.
  `AheadOfDinner` works out the time once there is a date.
- **Only http and https sources are links**, so nothing typed there can run as a script.
- **Cooking instructions are stored after all, since MM-50.** The household asked for them
  here, even as a vague reminder. See "What MM-50 added".

## What MM-46 added (a recipe has a health rating)

The first piece of what MM-43 decided. The household rates a recipe under "How healthy" in
its editor, and the rating shows on its card and its row on `/recipes`.

- **It is `recipes.healthiness`, cast to `App\Enums\Healthiness`**: `healthy`, `medium` or
  `unhealthy`. The name is the recipe file's `"healthiness"` (MM-47), so there is one word
  for it.
- **Not rated is null, never "medium".** Every recipe saved before this starts there, and
  "Not rated yet" in the editor sets it back. MM-48 counts null as medium when it plans.
  `Healthiness::labelFor()` has the words for null too, so every page says the same.
- **The rating is quiet grey with an icon and the word**, also for unhealthy. No red or
  green: a colour means one thing in this app, and a rating is a fact, not a warning.
- **A recipe file doesn't touch it.** Replacing a recipe leaves its rating as it was, and a
  new recipe from a file starts not rated, until MM-47.
- **The example recipes are rated**, with made-up ratings: Chili healthy, Beef Bulgogi and
  Quick Pasta medium, Pupusas and White Boy Tacos unhealthy. Quick Pasta is medium so that
  the demo has something to change; the worked example in `kickoff/portions.md` has it
  unhealthy. Seeding again doesn't rate a recipe that is already there.

## What MM-42 added (recipe rows with the dish first, and the way back to the plan)

The rows on `/recipes` are layout 3 of the MM-41 mockup. The look is in
[`docs/design.md`](design.md), "The recipe card"; the row is `x-recipe-row`.

- **A card knows it came from the plan by its address**: `/recipes/{recipe}?plan=<shopping
  date>`, handed on by Edit and by the save (`App\Livewire\Concerns\ComesFromThePlan`). Not by
  the session, which is right for the list's filters but would be wrong here: with the plan in
  a second tab, or brought up by the browser's Back, the session would say the list.
- **It leads back to the same shop**: `/plan?shop=<shopping date>`. A date the plan no longer
  offers is ignored, so an old link opens the plan as usual.
- **Removing a recipe still goes to the vault**, also when it was opened from the plan: that is
  where "Bring back" is.
- **Initials are the first two words that say something**: "Mac and Cheese" is MC
  (`RecipeGlance::initials()`). A name with no letters keeps the fork and knife.
- **"No kid off-ramp yet" and "Add a photo" left the rows**, because the household's pick has
  neither. The first is on the recipe's card, and a photo is added in its editor.

## What MM-48 added (Milly avoids unhealthy dinners in a row)

What MM-43 decided, in the draw. Demo: [`docs/demos/MM-48.md`](demos/MM-48.md).

- **`App\Planning\UnhealthyNights` is the one place that counts.** Plain dates in, no
  database. `tooManyWith($night, $allowed)` is the picker's question, and it holds the
  "0 is off" rule. MM-49's warning is to ask the same class: `placeInRow()` is the
  "second" in "second unhealthy dinner in a row", and
  `MealPlanner::unhealthyNightsAround()` reads the nights to ask it about.
- **The nights come from every plan, by date.** So Wednesday's dinner counts for Thursday,
  also once it has been eaten, and Thursday's counts when Wednesday is re-rolled. A dinner
  the draw is about to replace doesn't count.
- **The rating is read as it is now.** Rating a recipe changes the next draw, never a
  dinner already planned. A retired recipe on a locked night still counts.
- **It can spend a freezer meal MM-18's balance would have kept.** A freezer meal counts as
  something else that fits. On a night the stash is open, after an unhealthy dinner, the
  unhealthy recipes leave the draw and the stash's chance goes up. If only unhealthy
  recipes fit, it is certain. The household was told and accepted it (MM-43). The stash
  stays shut on the nights it is kept from.
- **It goes before the raw split** (MM-11). Milly plans a second half past its fridge life,
  and says to freeze it, rather than a second unhealthy dinner.
- **No looking ahead.** Nights are drawn in date order, and an earlier one is never drawn
  again to help a later one. With few other dinners, the first night can use up the only
  one, and the nights after it are then unhealthy in a row.
- **Settings accepts up to a week in a row.** At 7, the eighth night can still be over
  the limit across several shops. Only 0 switches the preference off.
- **At 0 every seed draws what it drew before.** `UnhealthyDinnersPickerTest` compares 60
  windows with ones recorded on the code before this ticket.

## What MM-50 added (how to cook it, kept with the recipe)

The household writes how to cook a recipe in its editor, a line per step, and reads it on
the recipe card under "Cook". This replaces MM-29's "no cooking method is stored".

- **It is `recipes.cook_steps`, a JSON list of lines.** Null means nobody has written any.
  Not a table, because nothing points at a step or asks about one on its own.
- **Two or more lines are steps, one line is a reminder.** Nothing else says which it is.
  Steps are numbered and fold, shut when the card opens. A reminder always shows.
- **Prep steps stay separate and are the only ones that remind.** `PrepReminders` reads
  `recipe_prep_steps` and never `cook_steps`.
- **A pasted recipe's own numbers and bullets come off** (`App\Vault\CookingSteps`), because
  the card numbers the steps. "1.5 cups" stays whole.
- **At most 40 steps of 500 characters** (`RecipeRules`), the same in the editor and a file.
- **The recipe file takes an optional `"cook_steps"`**, a list of strings, and stays
  `milly-recipe/1`: every older file still uploads.
- **Replacing a recipe from a file without steps keeps the recipe's**, and the page says so.
  A file that has some, even a single line, replaces them, as its other fields do. The
  question before replacing says this.
- **The recipe agent writes 4 to 12 short steps in its own words**, or one line as a
  reminder when the source has no method. It says which reminders are its own, and never
  makes up a time or a temperature.
- **Not in Slack or on the kitchen dashboard.** The ticket left both out.

The household tried it and asked for three changes to the editor, made here too:

- **"How to cook it" is a box in "The recipe"**, above the kid off-ramp, not a card of its own.
- **The editor's cards open and close.** A recipe opens with only "The recipe" open; a new
  one, or one with a guessed amount to check, has "Ingredients" open too. A shut card shows
  one line of what is in it. A save that is refused opens the card with the problem. Which
  cards are open isn't remembered. "Remove it" and the kitchen project editor don't fold.
- **The store section has its own list** (`x-form.suggest`), on recipes and kitchen projects.
  The browser's `<datalist>` offers only what matches the words in the box, so a filled box
  offered nothing. Tapping now shows every section in use; any other word can still be
  typed, so sections stay free text (MM-3). "Your walk round the store" in Settings still
  has the browser's list: it has "Add" buttons for the sections left off.

## What MM-49 added (the plan page warns about unhealthy dinners in a row)

What MM-43 decided, on `/plan`. Demo: [`docs/demos/MM-49.md`](demos/MM-49.md).

- **It asks MM-48's rule.** `UnhealthyNights::isPastLimitOn()` is new there, and only puts
  `placeInRow()` and the limit together. `App\Planning\UnhealthyRow` has the words.
- **The warning is on the dinner that goes over, and on each one after it.** With 1 allowed,
  three in a row warn on the second and the third. The first never does: picking an unhealthy
  dinner for Monday puts the warning on Tuesday, if Tuesday's is unhealthy too.
- **The mark in the Choose list looks both ways**, as the draw does. It says how many the
  pick would make in a row ("makes 2 unhealthy in a row"), because beside Monday's choices
  "second" would be wrong.
- **A night that has gone by counts, but has no warning.** Nobody can change it.
- **A warning, never a refusal**, and nothing is stored. It is worked out on each read, so
  changing either night, a rating or the setting is enough to make it go.
- **More than 7 in a row isn't numbered.** The nights are read 7 either side, the most
  Settings allows, so a longer row may have started before that. It says "More than 7".
- **At most two queries for the warnings, and one for the marks**, whatever the number of
  nights or choices, because the page polls. At 0 there are none.
- **It isn't on `NightCard`.** The dashboard, the Slack post and the reminders build the same
  card, so the page keeps the warning beside it. `PlanPageUnhealthyRowTest` checks that none
  of the three says it.
- **Prep orange with the rating's `hamburger`**, in the compact notice a retired dinner uses.
  Red stays for something actually wrong.

## What MM-47 added (a recipe file and the recipe agent carry a health rating)

A new recipe arrives rated: the recipe agent rates what it writes, and the upload saves it.

- **The recipe file takes an optional `"healthiness"`**: `"healthy"`, `"medium"` or
  `"unhealthy"`. It stays `milly-recipe/1`, and every older file still uploads. The schema's
  values come from `App\Enums\Healthiness`.
- **Left out or `null` means not rated yet**, never medium. Anything else is refused,
  including `"Healthy"` with a capital and an empty text.
- **It can't wait for the household.** It is not in `RecipeFileFormat::WAITABLE` and never in
  `to_check`, so a rating alone doesn't keep a recipe out of the plan.
- **A rating the recipe already has stays when a file replaces it.** One with none takes the
  file's. If the file says something else, the page says the recipe's own was kept. The app
  doesn't record who gave a rating, so one from an earlier file counts as the household's.
- **The agent always rates, though the app doesn't ask it to.** Its checker refuses a file
  without a rating, as it does one without a `"source"`.
- **The guide for choosing one is rule 10** in the agent's `reference/rules.md`. It goes by
  the ingredients and the cooking, not the title, and medium is the answer when unsure. Of
  the agent's five samples, the cauliflower alfredo is healthy and the others are medium.
  **Burgers are unhealthy**, by name: the first guide made a cheeseburger medium, and the
  household said no.
- **Installing the skill again over an old copy doesn't replace it**: `cp -R` puts the new
  folder inside the old one, and Claude goes on reading the old rules. The agent's README now
  has its own steps for updating, which keep the household's `bulk-packs.md`.
