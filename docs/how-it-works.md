# How it works inside

[`use-cases.md`](use-cases.md) says *what* the household can do. This page says *how*:
which classes a request passes through, in what order, what each one reads and
writes, and where the rules and the transactions sit. Each section is one part of the
system, in the order the data flows: the runtime, the tables, the settings, the vault,
the planner, the grocery list, the shopping-day post, the kitchen dashboard, the daily
reminders, and then where each later part plugged in.

Read the diagrams with this key:

- **Solid** boxes and arrows are code that exists and runs today.
- **Dashed grey** boxes are parts that are not built yet, drawn where they will plug
  in, with the ticket that builds them.
- File references are relative to the repository root. `MealPlanner.php:135` means
  `app/Planning/MealPlanner.php`, line 135, as of the commit that added this page.

Two facts shape everything below:

1. **There are three front doors to the planning logic:** `milly:plan` and
   `milly:groceries`, run in a terminal, and the Plan page (`/plan`, MM-8), which calls
   the `MealPlanner` night methods and `GroceryListBuilder::currentFor()`. The other
   pages edit the data the planner reads.
2. **`MealPlanner` and `GroceryListBuilder` are the only classes that touch the
   database for planning.** Everything they call (`NightPicker`, `GroceryMerge`, …)
   is plain PHP with no database, which is why it is unit-tested in `tests/Unit`.

---

## 1. The runtime

Three containers on one machine at home. Nothing is reachable from outside the home
network, and nothing goes out to the internet yet.

```mermaid
flowchart LR
    subgraph lan["Home network"]
        phone["Phone or tablet<br/>browser"]
        term["Terminal<br/>docker compose exec app<br/>php artisan milly:plan"]
    end

    subgraph compose["Docker Compose on the home machine"]
        subgraph app["app container · Apache + PHP 8.4 · port 8000"]
            direction TB
            apache["Apache<br/>DocumentRoot public/"]
            laravel["Laravel<br/>routes/web.php"]
            lw["Full-page Livewire component<br/>app/Livewire/*.php"]
            layout["layouts/app.blade.php<br/>nav + page"]
            cmd["Artisan commands<br/>milly:plan · milly:groceries<br/>milly:post-plan · milly:remind<br/>milly:reminders"]
            apache --> laravel --> lw --> layout
        end
        sched["scheduler container<br/>docker/scheduler.sh: schedule:run<br/>every minute, runs in the household time zone<br/>milly:post-plan and milly:remind every minute"]
        db[("db container<br/>MySQL 8.4<br/>volume db_data")]
    end

    slack["Slack<br/>the plan and list · MM-9<br/>the daily reminders · MM-13"]

    phone -- "HTTP on the LAN" --> apache
    term --> cmd
    lw --> db
    cmd --> db
    sched --> db
    sched -- "posts when a shop or a reminder is due" --> slack

```

**On the home server** (MM-39) the same three containers run from `deploy/docker-compose.yml`
with the Dockerfile's `prod` image: code, dependencies and built assets baked in, Apache on
8080 published on the Tailscale address only, photos and logs on volumes. Nothing is
installed or migrated at start; `scripts/deploy.sh` backs up, builds, migrates and seeds.
The rest of this section is the development stack.

**On boot, the `app` container** (`docker/entrypoint.sh`) does this, in order: copy
`.env.example` to `.env` if missing → `composer install` → generate `APP_KEY` →
`npm ci` and `npm run build` if the assets are missing → wait for MySQL → `migrate` →
seed `HouseholdDefaultsSeeder` (it only *adds* settings, so edits survive a restart) →
start Apache. The **scheduler** waits for the app to be healthy, then runs
`schedule:run` at the top of every minute (`docker/scheduler.sh`), each a fresh process, so
a change to `.env` is read on the next minute. `routes/console.php` declares three jobs:
`milly:post-plan`, which runs every minute, posts only when a shop's plan is due (section 7)
and then pings the outside missed-post check; `milly:remind`, every minute, which sends each
reminder when it is due (section 9, MM-13); and `milly:backup --if-due`, every fifteen
minutes, which makes the day's backup (MM-10), with the recipe photos beside it (MM-35).

**A page request**: Apache → `public/index.php` → `routes/web.php`, which maps each
URL straight to a Livewire class (`/recipes` → `App\Livewire\Recipes`) → the
component renders inside `resources/views/layouts/app.blade.php`. There is no login
and no middleware of the app's own. A click on the page posts back to Livewire's
update endpoint, which calls a public method on the same component.

**Clocks**: everything is stored in UTC (`config/app.php`). The household's time zone
is the `time_zone` setting. `AppServiceProvider::scheduleInTheHouseholdTimeZone()`
copies it into `app.schedule_timezone` when a console command boots, so a future
`dailyAt('15:00')` fires at 3 pm in the kitchen.

**Sessions, cache and queue** all use the database driver. There is no queue worker,
and nothing dispatches a job or reads the cache.

---

## 2. The tables

Every household table, and what happens to the rows that point at a row you delete.
The arrow labels say what a delete does: `cascade` deletes the children,
`null on delete` empties the pointer.

```mermaid
erDiagram
    RECIPES ||--o{ RECIPE_PREP_STEPS : "cascade"
    RECIPES ||--o{ BULK_INGREDIENT_RECIPE : "cascade"
    BULK_INGREDIENTS ||--o{ BULK_INGREDIENT_RECIPE : "cascade"
    RECIPES ||--o{ INGREDIENTS : "polymorphic, deleted in code"
    KITCHEN_PROJECTS ||--o{ INGREDIENTS : "polymorphic, deleted in code"
    FREEZER_ITEMS |o--o{ KITCHEN_PROJECTS : "restocked by, null on delete"
    PLANS ||--o{ PLAN_NIGHTS : "cascade"
    PLANS ||--o{ PLAN_GROCERY_ITEMS : "cascade"
    PLANS ||--o{ PLAN_PROJECTS : "cascade"
    KITCHEN_PROJECTS ||--o{ PLAN_PROJECTS : "cascade"
    RECIPES |o--o{ PLAN_NIGHTS : "null on delete"
    FREEZER_ITEMS |o--o{ PLAN_NIGHTS : "null on delete"
    RECIPES ||--o{ MEAL_HISTORY : "cascade"

    RECIPES {
        string name UK
        string cookable_by "me, partner, both"
        string effort_tier "15, 30 or 60+ min"
        string healthiness "healthy, medium, unhealthy; null when not rated, MM-46"
        text kid_off_ramp
        json cook_steps "how to cook it, a line each; one line is a reminder; null when none, MM-50"
        string source "URL or YouTube, MM-29"
        json to_check "a recipe file left these; null when checked"
        timestamp retired_at "set instead of deleting"
    }
    RECIPE_PREP_STEPS {
        string description
        int lead_time_hours "0 to 168"
        int position
    }
    BULK_INGREDIENTS {
        string name UK
        int fridge_life_days "null means the setting"
    }
    BULK_INGREDIENT_RECIPE {
        bigint recipe_id FK
        bigint bulk_ingredient_id FK
    }
    INGREDIENTS {
        string ingredientable_type "Recipe or KitchenProject"
        bigint ingredientable_id
        string name
        decimal quantity "nullable"
        bool quantity_guessed "a recipe file's guess, MM-29"
        string unit "nullable"
        string store_section "free text"
        bool pantry_basic
    }
    FREEZER_ITEMS {
        string name UK
        int portions_left "the only thing counted"
        int thaw_lead_time_hours
        text kid_off_ramp
        timestamp retired_at
    }
    KITCHEN_PROJECTS {
        string name UK
        int every_days
        bigint produces_freezer_item_id FK
        int produces_portions
        date last_done_on
    }
    PLANS {
        date shopping_date UK
        date first_night
        date last_night
        timestamp grocery_list_changed_at
    }
    PLAN_NIGHTS {
        bigint plan_id FK
        date date "unique per plan"
        string cook
        string time_budget
        bool overrides_schedule
        string selection "recipe, freezer_item, night_off, nothing_fits"
        bigint recipe_id FK
        bigint freezer_item_id FK
        bool holds_freezer_portion
        bool is_locked
        json pick_reason
    }
    PLAN_GROCERY_ITEMS {
        bigint plan_id FK
        string name
        char merge_key "sha256, unique per plan"
        json meals
        decimal quantity
        bool checked
        timestamp checked_at
    }
    PLAN_PROJECTS {
        bigint plan_id FK
        bigint kitchen_project_id FK "unique per plan"
        date prep_date "the prep block it is on"
        string reason "never_done, due, stash_low"
        date done_on "the block's day, or the day made if earlier (DoneDay)"
    }
    MEAL_HISTORY {
        date cooked_on
        bigint recipe_id FK
    }
    SETTINGS {
        string key UK
        json value
    }
    COOK_SCHEDULE_NIGHTS {
        string weekday UK
        string cook
        string time_budget
    }
    KID_BACKUP_FOODS {
        string name UK
        decimal quantity
        string unit
    }
```

What the shape of these tables decides:

- **A plan night copies its cook and time** from `cook_schedule_nights` rather than
  pointing at it, so editing the normal week never rewrites a plan already made.
- **`ingredients` is one table for two owners.** It has no database foreign key, so
  `Recipe` and `KitchenProject` delete their ingredients in a `deleting` model event.
  It exists so that a kitchen project's needs can join the same grocery merge, which
  they do for the projects on a plan's prep block (MM-12).
- **A plan records the kitchen projects on its prep block** (`plan_projects`, MM-12),
  as it copies its nights' cooks: stored when the plan is made, so marking one done does
  not take its ingredients off a list already shopped with.
- **The deletes are why recipes are retired, not deleted.** Deleting a recipe would
  cascade away its `meal_history` (the variety rule's only input) and null out
  `plan_nights.recipe_id` (a planned night with no dinner). So "remove" sets
  `retired_at`, and a real delete is only allowed when nothing points at the row.
- **The grocery list is stored**, one row per line, so two phones see the same ticks.
  `unique (plan_id, merge_key)` makes the database refuse a second row for one line.
- `settings`, `cook_schedule_nights` and `kid_backup_foods` stand alone. Nothing
  points at them.
- `shopping_day_posts` (MM-9, one row per shop) and `reminder_posts` (MM-13, one row per
  reminder kind per kitchen day, `unique (kind, day)`) stand alone too: they are the records
  that a Slack post went out, keyed by dates rather than by a plan, so they survive a plan
  being deleted and made again.

---

## 3. Settings

One row per setting in `settings`, the value stored as JSON. Every read goes through
`App\Settings\HouseholdSettings`, which holds every default in one place
(`defaults()`). There is **no cache**: each getter is one `SELECT`, so a change on the
Settings page is seen by the very next command.

```mermaid
flowchart LR
    page["Settings page<br/>/settings<br/>Livewire\Settings"]

    subgraph save["Settings::save()"]
        direction TB
        tidy["tidyInput<br/>trim names, times to HH:MM,<br/>drop blank aisles"]
        val["validate<br/>7 nights, 1 to 7 distinct shopping days,<br/>prep ends after it starts, real time zone,<br/>lookback 0 to 90, each aisle once"]
        tx["one DB transaction"]
        tidy --> val --> tx
    end

    settings[("settings<br/>14 rows · key + JSON value")]
    week[("cook_schedule_nights<br/>7 rows")]
    hs["HouseholdSettings<br/>typed getters + defaults"]

    page --> save
    tx -- "14 keys via set()" --> settings
    tx -- "saveTheWeek()" --> week
    settings --> hs

    hs --> planner["Planner<br/>shopping days, time zone,<br/>solo cap, lookback, freezer rule"]
    week --> planner
    hs --> grocery["Grocery list<br/>store_section_order, cook names"]
    hs --> render["Anything shown to a person<br/>cookLabel(), the time zone"]
    hs --> provider["AppServiceProvider<br/>scheduler time zone"]
    hs --> post["plan_post_time<br/>read by the shopping-day post<br/>MM-9"]
    hs --> dash["dinner_time · prep_block · shopping_times<br/>read by the kitchen dashboard<br/>MM-14"]
    hs --> remind["daily_dinner_reminder_time · prep_reminder_time<br/>read by the reminders<br/>MM-13"]
```

- **The page edits all 18 settings.** MM-13 added `prep_reminder_time`; MM-22 added four:
  `variety_lookback_days`, `partner_solo_effort_cap`,
  `freezer_meals_on_solo_or_chaos_nights_only` (under "How dinners are picked") and
  `store_section_order` (under "Your walk round the store"). The aisle-order rules
  that are plain logic live in `App\Grocery\StoreWalk` and
  `GrocerySectionOrder::unnamed()`.
- **Three settings reach a plan already out, because they are applied on read:** the
  cooks' names (`cookLabel()`), the aisle order (`GroceryList::of()` sorts on every
  read) and the solo cap (`Pick::timeAvailable`, MM-20). No dinner, tick or amount
  moves; the page's save banner says so.
- **The plan-post time is read by the shopping-day post** (`PlanPost`, MM-9), on every
  minute's run, so a change on the Settings page takes effect without a restart.
- **The dinner time and the prep block are read by the kitchen dashboard** (MM-14): the
  dinner time is when a prep step's lead time is counted back from, the prep block is
  "next prep block". **The two reminder times are read by `milly:remind`** on every run
  (MM-13), through `ReminderTiming::fromSettings()`, with the dinner time, the shopping
  times and the prep block.
- **`cookLabel()`** is how a cook becomes a name on screen: the household's name for
  `me` and `partner`, the enum's own label for `together` and `nobody`. Names are
  applied when something is shown, never stored in a plan, so renaming a cook renames
  them everywhere.
- **`shoppingTimes()` sorts Monday-first when read**, not when saved.
- **`at('18:00', $date)`** turns a stored time plus a calendar date into a real moment
  in the household's zone. It is how "after the shop" is worked out. It calls
  `TimeOfDay::on($time, $date, $zone)`, the one function that does this (MM-13), which
  `AheadOfDinner`, `NextBlocks`, `PlanPostTiming` and `ReminderTiming` call with the zone
  they were built with.

---

## 4. The vault

The vault pages are forms over the tables in section 2. Two of their flows are worth
drawing: saving a recipe, and taking one out of the vault.

### Saving a recipe

```mermaid
sequenceDiagram
    actor Cook as Me or my partner
    participant Ed as RecipeEditor
    participant Ph as PhotoDownload, PhotoImage, PhotoStore
    participant DB as MySQL

    Cook->>Ed: Save the recipe
    Ed->>Ed: tidyInput drops empty ingredient and prep rows
    Ed->>Ed: validate. Unique name, amounts above 0 with 2 decimals, the same name and unit not listed twice, lead time 0 to 168 h
    opt a photo was picked or a link pasted (MM-35)
        Ed->>Ph: download the link once (a page: its og:image), resize to two JPEGs
        Ph-->>Ed: a new key, files written to storage/app/photos, or PhotoRefused: the whole save refused
    end
    rect rgb(236, 253, 245)
        Note over Ed,DB: one transaction. All of it is saved, or none of it
        Ed->>DB: recipes. Insert or update name, who can cook it, effort, kid off-ramp, how to cook it, photo key
        Ed->>DB: bulk_ingredient_recipe. Sync the bulk-pack tags
        Ed->>DB: ingredients. Delete this recipe's rows, insert the form's rows
        Ed->>DB: recipe_prep_steps. Delete, then insert in the order shown
    end
    Ed->>Ph: after the commit, delete the replaced photo's files (or, on a failed save, the new ones)
    Ed-->>Cook: Back to the recipe's card with "Beef Bulgogi is saved." (MM-41; a new recipe goes to /recipes)
```

**A photo file is never rewritten** (MM-35): a new photo gets a new key, so the nightly
backup's `milly-….photos.tar` holds exactly the pictures its dump names.

The ingredients and prep steps are **rewritten wholesale** rather than matched row
by row. That is safe because nothing points at an ingredient row by id: the grocery
list copies amounts out of them when it is built.

**The editor never touches the stored grocery list.** An edited recipe makes the
list stale, and the list catches up the next time it is read through the builder
(section 6).

### Uploading a recipe file (MM-29)

```mermaid
sequenceDiagram
    actor Cook as Me or my partner
    participant Up as RecipeUpload
    participant Rd as RecipeFileReader
    participant Im as RecipeFileImport
    participant DB as MySQL

    Cook->>Up: Choose a .json file, Upload recipe
    Up->>Rd: read(text). Plain PHP, no database
    Rd-->>Up: RecipeDraft, or RecipeFileRefused with every problem by field
    Up->>Im: create(draft)
    rect rgb(236, 253, 245)
        Note over Im,DB: one transaction. All of it is saved, or none of it
        Im->>DB: recipes. Name taken? Throw RecipeNameTaken, nothing written
        Im->>DB: recipes. Insert, with source, health rating and to_check
        Im->>DB: bulk_ingredients. Find by name, create only when new
        Im->>DB: ingredients. Store sections take the spelling already in use
        Im->>DB: recipe_prep_steps
    end
    Up-->>Cook: /recipes, or the editor when something is left to check
    Note over Cook,Up: Name taken: replace (same row, history and health rating kept, and its cooking steps when the file has none) or save under another name
```

The reader and the import share their bounds with the editor through
`App\Vault\RecipeRules`, so a file cannot store a recipe the editor would refuse to
save. `MealPool::fromVault()` skips a recipe whose `to_check` is set; saving it in the
editor clears it.

### Taking a recipe or a freezer meal out of the vault

```mermaid
sequenceDiagram
    actor Cook as Me or my partner
    participant Page as Recipes or Kitchen page
    participant MU as MealUsage
    participant Ret as Retirement
    participant MP as MealPlanner
    participant DB as MySQL

    Cook->>Page: Remove
    Page->>MU: of(meal)
    MU->>DB: plan nights that use it, times cooked, projects that restock it
    MU-->>Page: forecast. Which nights get re-picked, which locked night keeps it, what the stash will count
    Page-->>Cook: warning, before anything is written
    Cook->>Page: Take it out of the vault
    Page->>Ret: retire(meal)
    rect rgb(236, 253, 245)
        Note over Ret,DB: one transaction
        Ret->>DB: set retired_at first, so the re-pick cannot choose it again
        loop each night that has not passed and is not locked
            Ret->>MP: rerollNight(night)
            MP->>DB: release the night. A held freezer portion goes back to the stash
            MP->>DB: pick again from the vault without it, or keep it with "nothing else fits"
            MP->>DB: rebuild that plan's grocery list
        end
    end
    Ret-->>Page: Removal. What actually changed, night by night
    Page-->>Cook: outcome banner
```

- **Forecast and outcome are separate objects on purpose.** `MealUsage` predicts;
  `Removal` reports what really happened by comparing each night before and after.
  They differ when nothing else fits a night and the planner keeps the meal.
- **Locked nights and nights that have passed are never re-picked.** A lock is the
  household's answer for that date, and a past night is history.
- **"Delete for good"** goes through `Retirement::deleteForGood()`, which locks the
  row (`SELECT … FOR UPDATE`), checks again inside the transaction that nothing
  points at it, and only then deletes. A page left open while a plan was made cannot
  destroy anything.
- **`MealUsage`, `Removal` and `UsedNight` are pure values** apart from
  `MealUsage::of()`, so the wording of every warning is unit-tested without a
  database.

---

## 5. Planning a window

`MealPlanner` is the one class the rest of the app is meant to call. It reads
settings and the vault, turns them into plain values, hands them to the picking
classes, and writes the result. The picking classes never see the database.

```mermaid
flowchart LR
    subgraph db["Reads and writes the database"]
        direction TB
        MP["MealPlanner"]
        GB["GroceryListBuilder"]
    end
    subgraph pure["Plain PHP, unit-tested, no database"]
        direction TB
        SC["ShoppingCalendar<br/>which nights a shop feeds"]
        WCS["WeeklyCookSchedule<br/>who cooks, how long"]
        WP["WindowPicker<br/>nights in date order"]
        NP["NightPicker<br/>every rule for one night"]
        PR["PlanningRules<br/>solo cap, lookback, freezer rule,<br/>pack preference, unhealthy in a row"]
        MPool["MealPool<br/>used meals, reserved portions"]
        SR["SeededRandom<br/>the weighted draw"]
        Pick["Pick + NothingFitsReason<br/>the result, and why"]
        RS["RawSplitPairing + BulkPack<br/>which dinners split a pack,<br/>and does the raw half keep (MM-11)"]
        UN["UnhealthyNights<br/>how many unhealthy dinners<br/>come in a row (MM-48)"]
    end
    MP --> SC
    MP --> WCS
    MP --> WP --> NP
    NP --> PR
    NP --> MPool
    NP --> SR
    NP --> Pick
    NP --> RS
    NP --> UN
    MP --> UN
    MP --> RS
    MP --> GB
```

### `milly:plan`, step by step

```mermaid
sequenceDiagram
    participant C as milly:plan
    participant MP as MealPlanner
    participant SC as ShoppingCalendar
    participant WP as WindowPicker and NightPicker
    participant GB as GroceryListBuilder
    participant DB as MySQL

    C->>MP: nextWindow()
    MP->>DB: settings. shopping_times, time_zone
    MP->>SC: nextWindow(today in the kitchen)
    SC-->>MP: the shop on or after today, and the nights up to the next shop
    C->>MP: planWindow(window, seed, replan)
    rect rgb(236, 253, 245)
        Note over MP,DB: DB transaction
        MP->>DB: meal_history. Ask which past recipe nights have no row yet, then insert them in one statement (MM-21)
        MP->>DB: plans. Find or create by shopping date, set first and last night
        MP->>DB: plan_nights. Take over this window's nights from any older plan
        MP->>DB: plan_nights. One row per night, cook and time copied from cook_schedule_nights
        MP->>MP: choose which nights to roll. Not locked, not passed, and empty or replan
        MP->>DB: release those nights. A held freezer portion goes back
        MP->>DB: MealPool.fromVault. Recipes and freezer meals not retired, last cooked dates (for a freezer meal, the last night a portion was spent on, MM-18)
        MP->>WP: pick(briefs, pool, SeededRandom, kept nights)
        WP-->>MP: one Pick per night
        MP->>DB: plan_nights. Write the dinner, note and reason. Freezer pick locks the item and spends a portion
        MP->>DB: plan_projects. KitchenProjects.placeOn reads, BlockPlacements.decide decides, placeOn writes. The projects due by the window's prep block, read after the dinners spent their portions (MM-12)
    end
    Note over MP,DB: after the commit (MM-24). A failure here is reported, and the dinner stays
    MP->>GB: rebuild(plan), and every plan that gave nights up
    GB->>DB: plan_grocery_items. Reconcile (section 6)
    MP-->>C: the plan and its nights
    C->>C: print the table. Cook names through cookLabel, reasons through Pick.explain
```

- **Everything except the grocery list is one transaction, history catch-up
  included.** If a freezer portion runs out halfway (`PlanningException::noPortionsLeft`),
  the whole plan rolls back, and so does the history it caught up (MM-21). The
  catch-up is three queries however much history there is: the time zone, one
  question, one insert. The list is made after the commit (MM-24), so a list that
  cannot be written leaves the plan in place.
- **`--dry-run` runs exactly the same code** inside a transaction it always rolls
  back (`previewWindow()`), so the preview can never disagree with the real thing.
- **The seed is not stored.** `--seed=42` makes a roll repeatable for tests and demos;
  a normal roll is fresh every time.
- **Nights that have passed are history**: never invented, never re-rolled, never
  moved to another plan, never given new cooks, and their freezer portion is never
  handed back.

### How one night is picked

`NightPicker::pick()`. Everything it needs is passed in, so every branch here has a
unit test.

```mermaid
flowchart TD
    start(["A night to fill:<br/>date, cook, time budget"]) --> who{"Is anybody cooking?"}
    who -- "nobody" --> off["Night off<br/>no meal, nothing to buy"]
    who -- "me, partner or together" --> time["Time available<br/>= the night's budget,<br/>capped at partner_solo_effort_cap<br/>when my partner cooks alone"]

    time --> rec["For each recipe in the vault"]
    rec --> r1{"Can this cook make it?<br/>me ✗ partner-only,<br/>partner ✗ me-only,<br/>together ✓ all"}
    r1 -- no --> c1["count: ruled out by cook"]
    r1 -- yes --> r2{"Effort fits<br/>the time available?"}
    r2 -- no --> c2["count: ruled out by time"]
    r2 -- yes --> r3{"Already used<br/>this window?"}
    r3 -- yes --> c3["count: already taken"]
    r3 -- no --> cand["Candidate"]

    time --> fz{"Freezer allowed tonight?<br/>partner solo, or 15 min or less<br/>while the solo-or-chaos rule is on"}
    fz -- no --> nofz["No freezer candidates"]
    fz -- yes --> f1{"A portion left,<br/>counting this roll's reservations?"}
    f1 -- no --> c4["count: freezer empty"]
    f1 -- yes --> f2{"Already used<br/>this window?"}
    f2 -- yes --> c5["count: freezer taken"]
    f2 -- no --> cand

    cand --> any{"Any candidates?"}
    c1 & c2 & c3 & c4 & c5 & nofz --> any
    any -- no --> nf["Nothing fits<br/>the counts are stored as pick_reason<br/>and worded later with the cook's name"]
    any -- yes --> hq{"Would one more unhealthy dinner make<br/>more in a row than Settings allows?<br/>both neighbours, across the shops (MM-48)"}
    hq -- "yes, and something else fits" --> hdrop["Unhealthy recipes<br/>left out of the draw"]
    hq -- "yes, but only unhealthy ones fit" --> w
    hq -- "no, or the setting is 0" --> w
    hdrop --> w["Weight each candidate<br/>1 + days since last cooked, up to the lookback<br/>never cooked = the maximum<br/>a freezer meal's last cooked = the last night a portion was spent on (MM-18)"]
    w --> bend{"Would a recipe split a bulk pack<br/>with a dinner on the window? (MM-11)"}
    bend -- "inside the fridge life" --> boost["x raw_split_preference<br/>(a setting, 10 to start; 1 = none, MM-27)"]
    bend -- "past it, and another recipe fits" --> drop["Left out of the draw"]
    bend -- "no" --> same["Unchanged"]
    boost & drop & same --> scale["Freezer weights scaled so the<br/>stash's share of the draw is unchanged"]
    scale --> draw["Weighted draw with SeededRandom"]
    draw --> take["Mark it used for the rest of the window.<br/>A freezer meal reserves a portion in memory"]
    take --> done(["Pick: the recipe or the freezer meal"])
```

- **"No repeat in a window" is the only hard rule about the draw's variety.** Having been
  cooked recently only means fewer tickets in the draw (21 days by default), so a
  small vault still produces a dinner. A hand-pick is not the draw: the household may
  put the same meal on two nights, and the planner says so before the tap
  (`MealPlanner::handPickChoicesFor()`, MM-19).
- **A hand-pick overrides the picking rules, but not the box.** The cook, the time, the
  freezer gate and the no-repeat rule all give way to the household's choice. A freezer
  meal with no portion in the box, and a meal taken out of the vault, are refused by
  `chooseMeal()` with a sentence that names the meal and the night, and nothing is written
  (MM-19, `App\Planning\HandPick`).
- **A raw split is a preference, worked out on read (MM-11).** The draw favours a dinner
  that splits a bulk pack with one already on the window, inside the pack's fridge life
  counted from the shop, and leaves out a second half past it whenever another recipe
  fits. The splits on a saved window are worked out every time it is read
  (`MealPlanner::splitsFor()`), never stored, so a re-roll or a hand-pick on one night
  moves the note on the other. A hand-pick past the fridge life is never refused; the
  first night says to freeze the second half.
- **Unhealthy dinners in a row are avoided, not banned (MM-48).** `UnhealthyNights`
  counts consecutive dates. `MealPlanner::unhealthyNightsAround()` gives it the nights
  that already hold an unhealthy dinner, on every plan, locked and hand-picked ones
  included, and `WindowPicker` adds each night as it is drawn. The rule goes before the
  raw split. A freezer meal counts as something else that fits. `/plan` asks the same
  class for its warning and for the marks in the Choose list (MM-49).
- **Freezer meals skip the cook and effort checks.** They are 80% prepped, so they
  only need the night to be short enough.
- **Retired recipes never reach the picker.** `MealPool::fromVault()` only loads
  rows with no `retired_at`.
- **The reason is stored as counts, not as a sentence** (`NothingFitsReason`),
  because the sentence names the cook and the cook's name is a setting that can
  change.

### The freezer portion lifecycle

`freezer_items.portions_left` is the only thing in the app that is counted. Exactly
one method takes a portion out (`MealPlanner::reservePortionFor`) and exactly one
puts one back (`PlanNight::releaseFreezerPortion`). The night records that it is
holding one (`holds_freezer_portion`), so releasing twice cannot add a portion that
was never taken.

```mermaid
stateDiagram-v2
    direction LR
    Stash: In the stash
    Held: Held by a planned night
    Eaten: Eaten

    [*] --> Stash: typed on /kitchen
    Stash --> Held: picked, or chosen by hand. Row locked, portions_left - 1
    Held --> Stash: re-rolled, cook set to nobody, night dropped, plan deleted, stash item retired. portions_left + 1
    Held --> Eaten: the night's date passes
    Eaten --> [*]: never handed back
    Stash --> [*]: typed down on /kitchen
    [*] --> Stash: a kitchen project marked done on /plan. portions_left + produces_portions (MM-12)
```

- **A plan's `deleting` event releases its nights' portions.** It has to be the plan:
  `plan_nights` rows go by MySQL cascade, so no event on a night would ever fire.
- **The `/kitchen` form only writes counts the household typed.** The planner spends
  and returns portions while the page is open, and posting every row back would undo
  that.
- **"Done" on a kitchen project adds its portions** (`KitchenProjects::markDone()`,
  MM-12), under row locks taken project, freezer meal, placement — the freezer meal
  before the placement, as the planner takes them — and stopping at 99. It records the
  block's day (`DoneDay`), so a tap the morning after does not push the next block back. It touches no night, so the stash's recency (MM-18) does not move: a batch made is
  not a portion eaten.
- **At or under `low_freezer_stash_portions` an item is low** (`StashLevel`, 0 means
  never, a retired item never), flagged on `/plan` and `/dashboard`, and its project
  goes on the next prep block planned.

---

## 6. The grocery list

`GroceryListBuilder` is the only grocery class that touches the database. It turns a
plan into needs, hands them to the pure merge classes, and reconciles the result with
the stored rows.

### From a plan to a list

```mermaid
flowchart TD
    nights[("plan_nights of the plan")] --> sel{"What is the night?"}
    sel -- "freezer meal, night off,<br/>nothing fits, not planned" --> none["Buys nothing"]
    sel -- "a recipe" --> ing[("ingredients<br/>where the owner is that Recipe")]
    ing --> need["One IngredientNeed per row<br/>tagged with the dinner's name.<br/>A recipe on two nights counts twice.<br/>A bulk pack two dinners split is tagged<br/>with the night too: Beef Bulgogi Mon (MM-11)"]
    kid[("kid_backup_foods<br/>every row")] --> kneed["One need per food<br/>section Kid backup<br/>added last"]
    pp[("plan_projects of the plan<br/>done or not")] --> proj["Their projects' ingredients<br/>tagged Mon prep: Big batch minestrone<br/>after the dinners, before the kid backups (MM-12)"]

    need --> merge["GroceryMerge<br/>fold needs with the same merge key:<br/>name and unit, lower-cased,<br/>spaces collapsed. No unit conversion"]
    kneed --> merge
    proj --> merge

    merge --> rules["Amounts add up. A need with no amount adds nothing.<br/>The first spelling wins.<br/>A pantry basic only if every need says so"]
    rules --> together["keepNamesTogether<br/>every line with the same name<br/>takes the first real section"]
    together --> group["GroceryList<br/>pantry basics go to Check you have, always last.<br/>No section goes to Other"]
    group --> order["Order the sections<br/>store_section_order setting,<br/>otherwise alphabetical"]
    order --> out(["The list the window asks for"])

```

A split pack's line reads `Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)`,
or `… White Boy Tacos Wed from frozen)` when the second half falls past the fridge life
(MM-11). Only the label changes; the amounts are the recipes' own, so
`AmountLimits::worstLine()` still bounds every line. A project's needs do add amounts,
so the bound counts up to 40 projects of 80 rows each (MM-12).

Why `1 lb` and `500 g` of beef stay two lines: they have different merge keys, and
converting between them would be the app inventing household data. Both lines share
a section, so they sit next to each other.

### Rebuilding without losing a tick

The list is **stored**, because both phones must see the same ticks. When the plan
changes, `rebuild()` reconciles line by line instead of replacing the list.

```mermaid
flowchart TD
    start(["rebuild(plan)"]) --> passed{"Has the window's<br/>last night gone by?"}
    passed -- yes --> alone["Left exactly as it was shopped.<br/>Nothing written"]
    passed -- no --> lock["Transaction. Read the plan's rows<br/>SELECT … FOR UPDATE,<br/>so a second rebuild waits for this one"]
    lock --> each["For each line the plan now asks for"]
    each --> found{"A stored row with<br/>the same merge key?"}
    found -- no --> add["Insert, unticked<br/>an upsert on plan_id + merge_key,<br/>so a race cannot store it twice"]
    found -- yes --> dup["Keep one row: the ticked one, or the oldest.<br/>Delete any duplicates and log it"]
    dup --> more{"It is ticked and the plan<br/>now asks for more?"}
    more -- yes --> untick["Untick it<br/>we had enough of the old amount"]
    more -- no --> keep["Keep the row and its tick,<br/>update the amount and the dinners"]
    lock --> left["Stored rows nothing wants any more"]
    left --> del["Delete them, ticked or not"]
    add & untick & keep & del --> moved{"Did any line really<br/>change?"}
    moved -- yes --> stamp["plans.grocery_list_changed_at = now"]
    moved -- no --> quiet["Nothing stamped"]
```

- **"Asks for more"** means the amount went up, or an amount appeared at the same
  time as a second dinner started wanting the line. The same single dinner gaining an
  amount is a recipe getting more precise, and keeps its tick.
- **The rebuild runs after the planner's change is saved** (MM-24). The dinner is
  committed first; the list is then made in its own transaction. A failure building
  the list is reported, the dinner stays, and the list is left as it was last made.
  The next `currentFor()` tries again, and the plan page says so if it still cannot.
  `MealPlanner::keepGroceriesInStep()` is the one place this happens.
- **`grocery_list_changed_at` after the shopping time** is the "the plan changed after
  the shop" warning (`Plan::groceryListChangedAfterShopping()`). It compares against
  `HouseholdSettings::at(shop time, shopping date)`.

### Reading the list

| Method | What it does | Writes? |
| --- | --- | --- |
| `listFor()` | The list exactly as stored, with its ticks | No |
| `previewFor()` | What the plan asks for right now, without ticks | No |
| `isStale()` | Compares those two, ignoring ticks | No |
| `currentFor()` | `listFor()`, but rebuilds first if stale. **What a page should call** | If stale |
| `textFor()` | `currentFor()` as plain text, what `milly:groceries --text` prints. The Slack post reads `currentFor()` itself (section 7) | If stale |

A list goes stale without the plan changing whenever somebody edits a recipe's
ingredients or the kid backup foods, which is why readers use `currentFor()`.
`milly:groceries` rebuilds on the first run, on `--rebuild`, or when `isStale()`
says so.

**Ticking happens on the plan page.** `PlanGroceryItem::check()` is a conditional
`UPDATE … WHERE checked = false`, so when two phones tick one line, exactly one wins.
`Plan::tick()` / `untick()` on `/plan` (MM-8) call it.

---

## 7. The shopping-day post

`milly:post-plan` runs every minute in the scheduler (`withoutOverlapping(5)`). It posts a
shop's plan and list once, from the evening before the shop until the shop's own time, and
does nothing the rest of the time. Its timing is
`PlanPostTiming` (plain PHP, unit-tested), its text is `PlanPostMessage` (plain PHP,
unit-tested), and `PlanPost` is the one class that reads and writes: the plan, the record
and Slack.

```mermaid
flowchart TD
    tick(["scheduler: milly:post-plan, every minute"]) --> due{"PlanPostTiming::due<br/>which shops are due now?<br/>from plan_post_time the evening before,<br/>until the shop's own time"}
    due -- none --> quiet["Nothing to do"]
    due -- "each due shop, the earliest first" --> posted{"shopping_day_posts<br/>already posted?"}
    posted -- yes --> quiet
    posted -- no --> cfg{"SlackBot::assertConfigured<br/>token and channel usable?"}
    cfg -- no --> refuse1["One sentence, exit 1<br/>nothing claimed"]
    cfg -- yes --> claim{"ShoppingDayPost::claim<br/>one atomic write"}
    claim -- "lost to another run" --> refuse2["PlanAlreadyPosted<br/>posted; under way;<br/>or never confirmed: names --resend"]
    claim -- won --> plan["MealPlanner::planFor,<br/>or planWindow if there is no plan"]
    plan --> cards["NightCardBuilder for each night<br/>GroceryListBuilder::currentFor"]
    cards --> text["PlanPostMessage::compose,<br/>then fit: cut under 39,000 characters"]
    text --> send{"SlackBot::post<br/>prepare: escaped, no mentions"}
    send -- "Slack took it" --> mark["markPosted: Slack's ts,<br/>and whether the list was in it"]
    send -- "Slack said no, or never reached<br/>(DNS, refused, connect timeout)" --> give["release: the claim is given back,<br/>the next minute sends it"]
    send -- "msg_too_long" --> short["the short form, once"]
    short --> mark
    send -- "no answer after sending,<br/>or an unreadable 2xx" --> keep["the claim is kept:<br/>look in the channel, then --resend"]
    plan -. "a planning failure" .-> give
    keep -. "a person: --shopping-date= --resend,<br/>answers yes" .-> claim
```

- **The due rule.** A shop on day S is due from `plan_post_time` on S-1 until S at its own
  shopping time. A scheduler that was off in the evening posts when it is next up, even on
  the shop's morning, as long as the shop has not begun. Only today's shop and tomorrow's can
  be due, and both can be at once (consecutive shops, an early post time); each is posted on
  its own.
- **The record is what makes "once" true.** `shopping_day_posts` has one row per shop. A
  claim is a single insert, or an update of a row that was given back, so two runs cannot
  both win. The claim is taken before any planning, composing or Slack call, so a run that
  starts while another waits on Slack is refused.
- **Three outcomes for the claim.** Nothing can have reached Slack (Slack refused, a 4xx or
  5xx, the connection never made, or the plan could not be made): the claim is given back and
  the next minute's run sends it. The post may have landed (no answer after sending, or a 2xx
  nobody can read): the claim is kept. Posted: the row gets Slack's `ts` and keeps its claim.
  `SlackBot::nothingWasSent()` draws the line, from cURL's own error number first.
- **Re-sending.** A kept claim is only re-armed by a person, after looking in the channel:
  `milly:post-plan --shopping-date=YYYY-MM-DD --resend` asks first, never re-sends a confirmed
  post, and never touches a claim from the last two minutes. Every refusal of such a shop
  names that command.
- **Mentions and length.** `SlackBot::prepare()` escapes the text and neutralises `@channel`,
  `@here` and `@everyone`, so a dish name cannot ping the channel. `PlanPostMessage::fit()` cuts a
  post too long for one message at a line and points at the plan; if Slack still says
  `msg_too_long`, a short form goes out once.
- **A list that cannot be made** is reported, and the post goes out with the dinners and a
  sentence in place of the list. The stored list is not used instead, because it may be older
  than the plan (decisions, MM-9).
- **`--dry-run`** runs the same composing inside a transaction it rolls back, so it prints
  exactly what a send would, and saves and sends nothing.

## 8. The kitchen dashboard

`/dashboard` (`App\Livewire\KitchenDashboard`) is a read-only page for the tablet. It
draws everything from one value, `App\Dashboard\KitchenBoard`, read inside
`HouseholdSettings::readingOnce()` so that every setting costs one query between them,
and redraws itself with `wire:poll.30s.keep-alive`. It writes nothing.

```mermaid
flowchart TD
    poll(["wire:poll every 30 s<br/>(no state: the date is read fresh)"]) --> once["HouseholdSettings::readingOnce()<br/>1 query: every setting"]
    once --> board["KitchenBoard::read(now)"]
    board --> today["today = CalendarDate::in(now, time_zone)<br/>the kitchen's date, not UTC's"]
    board --> nights[("plan_nights, today → today + 9<br/>+ recipe.prepSteps, freezerItem<br/>4 queries")]
    nights --> cards["NightCardBuilder::for(night, Pick)<br/>the same card /plan and the Slack post use"]
    nights --> splits[("MealPlanner::splitsAcross(nights)<br/>1 query, +4 when a dinner has a pack (MM-11)")]
    splits --> cards
    splits --> tasks
    nights --> tasks["PrepReminders::tasksFrom(nights, splits)<br/>prep steps, thaws, and the frozen half<br/>of a raw split (MM-27) as AheadTasks"]
    tasks --> due["AheadOfDinner::dueOn(tasks, day)<br/>dinner_time − lead hours, on the kitchen clock"]
    board --> blocks["NextBlocks<br/>next shop, next prep block, from Settings"]
    blocks --> nextplan[("plans + its nights<br/>for the next shop: 2 queries")]
    board --> proj[("kitchen_projects joined to plan_projects<br/>on the next prep block: 1 query<br/>ProjectCadence for the ones not placed yet")]
    board --> stash[("freezer_items in the vault: 1 query<br/>FreezerItem::isRunningLow(), StashLevel")]
    cards --> view["kitchen-dashboard.blade.php<br/>layouts/kiosk.blade.php"]
    due --> view
    blocks --> view
    proj --> view
    stash --> view
```

- **At most nine queries a refresh, whatever the data** (MM-27 corrected "nine"). Settings
  (1), the nights and what hangs off them (up to 4: an eager load no night needs is
  skipped), the next shop's plan and its nights (2), projects with their place on the
  next prep block (1, MM-12), the stash (1); then MM-11's "does any dinner have a pack?"
  (1), and four more only when one does. On a real poll the database session adds its read
  and write. Whether the block's shop is planned is read off the nights already loaded.
  None of them grows with the vault, the history or the number of plans;
  `KitchenDashboardTest` counts them against a year of data.
- **The rules are plain classes**, unit-tested with no database: `AheadOfDinner` (which
  day a prep step or a thaw is due), `NextBlocks` (when the next shop and prep block
  are), and the wording on `DueAhead`. `PrepReminders` is the one door that reads the
  plan for them, and the one MM-13's prep reminder calls.
- **The kiosk layout recovers by itself.** A poll answered with an error is swallowed
  (no "page expired" box, no error modal), and the page asks for itself every 30
  seconds until the app answers, then reloads. A poll that cannot reach the app at all
  is left to the next poll. After three failed polls in a row (or that long with none
  getting through) the board shows its hidden "Last updated 9:38 am" bar (MM-27). A
  reload while the app cannot answer gets `errors/kiosk-outage.blade.php` (through
  `errors/500` and `503`, `/dashboard` only), which does the same asking and reloading on
  its own.

## 9. The daily reminders

`milly:remind` runs every minute in the scheduler (`withoutOverlapping(5)`, its own lock).
Four kinds, each sent at most once a kitchen day: **prep** (at `prep_reminder_time`), **shop**
(at the shop's time), **prep block** (at its start) and **dinner** (at
`daily_dinner_reminder_time`). `ReminderTiming` is when (plain PHP, unit-tested),
`ReminderMessage` is the words (plain PHP, unit-tested), `DailyReminders` reads what they are
about and only reads, and `ReminderSender` sends with MM-9's bot and claim.

```mermaid
flowchart TD
    tick(["scheduler: milly:remind, every minute"]) --> due{"ReminderTiming::due(now)<br/>today = the kitchen's date<br/>each kind from its time until<br/>dinner / the block's end / midnight"}
    due -- none --> quiet["Nothing to do"]
    due -- "each due slot, in time order" --> compose["DailyReminders::compose(slot, now)<br/>reads only"]
    compose --> dinner["dinner: plan_nights for the night →<br/>Pick::fromPlanNight + splitNotesFor →<br/>NightCardBuilder (as /dashboard)"]
    compose --> prep["prep: PrepReminders::dueOn(…),<br/>from the last covers_until → prep time tomorrow,<br/>dinners still to come (AheadOfDinner)"]
    compose --> shop["shop: the plan for that shopping date,<br/>NightRuns, KitchenProjects::onPlan"]
    compose --> block["prep block: plan_projects on the date<br/>as ProjectCards, KitchenProjects::stash() low lines"]
    dinner --> words["ReminderMessage, then PlanPostMessage::fit"]
    prep --> words
    shop --> words
    block --> words
    words --> sent{"reminder_posts<br/>already posted?"}
    sent -- yes --> quiet
    words -- "prep with nothing to start" --> skip["skipped: nothing claimed,<br/>a later run can still send it"]
    sent -- no --> cfg{"SlackBot::assertConfigured"}
    cfg -- no --> refuse1["One sentence, exit 1<br/>nothing claimed"]
    cfg -- yes --> claim{"ReminderPost::claimOn(kind, day)->take()<br/>PostClaim: one atomic write"}
    claim -- lost --> refuse2["already sent; under way;<br/>or never confirmed: names --resend"]
    claim -- won --> send{"SlackBot::post(text, 'the dinner reminder for …')"}
    send -- "Slack took it" --> mark["markPosted: Slack's ts,<br/>and covers_until for a prep reminder"]
    send -- "Slack said no, or never reached" --> give["release: the next minute sends it"]
    send -- "no answer after sending" --> keep["the claim is kept:<br/>look in the channel, then --resend"]
    send -- "msg_too_long" --> short["the first line and the link, once"]
    short --> mark
    preview(["milly:reminders<br/>today + 6 days"]) --> week["DailyReminders::week(now)<br/>the same compose(), for every slot"]
    week --> list["each reminder's time, text and state<br/>nothing sent, claimed or planned"]
```

- **The claim is MM-9's, generalised.** `App\Slack\PostClaim` holds the insert-or-ignore, the
  fallback update, `release()`, `releaseStale()` and `markPosted()` for a table and a key.
  `ShoppingDayPost` (key: `shopping_date`) and `ReminderPost` (key: `kind`, `day`) both use it.
- **Read only until the claim.** Composing never plans and never writes, so the preview calls
  it freely. A night with no plan gets "nothing is planned yet", not a plan.
- **The prep reminder's span** runs from where the last one sent stopped
  (`reminder_posts.covers_until`, written with the claim) to its time tomorrow, so every soak
  or thaw is in exactly one prep reminder, across a changed time or a missed day. A start
  already past when it goes out says "Overdue"; one for a dinner already eaten is left out.
- **What is due is the kitchen's date's**: no span crosses midnight, so at 7:30 pm in Toronto
  (already tomorrow in UTC) the slots are still today's.

## 10. Where each later part plugged in

Since MM-13 every part this diagram was drawn for is built, so nothing in it is dashed:
it now shows what each later ticket reads of what was already there. MM-5 (the import)
is the one ticket still open, and it writes the vault rather than reading these.

```mermaid
flowchart LR
    subgraph exists["Exists today"]
        direction TB
        mp["MealPlanner<br/>rerollNight, lockNight, unlockNight,<br/>chooseMeal, setOverride, clearOverride"]
        gb["GroceryListBuilder<br/>currentFor, textFor"]
        check["PlanGroceryItem::check()"]
        nights[("plan_nights<br/>tonight's dinner and cook")]
        offramp[("kid_off_ramp<br/>on recipes and freezer items")]
        prep[("recipe_prep_steps<br/>lead_time_hours")]
        thaw[("freezer_items<br/>thaw_lead_time_hours")]
        times[("settings<br/>plan_post_time, daily_dinner_reminder_time,<br/>prep_reminder_time, prep_block")]
        proj[("kitchen_projects<br/>every_days, last_done_on,<br/>produces_portions")]
        low["FreezerItem::isRunningLow()"]
    end

    planpage["Plan page<br/>MM-8 · built"]
    remind["DailyReminders, ReminderSender<br/>dinner, prep, shop, prep block<br/>MM-13 · built"]
    dash["Kitchen dashboard<br/>MM-14 · built"]
    rule["AheadOfDinner, PrepReminders,<br/>NextBlocks<br/>MM-14 · built"]
    done["KitchenProjects: placeOn, markDone,<br/>needsFor, onPlan, stash<br/>MM-12 · built"]
    sched(["scheduler"])
    slack(["Slack"])

    planpage --> mp
    planpage --> gb
    planpage --> check
    sched --> remind
    remind --> nights
    remind --> offramp
    remind --> rule
    remind --> times
    remind --> done
    remind --> slack
    dash --> nights
    dash --> offramp
    dash --> rule
    rule --> prep
    rule --> thaw
    done --> proj
    done --> low
```

| Ticket | What it calls or reads that already exists |
| --- | --- |
| **MM-8** plan page | Built: all six `MealPlanner` night methods, `GroceryListBuilder::currentFor()`, `PlanGroceryItem::check()`, `Plan::groceryListChangedAfterShopping()` |
| **MM-13** reminders | Built, see section 9. `NightCardBuilder` and `MealPlanner::splitNotesFor()` for tonight; `PrepReminders::fromSettings()->dueOn($today, $tomorrow)` for the prep and thaw (in `DueAhead`'s words); `NextBlocks::timeRange()`; `KitchenProjects::onPlan()` / `stash()` and `plan_projects` for the shop and the prep block; MM-9's `SlackBot` and claim (now `PostClaim`); `HouseholdSettings::readingOnce()`. `RecipePrepStep::isAheadOfTheDay()` is removed. See `decisions.md`, "What MM-13 added" |
| **MM-14** dashboard | Built: `/dashboard`, see section 8 |
| **MM-12** projects | Built. `ProjectCadence` (when a project is due), `PrepBlockPlacement` (where the block falls), `BlockPlacements` (which projects go on a plan's block), `DoneDay` (which day "done" records), `StashLevel` (the threshold) over plain values; `KitchenProjects` is the database door — `placeOn()` inside `planWindow()`'s transaction, `markDone()` on `/plan`, `needsFor()` into `GroceryBasket::needs()`. `plan_projects` stores the placements; MM-13's prep block reminder reads them for its date. See `decisions.md`, "What MM-12 added" |
| **MM-11** bulk pairing | Built. `RawSplitPairing` (the rule) and `BulkPack` (the fridge-life maths) over plain values; `NightPicker` bends its weights through `WindowMeals`; `MealPlanner::splitsFor()` / `picksFor()` work the splits out on read and hand them to `Pick::explain()` and `GroceryBasket::needs()`. See `decisions.md`, "What MM-11 added" |
