# Use cases: what's built, what's planned

What the household can already do with this app, and what is still ahead — as
diagrams, grouped by what they are trying to get done rather than by ticket. Read it
with [`AppPlan.md`](../AppPlan.md), which is where the actors and the needs come
from, and [`docs/decisions.md`](decisions.md), which is what each merged ticket
decided.

The useful part is at the bottom: [**the gaps**](#the-gaps) — what `AppPlan.md` asks
for that no ticket covers.

This page is the outside view. For the inside — which classes a request passes
through, what they read and write, and where the rules and transactions sit — see
[`how-it-works.md`](how-it-works.md).

## How to read this

Every use case carries a ticket and a state.

| Tag | What it means |
| --- | --- |
| **built** | The code does it today, from the route or the command named beside it. |
| **in flight** | A ticket is being worked now — in Doing or Needs Review — and its code is not on `main`. As MM-34 lands, that is MM-35 (recipe photos), still tagged planned until its rows change on merge. |
| **planned** | A ticket exists, in the backlog. Nothing is written. |
| **idea** | `AppPlan.md` or the parking lot in `docs/decisions.md` asks for it. No ticket. |

**Built means a person can reach it.** Several rules the picker and the grocery list
already enforce have no surface anybody can touch — the low-stash check, a prep
step's lead time — and nothing a person can press calls them. Those are tagged with
the ticket that gives them a surface, and the table says where the logic already
lives, so nobody rebuilds it. Keeping that distinction is the reason this page was
checked against the code instead of against the board.

**Built does not mean right.** When a merged path has an open fix ticket against
it, the row that sits on it says so, as **fix open: MM-nn**. Don't plan a ticket off
a `built` tag without reading the fix beside it. None is open right now: MM-21 closed
the last one.

Where a built use case has a demo note in [`docs/demos/`](demos/), it is linked.
The first is MM-20's, on the planning rows it fixed. Every ticket in the "built" column
before it merged before that convention existed, and back-filling a note from memory is
worse than no note. MM-26's own note is [`docs/demos/MM-26.md`](demos/MM-26.md).

### How this was checked

Against the working tree of this branch, not the board. The stack was booted
(`docker compose up`), migrated and seeded with `ExampleDataSeeder` — the five
sample recipes from `AppPlan.md` — and then:

- `php artisan route:list` — the 10 routes in `routes/web.php`, plus `/`, `/up` and
  the framework's own (`storage/{path}`, Livewire's endpoints): 23 in total.
- `php artisan list milly` — exactly two commands: `milly:plan` and `milly:groceries`.
- `php artisan schedule:list` — *"No scheduled tasks have been defined."*
- Both commands run, with `--seed`, `--dry-run`, `--replan`, `--rebuild` and `--text`.
- All 10 of the app's own routes opened in a browser and read — the five in the
  navigation and the five editor routes behind them.
- `php artisan test` — 783 passed.

Where a claim below rests on something being *absent*, the absence was grepped for
and is named.

## The actors and the two surfaces

`AppPlan.md` has five actors. Two cooks who are also the two planners; two kids who
are served and never touch the app; and two things that act with nobody in the room —
the scheduler and Slack. The use cases are meant to happen on a phone and on the
kitchen tablet. Today they happen in a terminal.

```mermaid
flowchart LR
    me(("Me<br/>cook · planner"))
    partner(("My partner<br/>cook · planner"))
    kids(("The kids<br/>served, never users"))
    scheduler(("The scheduler<br/>nobody touches it"))
    slack(("Slack<br/>the household group"))

    subgraph surfaces["Where a use case happens"]
        direction TB
        phone["A phone<br/>on home wifi"]
        tablet["The kitchen tablet<br/>full screen, no sign-in"]
        terminal["A terminal in the app container<br/>the only front door today"]
    end

    me --> phone
    partner --> phone
    me --> terminal
    me --> tablet
    partner --> tablet
    scheduler --> slack
    slack --> phone
    me -. "feeds them the off-ramp" .-> kids
    partner -.-> kids

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef here fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef soon fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    class me,partner,kids,scheduler,slack actor
    class terminal,tablet here
    class phone soon
```

| Actor | What they do | Where they are today |
| --- | --- | --- |
| **Me** | Cook, and the one who runs the planner | The terminal; the vault pages on a phone |
| **My partner** | Cook, equally a planner. Solo nights are the constraint the picker bends for | The vault and Settings pages on a phone |
| **The kids** | Never users. They are *served*: every recipe carries a kid off-ramp note and the backup inventory goes on every list | — |
| **The scheduler** | Runs `schedule:run` every minute in its own container, on the household's clock | Running, with **three jobs**: `milly:post-plan`, every minute, which posts the shop's plan when it is due (MM-9) and then tells the outside missed-post check (MM-10); `milly:remind`, every minute, which sends the prep, shop, prep block and dinner reminders when each is due, once (MM-13); and `milly:backup --if-due`, every fifteen minutes, which makes the day's backup and copies it off the machine (MM-10) |
| **Slack** | The shared household group both cooks read | **Posts the plan and the list the evening before each shop** (MM-9), and **the daily reminders**: what to start ahead each morning, the shop, the prep block, and tonight's dinner (MM-13). All through `App\Slack\SlackBot`, with the bot token in `.env` and the channel on `/settings` → "Slack" (MM-31) |

The phone layout is real for the pages that exist — `tests/Feature/PhoneLayoutTest.php`
pins it — and the kitchen tablet has its own page, `/dashboard` (MM-14), laid out for
1280×800 landscape and walked at that size in a browser, not yet on the real tablet.

How both surfaces are going to look was chosen with the household in MM-30: "Smart home
tiles", after Home Assistant's dashboards, with food photos, basil green, and day and
evening following the device's own dark mode. It is written down in
[`design.md`](design.md). **The theme is built (MM-34)**: every page in the tokens,
Figtree and Material Design Icons, light by day and dark when the device is in dark mode
(the dashboard too, which was dark all day), and on a phone a bottom tab bar in place of
the links that wrapped onto two lines. **Recipe photos exist (MM-35)**, shown on the
recipe's edit page, on `/plan`, on the kitchen dashboard and on the vault's rows.
**`/plan` is rearranged (MM-37)**: a card per night with the dish's photo and one row of
Lock · Change · Re-roll, and the list as a card per aisle. **So is the dashboard
(MM-36)**: today first, tonight's photo card, today's jobs as tiles, the week as a photo
strip. **And the other phone pages (MM-38)**: `/recipes` with search and filter chips,
the editors, `/kitchen`, `/kid-foods`, bulk ingredients and `/settings`, as list rows and
settings rows, with Remove moved from the rows into each editor.
[demo](demos/MM-30.md), [demo](demos/MM-34.md), [demo](demos/MM-35.md), [demo](demos/MM-37.md), [demo](demos/MM-36.md),
[demo](demos/MM-38.md)

---

## 1. The household's own rules

Everything the household might want to change is a setting, not a constant. This is
the group that makes all the others work without touching code.

```mermaid
flowchart LR
    cooks(("Me or<br/>my partner"))

    subgraph app["Settings · /settings"]
        direction TB
        names(["Name the two cooks<br/>built · MM-4"])
        week(["Set who cooks each night,<br/>and how much time<br/>built · MM-4"])
        shop(["Set the shopping days and times<br/>built · MM-4"])
        prep(["Set the weekly prep block<br/>built · MM-4"])
        times(["Set dinner, plan-post and reminder<br/>times, and the time zone<br/>built · MM-4"])
        rules(["Set the raw-split fridge life,<br/>the low-stash warning and<br/>a new freezer meal's thaw time<br/>built · MM-4, MM-25"])
        dials(["Set how often favourites come back,<br/>her time on her own, the freezer rule<br/>and how much a shared pack is preferred<br/>built · MM-22, MM-27"])
        aislesetting(["Write down the walk<br/>round the store<br/>built · MM-22"])
        slacksetting(["See whether Slack works, pick its<br/>channel, send a test post<br/>built · MM-31"])
        twoblocks(["Have two prep blocks in a week<br/>idea"])
    end

    cooks --> names
    cooks --> week
    cooks --> shop
    cooks --> prep
    cooks --> times
    cooks --> rules
    cooks --> dials
    cooks --> aislesetting
    cooks --> slacksetting
    cooks --> twoblocks

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    classDef idea fill:#f4f4f5,stroke:#71717a,color:#27272a,stroke-dasharray: 4 3
    class cooks actor
    class names,week,shop,prep,times,rules,dials,aislesetting,slacksetting built
    class twoblocks idea
```

| Use case | State | Where it lives |
| --- | --- | --- |
| Name the two cooks | built · MM-4 | `/settings` → "The cooks". Renaming reaches the plan, the posts and the dashboard through `HouseholdSettings::cookLabel()` |
| Who cooks each night, and how long | built · MM-4 | `/settings` → "The week", seven rows in `cook_schedule_nights` |
| The shopping days and times | built · MM-4 | `/settings` → "Shopping days". 1–7 trips; comes back in weekday order (MM-16) — the page showed `Wednesday 5:30 pm · Sunday 10:00 am` |
| The weekly prep block | built · MM-4 | `/settings` → "The prep block", a weekday and a start/end |
| Dinner time, plan-post time, daily reminder time, prep reminder time, time zone | built · MM-4, MM-13 | `/settings` → "When things happen". The plan-post time is read by the shopping-day post (MM-9); the dinner time by the dashboard (MM-14) and the reminders; the daily reminder and prep reminder times (`prep_reminder_time`, 8:00 am, added in MM-13) by `milly:remind` on every run |
| Raw-split fridge life, low freezer stash warning, a new freezer meal's thaw time | built · MM-4, MM-25 | `/settings` → "Planning rules". The fridge life's 1–14 days is one range, `BulkPack::SHORTEST/LONGEST_FRIDGE_LIFE_DAYS`, which the bulk-ingredient editor and the pairing read too (MM-25). "Thaw time for a new freezer meal (hours)", 24 to start, 0–168, only pre-fills a new row on `/kitchen`: each freezer meal keeps its own (MM-25). [demo](demos/MM-25.md) |
| Variety lookback, partner's solo cap, freezer-on-solo-or-chaos-nights | built · MM-22 | `/settings` → "How dinners are picked", with a "Right now:" line in words. A lookback of 0 means "don't care how recently we had it"; 0–90 days. Read by `PlanningRules::fromSettings()`. Demo: [`docs/demos/MM-22.md`](demos/MM-22.md) |
| How strongly a dinner that shares a bulk pack is preferred | built · MM-27 | `/settings` → "How dinners are picked" → "Prefer dinners that share a bulk pack (times as likely)", 10 to start (MM-11's constant), 1–50; 1 means no preference. A second half past the fridge life is left out whatever it says. `raw_split_preference`, read by `PlanningRules`. Walked: at 1 a split on 15 of 40 dry-run seeds, at 10 on 21. [demo](demos/MM-27.md) |
| How many unhealthy dinners in a row are fine | built · MM-48 | `/settings` → "Planning rules" → "Unhealthy dinners in a row", 1 to start, 0–7; 0 turns the rule off. `unhealthy_dinners_in_a_row`, read by `PlanningRules`. [demo](demos/MM-48.md) |
| The order of the aisles | built · MM-22, MM-27 | `/settings` → "Your walk round the store": rows with Up, Down and Remove, and the sections the recipes and kitchen projects already use offered as buttons (not a retired recipe's, MM-27). "Check you have" is refused: it is always last (MM-27). Read by `GrocerySectionOrder`. Demo: [`docs/demos/MM-22.md`](demos/MM-22.md) |
| See whether Slack works, change its channel, send a test post | built · MM-31 | `/settings` → "Slack": "Connected as … to the … workspace", or "Token rejected" / "Slack unreachable" / the `.env` line to add, checked after the page draws and from "Check connection" (`SlackBot::check()`, `auth.test`); whether the bot is in the channel when Slack will say. The channel is the `slack_channel` setting, starting from `SLACK_BOT_USER_DEFAULT_CHANNEL`, and the plan post and reminders read it. "Send a test post" goes through `SlackBot`. The token stays in `.env` and is never shown. Walked with no token and a rejected one; a real post is the household's. [demo](demos/MM-31.md) |
| Two prep blocks in one week | idea | `docs/decisions.md` (MM-4) says the setting has to become a list "in its own ticket". No ticket exists |

---

## 2. Keeping the vault and the inventories

Everything `AppPlan.md`'s "What information does the system need to track?" lists can
be added, changed and removed in the app. This is the most finished group.

```mermaid
flowchart LR
    cooks(("Me or<br/>my partner"))

    subgraph app["Recipes · Kid foods"]
        direction TB
        see(["See the vault<br/>built · MM-15"])
        edit(["Add or edit a recipe: who can cook it,<br/>effort, kid off-ramp, ingredients, prep<br/>built · MM-15"])
        packs(["Keep the bulk packs<br/>and their fridge life<br/>built · MM-15"])
        mark(["Mark an ingredient as a bulk pack<br/>while writing the recipe<br/>built · MM-28"])
        retire(["Retire a recipe, or bring it back<br/>built · MM-15"])
        delete(["Delete one nothing points at<br/>built · MM-15"])
        kidfoods(["Keep the kid backup inventory<br/>built · MM-15"])
        import(["Upload a recipe file<br/>built · MM-29"])
        links(["Turn a recipe page or video<br/>into a recipe file<br/>built · MM-32"])
        photo(["Give a recipe a photo of the dish<br/>built · MM-35"])
        glance(["Read a recipe at a glance<br/>built · MM-41"])
        howto(["Keep how to cook it,<br/>even as a reminder<br/>built · MM-50"])
        find(["Find a recipe by searching<br/>or filtering the vault<br/>built · MM-38"])
        rate(["Rate a recipe healthy,<br/>medium or unhealthy<br/>built · MM-46"])
        agentrate(["Have a new recipe<br/>arrive already rated<br/>built · MM-47"])
    end

    cooks --> see
    cooks --> edit
    cooks --> packs
    cooks --> mark
    cooks --> retire
    cooks --> delete
    cooks --> kidfoods
    cooks --> import
    cooks --> links
    cooks --> photo
    cooks --> find
    cooks --> glance
    cooks --> howto
    cooks --> rate
    cooks --> agentrate

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef flight fill:#fef9c3,stroke:#a16207,color:#713f12
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    classDef idea fill:#f4f4f5,stroke:#71717a,color:#27272a,stroke-dasharray: 4 3
    class cooks actor
    class see,edit,packs,mark,retire,delete,kidfoods,import,photo,links,find,glance,rate,howto,agentrate built
```

| Use case | State | Where it lives |
| --- | --- | --- |
| See every recipe, and what each one is missing | built · MM-15, MM-42 ([demo](demos/MM-42.md)) | `/recipes`. Opened: the five seeded recipes, each with its photo or initials, its rating, the time over who can cook it, and an icon for prep and for bulk packs. "To check" stands out. A missing kid off-ramp is on the recipe's card, not on its row |
| Read a recipe at a glance | built · MM-41 ([demo](demos/MM-41.md)) | `/recipes/{recipe}`: tap a row on `/recipes`, or a dish on `/plan`, and its last link leads back to the one you came from (MM-42). The photo, who can cook it, the time, what happens in order (start ahead, cook, the kids), then "To buy" and "Check you have" as two cards that fold, a list longer than 8 split by store section, and where it is from. Nothing to fill in. Says when a recipe is waiting to be checked or out of the vault |
| Keep how to cook it with the recipe, even as a reminder | built · MM-50 ([demo](demos/MM-50.md)) | `/recipes/new` and `/recipes/{recipe}/edit` → "The recipe" → "How to cook it": a line per step. On the card, under "Cook": two or more are numbered and folded ("4 steps"), one line is a plain reminder, none adds nothing. A recipe file carries them as `"cook_steps"`, and one without them leaves the recipe's own alone. The recipe agent writes them, or one line when the source has no method. Never a Slack reminder: that is prep steps |
| Add or edit a recipe | built · MM-15, MM-41 | `/recipes/new`, and Edit on a recipe's card (`/recipes/{recipe}/edit`), which a save comes back to. Opened: name, who can cook it, effort tier, how healthy it is (MM-46), kid off-ramp, where it is from (MM-29), the ingredient rows (amount, unit, store section, pantry basic, bulk pack since MM-28), the other bulk packs' checkboxes, the prep steps with hours ahead, and how to cook it (MM-50). One transaction per save. A recipe with no ingredients is refused (MM-5, the household's call); a cupboard-only meal ticks them as pantry basics |
| Keep the bulk packs | built · MM-15 | `/recipes/bulk-ingredients`. Opened: `Ground beef` at 2 days, `Tortillas` blank — blank means the Settings default. 1–14 days, the same range as the Settings default, from one place (MM-25) |
| Mark an ingredient as a bulk pack while writing a recipe | built · MM-28 ([demo](demos/MM-28.md)) | `/recipes/{recipe}/edit` → each ingredient row's "Bulk pack" box: makes the pack named like the row, or reuses the one already kept (case and accents ignored), with its fridge life on the row (blank is the Settings default). Unticking the last row of that name takes the pack off the recipe; the pack stays. Packs no row is named like are ticked under "Other bulk packs it splits", and a pack is only ever in one of the two places. A recipe file marks a row with `"bulk_pack": true` (still `milly-recipe/1`). Walked: Beef Bulgogi and White Boy Tacos marked on "Ground beef" from no packs, one pack between them, and `milly:plan --dry-run --seed=4` paired them. Renaming a pack does not rename the rows named like it (MM-33) |
| Retire a recipe so the picker stops drawing it, or bring it back | built · MM-15, MM-38 | The recipe's editor → "Remove it" (MM-38: no longer on the vault's rows); "Bring back" on its row under "Out of the vault". `recipes.retired_at`, not a delete: `meal_history` and any plan night pointing at it stay true |
| Delete a recipe for good | built · MM-15, MM-38 | In the recipe's editor (MM-38), offered only when no history and no plan night point at it, re-checked inside the transaction |
| Keep the kid off-ramp inventory | built · MM-15 | `/kid-foods`. Opened: the five seeded backups, each with the amount and the unit it is bought in. A name on the list twice, accents and case aside, is refused on the form (MM-25) |
| Load the household's own recipes from a file | built · MM-29 ([demo](demos/MM-29.md)) | `/recipes` → "Upload a recipe file": one `milly-recipe/1` JSON file ([spec](recipe-file-format.md), [schema](recipe-file.schema.json), also at `/recipes/file-format`). Saved in one transaction, or refused with every problem named by its field (`ingredients[3].unit (Lime): "handful" is not a unit…`). A name already in the vault asks: replace it in place, or save under another name. Fields the file leaves to the household, and guessed amounts, open in the editor marked, and the picker skips the recipe until it is saved there. Packs and store sections match existing ones ignoring case. Never deletes. One file at a time. Kid foods, kitchen projects and the freezer stash are typed in on their own pages (MM-15) |
| Give a recipe a photo of the dish | built · MM-35 ([demo](demos/MM-35.md)) | `/recipes/{recipe}/edit` and `/recipes/new` → "Photo": take or choose one on a phone, or paste a link to a picture or to a recipe page (its `og:image`), downloaded once on save. Resized to `<key>-large.jpg` (1600 px) and `<key>-small.jpg` (320 px square) in `storage/app/photos`, served from `/photos/…`; replace and remove on save. JPEG, PNG, WebP or GIF up to 20 MB, refused in a sentence otherwise. In the nightly backup as `milly-….photos.tar`, put back by `make restore`, proved by `make restore-check`. No photo is the dinner `x-icon-dot` with a fork and knife (`x-recipe-photo`, in `design.md`'s components, for MM-36 to MM-38 to use). Walked at 390 px with headless Chrome, not yet with a real phone's camera. The editor, `/plan`'s night cards (MM-37) and the vault's rows (MM-38; a row without one shows the dish's initials, MM-42) show them; the dashboard (MM-36) is next |
| Find a recipe by searching or filtering the vault | built · MM-38 ([demo](demos/MM-38.md)) | `/recipes`: a search field (every word typed, in the name or a bulk pack's name, case and accents aside) and filter chips — "Me can cook" / "Partner can cook" under the household's names (a recipe for both counts for either), "15 min", "Splits a bulk pack" — narrowing the vault together, with "All N" to clear them and "Showing 2 of 5." while any is on. Kept in the address, so Back from a recipe returns to the same list. Rules in `App\Vault\VaultFilter` (unit-tested). Only the in-vault list is filtered |
| Import a recipe from a link or a YouTube video | built · MM-32 ([demo](demos/MM-32.md)) | The household's own Claude, with the recipe agent skill in [`tools/recipe-agent/`](../tools/recipe-agent/) installed: a web page, a YouTube link (description and transcript, fetched with `yt-dlp`; a written recipe the description links to is read too), pasted text or a recipe-card photo becomes one `milly-recipe/1` file per dinner, checked by the skill's `check_recipe.py` before it is handed over, then uploaded on `/recipes`. Guessed amounts are marked, the cook and the kid off-ramp are always left to the household, the effort tier too when the times are unclear, and ingredient names come from a shared list (`reference/ingredient-names.md`) so the grocery list adds them up. A bulk pack only when it is one the household keeps (`bulk-packs.md`). The app never calls it; `RecipeAgentContractTest` keeps its schema, rules and checker in step with the app. Without the skill, the same rules pasted into a Claude project ([`recipe-file-format.md`](recipe-file-format.md)) |
| Rate a recipe healthy, medium or unhealthy | built · MM-46 ([demo](demos/MM-46.md)) | `/recipes/new` and `/recipes/{recipe}/edit` → "How healthy": healthy, medium, unhealthy, or back to not rated yet. Shown in words as the last chip on the recipe's card and on its row on `/recipes`. A recipe nobody has rated says "Not rated yet" and is stored as nothing (`recipes.healthiness` null). Replacing a recipe from a file keeps a rating it has (MM-47). The planner uses it to keep unhealthy dinners apart (MM-48). Decided in MM-43, [`kickoff/portions.md`](kickoff/portions.md) |
| Have a new recipe arrive already rated | built · MM-47 ([demo](demos/MM-47.md)) | The recipe agent rates every dish it writes, from a page, a video, pasted text or a photo, by the guide in its `reference/rules.md`, and says why. The file carries it as an optional `"healthiness"`, and the upload on `/recipes` saves it. It never puts the recipe on hold. A recipe that already has a rating keeps it when a file replaces it, and one with none takes the file's. A file without a rating still uploads: "Not rated yet". Not yet tried in the household's own Claude |

---

## 3. Planning a shopping window

The picker works, and every rule in it is unit-tested. Since MM-8, the household
*changing its mind* has a surface too: "until you shop, you can re-roll, lock or swap
any night" happens on `/plan`.

```mermaid
flowchart LR
    me(("Me"))
    cooks(("Me or<br/>my partner"))

    subgraph app["milly:plan · the Plan page"]
        direction TB
        plan(["Plan the next window's dinners<br/>built · MM-6"])
        why(["See why a night came out empty<br/>built · MM-6"])
        preview(["Try a roll without saving it<br/>built · MM-6"])
        review(["Review the window on a phone<br/>built · MM-8"])
        reroll(["Re-roll a night, lock one,<br/>or hand-pick the meal<br/>built · MM-8"])
        override(["Say one date is different:<br/>eating out, travel, leftovers<br/>built · MM-8"])
        pair(["Pair two meals that split a bulk pack<br/>built · MM-11"])
        refuse(["Be told why a hand-pick is refused<br/>built · MM-19"])
        healthy(["Not get unhealthy dinners<br/>night after night<br/>built · MM-48"])
        warn(["Be warned when unhealthy dinners<br/>land in a row<br/>built · MM-49"])
    end

    me --> plan
    me --> why
    me --> preview
    cooks --> review
    cooks --> reroll
    cooks --> override
    cooks --> pair
    cooks --> refuse
    cooks --> healthy
    cooks --> warn

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef flight fill:#fef9c3,stroke:#a16207,color:#713f12
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    class me,cooks actor
    class plan,why,preview,review,reroll,override,refuse,pair,healthy,warn built
```

| Use case | State | Where it lives |
| --- | --- | --- |
| Plan the next window's dinners | built · MM-6 | `php artisan milly:plan`. Ran it: *"Shopping Sun 29 Nov — 3 nights: Mon 30 Nov to Wed 2 Dec"*, a cook, the time the picker allowed and a dinner on each night. Refuses a `--shopping-date` not written `YYYY-MM-DD` (MM-20) |
| Match the night's cook and time, and favour what hasn't been cooked lately | built · MM-6 | `app/Planning/` — `NightPicker`, `WindowPicker`, `MealPool`. The variety half weights by days since last cooked, read from `meal_history`, which `planWindow()` fills in as nights pass (group 5) |
| Narrow a solo night to her quick meals or the freezer | built · MM-6, MM-20 | The cap is `PlanningRules::timeAvailableOn()`, called from `NightPicker`; the pick carries the result (`Pick::$timeAvailable`). A 60-minute Saturday she is on her own for prints as *"15-min chaos (capped from 60-min+ project)"* in `milly:plan` and on `/plan` — [demo](demos/MM-20.md) |
| See why a night came out empty | built · MM-6, MM-20 | `milly:plan`'s Note column, from the stored `plan_nights.pick_reason` worded by `Pick::explain()`. Ran it: *"Nothing fits a 30-min workhorse night with Together cooking: 1 need more than 30 min; 4 are already spoken for this window…"*. The household's own reason for a one-off change prints on its own line beside the planner's, never instead of it (MM-20, [demo](demos/MM-20.md)) |
| Try a roll without saving, or with a fixed seed | built · MM-6 | `milly:plan --dry-run`, `--seed=42`, `--replan`. Ran all three |
| Review the window — nights, cooks, time, dinners, off-ramps — on a phone | built · MM-8, MM-20, MM-37 | `/plan` (`app/Livewire/Plan.php`, `app/Review/NightCard.php`). Covered by `tests/Feature/PlanPageTest.php`; walked in a browser by the MM-8 and MM-20 sessions, not yet on two real phones. Shows the time the picker allowed, and the planner's note and the household's reason as two lines, a night off's reason once (MM-20). In the new look since MM-37: the shops as a segmented control, a badge row (the shop, how much is left to buy, the prep block's projects), and a card per night with the dish's photo, the cook and the time as chips, the raw split and anything to start ahead on tinted lines, and one row of Lock · Change · Re-roll. Walked at 390 px, day and evening, in headless Chrome. [demo](demos/MM-37.md) |
| See on each night what it needs started ahead | built · MM-37 | `/plan`, on the night's card: a recipe's prep step with a lead time, on a tinted line with the day, "Marinate the beef — Start by 4:00 pm on Mon 14 Dec", or "Overdue: it should have started by …" once that has gone by. The same tasks and rule as the dashboard and Slack (`PrepReminders::tasksFrom()`, `AheadOfDinner`), worded by `App\Reminders\PrepLines`. Not a freezer meal's thaw yet: that is on the dashboard and in the prep reminder only. [demo](demos/MM-37.md) |
| Re-roll a night, lock one, hand-pick a meal | built · MM-8 | `/plan`, each night's Change panel: `Plan::reroll()`, `lock()`, `unlock()`, `choose()` calling the `MealPlanner` night methods. Choosing by hand locks the night. Covered by `tests/Feature/PlanChangesTest.php` |
| Say one date is different: eating out, travel, leftovers | built · MM-8 | `/plan`, Change panel: `Plan::overrideNight()`, `nightOff()`, `backToTheWeek()` over `MealPlanner::setOverride()` / `clearOverride()`. Covered by `tests/Feature/PlanChangesTest.php` |
| Buy one bulk pack for two meals, with the split note and the fridge-life check | built · MM-11 | The draw prefers a dinner that splits a pack with one already on the window, inside the pack's fridge life counted from the shop (`raw_split_preference`, a setting since MM-27, `RawSplitPairing`), and never draws a second half past it while another recipe fits — a retired dinner kept by a lock included (MM-27). When even the first dinner is past it, or the second is the night after the last raw day, the note says to freeze on the shopping day, and the thaw is the evening before the second (MM-27). The note names that day whatever day it is read. Known limit: a pair formed by a change made after that day (a late hand-pick, re-roll or lock, or a neighbouring night re-pairing the pack) still says to freeze then; check the fridge (`docs/decisions.md`, "What MM-27 added"). Ran `milly:plan --dry-run --seed=4`: *"Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 8 Dec."* on Monday's bulgogi. A hand-pick, lock or re-paired neighbouring night past the fridge life is kept, and the first night says to freeze the second half. Same note on `/plan`, the dashboard and the Slack post. [demo](demos/MM-11.md) |
| Be refused a hand-pick in words, not a 500 | built · MM-19 | `App\Planning\HandPick` (the rules and their sentences), `MealPlanner::handPickChoicesFor()` (asked before the tap), `chooseMeal()` (the check that counts). The Choose list on `/plan` leaves out a meal that would be refused, and says "There are no portions of Frozen minestrone left in the freezer, so it can't go on Tue 13 Jan." when it is refused anyway. [demo](demos/MM-19.md), `docs/decisions.md` "What MM-19 added" |
| Put the same meal on two nights of one window by hand | built · MM-19 | A hand-pick may repeat a meal (the draw still never does). The Choose list marks the repeat: "Chili — 30-min workhorse (already on Mon 12 Jan)". `tests/Feature/Planning/HandPickChoosingTest.php` |
| The plan the picker made is the one night per date, across every plan | built · MM-6 | `planWindow()` claims nights from an older plan; `tests/Feature/Planning/OneDinnerPerNightTest.php` |
| Not get unhealthy dinners night after night | built · MM-48 ([demo](demos/MM-48.md)) | Every draw: a window, a re-roll, or a night drawn again after a change. An unhealthy recipe is left out when it would make more in a row than `unhealthy_dinners_in_a_row` allows (1 to start), as long as anything else fits, a freezer meal included. It looks at the nights before and after, across the shopping day. If only unhealthy dinners fit, one is planned anyway. Locked and hand-picked dinners stay and count. Counted by `App\Planning\UnhealthyNights`. This is what "portion control" became in MM-43, [`kickoff/portions.md`](kickoff/portions.md) |
| Be warned when unhealthy dinners land in a row | built · MM-49 ([demo](demos/MM-49.md)) | `/plan`, on each coming night past the limit in Settings: "Second unhealthy dinner in a row, after Quick Pasta on Mon 7 Dec." The same for a pick by hand and for a night where nothing else fitted, and across the shopping day. Worked out on every read (`MealPlanner::unhealthyRowWarnings()`), so it goes when either night changes. The Choose list marks the meals that would go over: "Pupusas — 15-min chaos (makes 2 unhealthy in a row)". Never a refusal. At 0 there is neither. Not on the kitchen dashboard or in Slack |
| Have the shopping, the plates and the leftovers sized for the household | idea | Parking lot (MM-43). No recipe says how many it feeds, so the list buys each recipe as written |

---

## 4. Shopping and the fridge check

The list is built and merged, and it can be ticked off at the fridge. A dinner change
does not depend on the list any more: the planner saves the dinner first and makes the
list after it, so a failure computing a shopping line leaves the dinner as it was chosen
(MM-24).

```mermaid
flowchart LR
    me(("Me"))
    cooks(("Me or<br/>my partner"))

    subgraph app["milly:groceries · the Plan page"]
        direction TB
        list(["See the window's combined list,<br/>by aisle<br/>built · MM-7"])
        merge(["Have amounts added up across meals<br/>built · MM-7"])
        kid(["Get the kid backups on every list<br/>built · MM-7"])
        basics(["Keep pantry basics in a<br/>short 'check you have' section<br/>built · MM-7"])
        warn(["Be warned the list moved<br/>after the shop<br/>built · MM-7"])
        tick(["Cross items off at the fridge,<br/>both phones seeing one tick<br/>built · MM-8"])
        split(["Read the raw-split note on a line<br/>built · MM-11"])
        proj(["Buy for a kitchen project that is due<br/>built · MM-12"])
        aisles(["Walk the store in<br/>the household's own order<br/>built · MM-22"])
    end

    me --> list
    me --> merge
    me --> kid
    me --> basics
    me --> warn
    cooks --> tick
    cooks --> split
    cooks --> proj
    cooks --> aisles

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef flight fill:#fef9c3,stroke:#a16207,color:#713f12
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    class me,cooks actor
    class list,merge,kid,basics,warn,tick,aisles,split,proj built
```

| Use case | State | Where it lives |
| --- | --- | --- |
| See the whole window's list, grouped by aisle | built · MM-7 | `php artisan milly:groceries`. Ran it: 21 lines over Dairy, Dry goods, Kid backup, Meat, Produce and "Check you have" |
| Have two meals' amounts added up | built · MM-7 | Ran it: `Ground beef — 2 lb (Beef Bulgogi, White Boy Tacos)` from two 1 lb needs. `1 lb` and `500 g` deliberately stay two lines |
| Get the kid backup foods on every list | built · MM-7 | Ran it: the `Kid backup` section, all five, whatever is cooking |
| Keep pantry basics out of the shopping | built · MM-7 | Ran it: `Check you have  (look, don't buy)` — eight lines |
| See which dinners want a line | built · MM-7 | Ran it: the `(Beef Bulgogi, White Boy Tacos)` suffix, stored in `plan_grocery_items.meals` |
| Get the same list as plain text, ready to post | built · MM-7, MM-20 | `milly:groceries --text`. Ran it: dinners, then the sections, with the after-the-shop warning under the heading when the list moved, and the nights the plan actually holds (MM-20). The Slack post (MM-9) carries the same list and warning, with each dinner's kid off-ramp added |
| Be warned the list changed after the shop | built · MM-7, MM-20 | `Plan::groceryListChangedAfterShopping()`, printed as a warning in the command's footer, on `/plan`, and in `--text` (MM-20) |
| Cross an item off at the fridge, both phones seeing one tick | built · MM-8 | `/plan`, the list under the nights: `Plan::tick()` / `untick()` over `PlanGroceryItem::check()`, the page polling so a second phone catches up. The tick itself never calls the planner or rebuilds the list, so MM-24's defect (a failed list undoing a dinner) cannot reach it. The page each tick re-draws does read the list: a list that cannot be made shows as a sentence there, not a 500 (MM-24). Two-tab ticking checked in a real browser by the MM-8 session; not yet on two phones |
| One line survives a re-roll with its tick | built · MM-7, MM-23 | `GroceryListBuilder::rebuild()` reconciles line by line; `unique (plan_id, merge_key)` stops two rebuilds storing one line twice |
| The list is kept in step when a dinner changes | built · MM-7, MM-24 | `MealPlanner` makes the list again after the dinner is saved, so no caller has to remember, and a list that cannot be made cannot take the dinner change with it. A list that cannot be made is said so on the page. Demo: [`docs/demos/MM-24.md`](demos/MM-24.md) |
| Read which dinner each half of a split pack is for | built · MM-11 | Ran `milly:groceries`: `Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)`, and `(Beef Bulgogi Mon, White Boy Tacos Wed from frozen)` after a hand-pick past the fridge life. It is the line's own `meals`, extended (`GroceryBasket::needs()`), so `/plan`, `--text` and the Slack post all show it. Halves in different units stay two lines and name each other: `(Beef Bulgogi Mon, one pack with White Boy Tacos Tue)` (MM-27). "Use half, put the rest back raw" is on the first dinner, not the line. [demo](demos/MM-11.md) |
| Buy the ingredients for a project that is due | built · MM-12 | Ran `milly:groceries` after `make fresh` and `milly:plan`: `Carrots — 500 g (Mon prep: Big batch minestrone)`, `Lemon — 1 count (Mon prep: Fresh hummus)` and the rest, on the list of the shop whose nights include the prep block (Sunday's, with the defaults). They merge with the dinners' by MM-7's key, stay on the list once the project is done, and reach `/plan`, `--text` and the Slack post with no change of their own. `KitchenProjects::needsFor()` over `plan_projects`. [demo](demos/MM-12.md) |
| Walk the store in the household's own aisle order | built · MM-22 | Set on `/settings` → "Your walk round the store"; `GrocerySectionOrder` honours it on every read, so the list already out is re-sorted with its ticks kept. Empty, the default, means A to Z; a section left off still appears, after the walk. Demo: [`docs/demos/MM-22.md`](demos/MM-22.md) |

---

## 5. The handoff on the night

This is the group the app was built for — "by 5:00 PM there isn't enough in the
fridge". Since MM-14 the kitchen tablet shows it: tonight's dinner, the cook, the kid
off-ramp, and what has to be soaked or thawed today and tomorrow. Since MM-13 Slack
pushes it too: the prep to start each morning, and tonight's dinner each afternoon.

```mermaid
flowchart LR
    cooks(("Me or<br/>my partner"))
    partner(("My partner<br/>cooking solo"))
    kids(("The kids"))
    sched(("The scheduler"))

    subgraph app["Tonight"]
        direction TB
        tonight(["Know what is for dinner tonight<br/>and who is cooking<br/>built · MM-14, MM-13"])
        offramp(["Read tonight's kid off-ramp<br/>built · MM-14, MM-13"])
        prepnow(["See what to prep or thaw<br/>today and tomorrow<br/>built · MM-14"])
        freezer(["Pull the freezer portion the<br/>plan reserved for a solo night<br/>built · MM-6"])
        thaw(["Be told the night before to thaw it<br/>built · MM-13"])
        cooked(["Have the dinner recorded once<br/>the night has gone by<br/>built · MM-6"])
        ateout(["Confirm it: 'we cooked it', 'we ate out'<br/>idea"])
        glance(["See tonight and today's jobs at a glance,<br/>with a photo, light by day, dark at night<br/>built · MM-36"])
    end

    cooks --> tonight
    cooks --> offramp
    cooks --> prepnow
    partner --> freezer
    sched --> thaw
    cooks --> cooked
    cooks --> ateout
    cooks --> glance
    offramp -. "served" .-> kids

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    classDef idea fill:#f4f4f5,stroke:#71717a,color:#27272a,stroke-dasharray: 4 3
    class cooks,partner,kids,sched actor
    class freezer,cooked,tonight,offramp,prepnow,thaw built
    class glance planned
    class ateout idea
```

| Use case | State | Where it lives |
| --- | --- | --- |
| Know tonight's dinner and who is cooking | built · MM-14, MM-13 | `/dashboard`, the kitchen tablet: "Tonight · 6:00 pm", the dinner in 48 px letters under its photo (MM-36), the cook ("Milly", in her colour) and the time ("15-min chaos (capped from 60-min+ project)") as two tiles, from the same `NightCard` as `/plan` and the Slack post. Moves to the next night at midnight in the kitchen with nobody touching it (`KitchenDashboardTest`). A retired dinner kept by a lock reads "Out of the vault"; when the app cannot be reached for three polls, a "Last updated 9:38 am" bar says the board may be out of date, and a reload during an outage waits and comes back by itself (MM-27, [demo](demos/MM-27.md)). **In Slack** at `daily_dinner_reminder_time` (3:00 pm) until dinner: "Tonight, Mon 12 Jan: Beef Bulgogi / Cooking: Adrian · 30-min workhorse / Kids: …", from the same card. [demo](demos/MM-14.md), [demo](demos/MM-13.md) |
| See tonight's dinner and today's jobs at a glance from across the kitchen, with a photo of the dish, light by day and dark in the evening | built · MM-36 | `/dashboard` as MM-30 chose it ([design](design.md#the-kitchen-dashboard)): badges on top ("Shop in 19 min" on the day, "Prep block Mon 8 pm", "Freezer 5 · 1 low"); tonight's photo card (`x-recipe-photo`, or the night's icon) with the cook, the time, the raw split and the kids' line; Today then Tomorrow as one tile per job in time order (`App\Dashboard\Job`), today's shop the strong blue tile until it has gone by, a quiet day one calm tile, "and N more"; This week as a strip of photo circles with the next shop's tile. Light by day, dark by the tablet's switch (MM-34). Walked at 1280×800 in both themes in eight cases, not yet on the real tablet. [demo](demos/MM-36.md) |
| Read tonight's kid off-ramp | built · MM-8, MM-9, MM-14, MM-13 | On tonight's card on `/dashboard` ("Kids: …"), on every night of `/plan`, in the shopping-day post, and in the daily dinner reminder in Slack (MM-13) |
| See what to prep or thaw today and tomorrow | built · MM-14, MM-36 | `/dashboard` → "Today" / "Tomorrow", a tile each in time order with the shop and the prep block (MM-36): "Soak the beans — Start by 6:00 pm · for Chili tomorrow", "Move Frozen minestrone from the freezer to the fridge", and the frozen half of a raw split, "Ground beef: move the frozen half from the freezer to the fridge" (MM-27). A start gone by is in the soft ink and reads "Overdue: it should have started by 4:00 pm" (MM-27). The rule is `App\Reminders\AheadOfDinner` (dinner time less the lead time, on the kitchen clock; across a clock change the earlier of real hours and the clock counted back, MM-13), read through `PrepReminders`, which the Slack prep reminder posts too (MM-13). [demo](demos/MM-14.md) |
| Have a solo night come out as a quick meal or a freezer portion | built · MM-6, MM-18 | `NightPicker` with `partner_solo_effort_cap`; the stash is open on her solo nights whatever the cap (MM-18); the portion is held on `plan_nights.holds_freezer_portion` and handed back on a re-roll |
| Be told the night before to thaw it | built · MM-13 | The Slack prep reminder at `prep_reminder_time` (8:00 am) on the day the thaw starts: "Move Frozen minestrone from the freezer to the fridge — Start by 6:00 pm today · for dinner tomorrow", from `freezer_items.thaw_lead_time_hours` through `PrepReminders`, as `/dashboard` shows it (MM-14). On the autumn clock change it still says 6:00 pm, by the previous dinner. A new freezer meal's thaw time starts at the Settings value, 24 hours to begin with (MM-25). The frozen half of a raw split is in the same prep reminder, the day before (MM-27; it used to be only in that night's dinner reminder). [demo](demos/MM-13.md) |
| Have the dinner recorded, once the night has gone by | built · MM-6, MM-21 | `MealPlanner::recordPastNightsAsCooked()`, run first inside `planWindow()`'s transaction (MM-21), so every plan catches history up and a plan that fails leaves none. Three queries however long the household has used the app: the kitchen's time zone, one question for the past recipe nights with no history row, and one `INSERT IGNORE`. Idempotent. Freezer nights and nights off are deliberately not recorded. A night counts from midnight on the kitchen clock. **It rides on making a plan, not on the scheduler**: the plan page, `milly:plan`, or MM-9's post making a missing plan. History lags by up to one window between plans, and MM-13 owns nothing here. Demo: [`docs/demos/MM-21.md`](demos/MM-21.md) |
| Confirm it — "we cooked it", "we ate out" | idea | See [the gaps](#the-gaps). A planned night that has gone by **counts as** cooked; nothing confirms it. MM-9 rules chat buttons out of its own scope |
| "Did the kids eat it?", to improve the off-ramps | idea | Parking lot |

---

## 6. The nudges

Nobody should have to open the app to find out what is happening, and since MM-13
nobody does: the plan and the list go out the evening before each shop (MM-9), and the
reminders every day (MM-13). `artisan schedule:list` shows `milly:post-plan` and
`milly:remind`, each every minute, and `milly:backup --if-due`.

One thing that looks like it should be waiting here is not: the meal-history catch-up
runs inside every plan (group 5, MM-21), including the one MM-9's post makes when a
shop has none, so it needs no job of its own.

```mermaid
flowchart LR
    sched(("The scheduler"))
    slack(("Slack"))
    cooks(("Me or<br/>my partner"))

    subgraph app["Scheduled"]
        direction TB
        post(["Post the plan and the list the<br/>evening before each shop<br/>built · MM-9"])
        daily(["Post tonight's dinner, the cook<br/>and the kid off-ramp<br/>built · MM-13"])
        upstream(["Nudge the upstream prep:<br/>soak the beans tonight<br/>built · MM-13"])
        blocks(["Remind us of the shopping and<br/>prep blocks, and what is due<br/>built · MM-13"])
        low(["Tell us in Slack the freezer stash is low<br/>built · MM-13, on the prep block reminder"])
        missed(["Alert us when a post never went out<br/>built · MM-10"])
    end

    sched --> post
    sched --> daily
    sched --> upstream
    sched --> blocks
    sched --> low
    sched --> missed
    post --> slack
    daily --> slack
    upstream --> slack
    blocks --> slack
    low --> slack
    slack --> cooks

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    class sched,slack,cooks actor
    class post,missed,daily,upstream,blocks,low built
```

| Use case | State | Where it lives |
| --- | --- | --- |
| The plan and the grocery list, posted the evening before each shop | built · MM-9 | `milly:post-plan`, run every minute by the scheduler. It posts the shop's window from `plan_post_time` (7:00 pm) the evening before until the shop's own time, once per shop, with each night's dinner, cook and kid off-ramp, the list, and a link to `/plan` that opens on home wifi, or on the tailnet when `APP_URL` is a Tailscale address (decided after MM-10). `milly:post-plan --dry-run` prints it without sending; `--shopping-date=… --resend` sends again a post Slack never confirmed, after asking. [demo](demos/MM-9.md), `docs/decisions.md` "What MM-9 added" |
| Tonight's dinner, the cook and the kid off-ramp, every day | built · MM-13 | `milly:remind`, every minute: at `daily_dinner_reminder_time` (3:00 pm), late but never early, until dinner time. Tonight's card as `/dashboard` builds it — the dinner, "Cooking: Adrian · 30-min workhorse", the kid off-ramp, the planner's note with the raw split (MM-11), and "Just this date: …" (MM-20). A night off, nothing fits and nothing planned each say so. Once per night (`reminder_posts`). [demo](demos/MM-13.md) |
| The upstream prep nudge — soak the beans for tomorrow's chili | built · MM-13 | The prep reminder at `prep_reminder_time` (8:00 am, a new setting): everything that starts from where the last one stopped until 8:00 am tomorrow, each start once even when the time moves or a day is missed (`reminder_posts.covers_until`), "Soak the beans — Start by 6:00 pm today · for Chili tomorrow", from `PrepReminders::fromSettings()->dueOn($today, $tomorrow)`, the tablet's rule. Not sent on a day with nothing to start. [demo](demos/MM-13.md) |
| The thaw reminder, and the shopping and prep block reminders | built · MM-13 | The thaw is in the prep reminder the day it starts (group 5). At the shop's own time: the nights the list buys for and the kitchen projects on it. At the prep block's start, until its end: the projects on it, why, what they make. [demo](demos/MM-13.md) |
| The low-stash warning, in Slack | built · MM-13 | On the prep block reminder, under the projects: each freezer meal at or under the warning level, its count, and whether the project that makes it is on this block (`StashLine`, MM-12). No post of its own: the block is when the household can act on it |
| See the week's reminders before they go | built · MM-13 | `php artisan milly:reminders`: today and the next six days, each reminder at its time with its text and whether it is sent, due, gone by or never confirmed. Read only, and the same code the sender runs (`RemindCommandTest` compares the two at every reminder's time) |
| An alert when a shopping-day post never went out | built · MM-10 | Outside the house, since a machine that is off cannot raise its own alarm: after each post Slack confirmed, the scheduled `milly:post-plan` pings a dead man's switch (`MISSED_POST_PING_URL`, `App\Alerts\MissedPostAlert`), once per shop; the service alerts when the ping does not come. `make doctor` prints the schedule to give it. Walked against a real healthchecks server in Docker, with a stand-in for Slack's yes; the household's own account and phones are theirs to set up. [demo](demos/MM-10.md), `docs/decisions.md` "What MM-10 added" |
| A backup of everything, every day, that can be put back | built · MM-10 | `milly:backup --if-due` on the scheduler; `make backup`, `make restore-check`, `make restore BACKUP=…`. Kept a week, copied to `BACKUP_COPY_DIR` once the household names where. Restored for real in the walk. The recipe photos go with each dump as `milly-….photos.tar`, and `make restore-check` checks every recipe's photo is in it (MM-35) |
| Where they are declared | — | `routes/console.php`: `milly:post-plan` and `milly:remind` every minute, `milly:backup --if-due` every fifteen. The times themselves are Settings, read on each run |

---

## 7. The kitchen projects and the freezer stash

The loop is closed (MM-12): a project comes due, goes on the next prep block, gets
bought for on that shop's list, gets tapped done on `/plan`, and the stash goes up. A
freezer meal running low is flagged and pulls its project onto the next block planned.

```mermaid
flowchart LR
    cooks(("Me or<br/>my partner"))

    subgraph app["Kitchen · /kitchen"]
        direction TB
        projects(["Keep the recurring projects<br/>and their cadence<br/>built · MM-15"])
        due(["See which projects are due now<br/>built · MM-15"])
        stash(["Keep the freezer stash counts<br/>built · MM-15"])
        retire(["Take a stash item out, or bring it back<br/>built · MM-15"])
        spend(["Have the planner spend a portion<br/>built · MM-6"])
        done(["Tap 'done' and have the<br/>portions added for us<br/>built · MM-12"])
        land(["Have a due project land on<br/>the next prep block<br/>built · MM-12"])
        lowflag(["See a low freezer meal flagged,<br/>and its project put on sooner<br/>built · MM-12"])
        drain(["Have a stash item drawn like any other meal<br/>built · MM-18"])
    end

    cooks --> projects
    cooks --> due
    cooks --> stash
    cooks --> retire
    cooks --> spend
    cooks --> done
    cooks --> land
    cooks --> lowflag
    cooks --> drain

    classDef actor fill:#ffffff,stroke:#44403c,color:#1c1917
    classDef built fill:#dcfce7,stroke:#15803d,color:#14532d
    classDef planned fill:#e0e7ff,stroke:#4338ca,color:#1e1b4b
    class cooks actor
    class projects,due,stash,retire,spend,done,land,lowflag,drain built
```

| Use case | State | Where it lives |
| --- | --- | --- |
| Keep the recurring projects: cadence, what they yield, what to buy | built · MM-15 | `/kitchen`, `/kitchen/projects/new`, `/kitchen/projects/{project}/edit`. Opened: `Big batch minestrone`, every 21 days, makes 6 portions of `Frozen minestrone`, 5 ingredients |
| See what is due | built · MM-15, MM-14 | `/kitchen`. Opened: both seeded projects read *"due now"* — a project never done is due. Also on `/dashboard`, read-only: a tile each under tonight's prep block ("Never done before", "Due since Fri 9 Jan"), or named under tomorrow's (MM-36); the freezer stash as a badge, "Freezer 5 · 1 low", with "low" from `FreezerItem::isRunningLow()` (MM-14, MM-36) |
| Keep the freezer stash counts, thaw time and kid off-ramp | built · MM-15, MM-25 | `/kitchen` → "Freezer stash". Opened: `Frozen minestrone`, 4 portions, 24 thaw hours. The save writes only counts the household actually typed, so it cannot undo the planner. A new row's thaw hours come from Settings (MM-25: walked at 12, while minestrone kept its 24), and two new rows the database would call one name ("Crème fraîche", "Creme fraiche") are refused on the form, as on bulk ingredients and kid foods, instead of a server error. [demo](demos/MM-25.md) |
| Take a stash item out of play, or bring it back | built · MM-15, MM-38 | `/kitchen`: open the meal's row, Remove is the last thing in it (MM-38); "Bring back" beside its row under "Out of the stash". `freezer_items.retired_at`; the portions stay counted |
| Have a planned chaos or solo night hold a portion, and hand it back on a re-roll | built · MM-6, MM-18 | `plan_nights.holds_freezer_portion`; `PlanNight::releaseFreezerPortion()`. MM-18 gave a stash item its own recency (the last night a portion was spent on) and opened the stash on her solo nights whatever the cap, so raising the cap no longer shuts it |
| Record a project as done and have the portions added | built · MM-12 | `/plan` → "Prep block" → Done → "Yes, it's done". Walked: "Fresh hummus is done, on the Fri 4 Dec prep block. Next due Fri 11 Dec." — tapped the day after the block, and recorded for the block, so the next plan put it on Fri 11's (MM-12 review). `KitchenProjects::markDone()` records the block's day (or the day it was made, if earlier) on the project and the placement and adds `produces_portions`, in one transaction on locked rows, so a second phone is told "Nothing changed. … was already marked done on …" (walked in two tabs). Before the shop that buys for the block there is no Done button; once the window is over it is refused. The picker, the hand-pick list and MM-18's recency agree with no change of their own. [demo](demos/MM-12.md) |
| Have a due project land on the next prep block and reach the grocery list | built · MM-12 | `planWindow()` puts every project due by the window's prep block on it (`plan_projects`), after the dinners, in the plan's own transaction: `milly:plan` prints "Prep block Mon 7 Dec: Big batch minestrone (Never done before), Fresh hummus (Never done before)". The shop that buys a prep block is the one whose nights include its date, like that night's dinner. Group 4 has the list. `/dashboard` shows the same under the prep block's tile on its day, done ones included (MM-36) |
| See a low freezer meal flagged, and have its project put on sooner | built · MM-12 | `/plan` → "Freezer stash": each count, "Low" at or under `low_freezer_stash_portions` (Settings, default 2, 0 means never), and "Running low: Big batch minestrone goes on the next prep block that is planned." The next plan with a prep block puts it on, "On early: Frozen minestrone is running low", whatever its cadence says. Ran it: minestrone at 1 portion, `milly:plan --shopping-date=2026-12-13` put it on Mon 14 Dec |
| Have a stash item drawn like any other meal, not at the ceiling | built · MM-18 | The reservation is built (above). A stash item's "recently cooked" is the last night a portion was spent on; its weight is the recipes' own formula. How many portions a fortnight should use is not in AppPlan.md, so the rate is what the vault's rotation makes it |

---

## Where it all is today, in one line each

| Surface | What is on it |
| --- | --- |
| `php artisan milly:plan` | The whole planner: the window, the picks, the reasons |
| `php artisan milly:groceries` | The whole list: merged and sectioned; ticked on `/plan` |
| `php artisan milly:post-plan` | The shopping-day post: `--dry-run` prints it, `--now` and `--shopping-date` send it, and the scheduler sends the due one (MM-9) |
| `php artisan milly:reminders` / `milly:remind` | The next 7 days of Slack reminders, read only; and the sender the scheduler runs, with `--dry-run`, `--kind= --date=` to send one now, and `--resend` (MM-13) |
| `/settings` | Every household value: all 18 settings and the weekly cook schedule (MM-4, MM-22, MM-13, MM-25, MM-27, MM-31, MM-48), and Slack: whether it works, its channel, a test post (MM-31) |
| `/recipes` + 4 routes | The vault as list rows with search and filter chips (MM-38), a card to read per recipe (MM-41), the bulk packs, the ingredients, the prep steps; Remove in the editor |
| `/kitchen` + 2 editor routes | The projects and the stash counts |
| `/kid-foods` | The off-ramp inventory |
| `/plan` | The window's nights, the one-night changes, the prep block's projects with "done", the freezer stash counts with the low ones flagged (MM-12), and the tickable list (MM-8) |
| `/dashboard` | The kitchen tablet: badges for the next shop, prep block and freezer; tonight's photo card; today's and tomorrow's jobs as tiles (shop, prep and thaws, the prep block and its projects, MM-12); the week as a photo strip; refreshes itself (MM-14, MM-36) |
| Slack | The plan and the list, the evening before each shop (MM-9); the prep to start each morning, the shop and prep block reminders, and tonight's dinner each afternoon, with the low freezer meals on the prep block one (MM-13) |
| The scheduler | Running `milly:post-plan` every minute (MM-9), which also pings the missed-post check, `milly:remind` every minute (MM-13), and `milly:backup --if-due` (MM-10) |
| The machine at home | `deploy/docker-compose.yml`, put there by `scripts/deploy.sh`: a production image, the port on the Tailscale address only, `restart: always`, photos and logs on volumes, a backup before each deploy, and going back with `scripts/deploy.sh <sha>` (MM-39); `milly:doctor` says what is left to set up (MM-10) |

## The gaps

Use cases `AppPlan.md` (or a decision made along the way) asks for, that **no ticket
on the board covers.** Proposals for what to do about them are in a comment on MM-26;
the household picks.

There are three, and the honest headline is that **the board covers `AppPlan.md`
well.** All six of its constraints have an owner, and every field and workflow in it
is either built or on a ticket. What is left over is three decisions, not three
missing features — which is why they have sat unnoticed.

### 1. Nothing confirms that the planned dinner was the dinner

`AppPlan.md` wants the vault randomized so favourites come back round — measured, in
MM-6, against what was actually eaten. What the app actually measures is what was
*planned*: `recordPastNightsAsCooked()` writes a history row for any night that has
gone by and had a recipe. Its own docblock is straight about it:

> "Nothing confirms that a planned dinner was actually cooked yet — a 'we cooked it'
> button is in the parking lot — so a planned night whose date has gone by counts as
> cooked. It is the best evidence the app has, and being wrong only means a recipe
> comes up again a little later than it might."

That trade is reasonable and was made on purpose. The part nobody owns is the other
half of it: the parking lot's "we cooked it" / "we ate out" confirmation is an idea
with no ticket, and MM-9 rules chat buttons out of its own scope. The night the
household gave up and had cereal is recorded as chili, and chili is then suppressed
for the whole lookback.

Not urgent — it degrades the variety weighting, it does not break it. Worth deciding
rather than leaving implied.

### 2. Reaching the plan when you are not at home

`AppPlan.md`: "Both partners need full access to the system without relying on a
personal calendar app." Today that means on home wifi only — MM-1 chose no login
because the app never leaves the LAN, and MM-9's Slack post carries a link that
only opens at home. `docs/decisions.md` records this under "Open, not blocking" and
says MM-10 "can raise this again"; MM-10's own scope is explicitly LAN-only. So the
question — accept it, or Tailscale plus a login — is recorded and unowned. MM-10 made
the LAN-only answer hold on purpose: the home deploy binds the port to the LAN address,
so a VPN on that machine does not quietly answer it.

**Decided after MM-10: Tailscale, no login.** The household runs the app on its
Tailscale address, so the plan, the dashboard and the Slack link open on any device on
their tailnet, at home or on mobile data. No login, because only the household's own
devices are on the tailnet. `docs/decisions.md`, "Decided after MM-10". This gap is
closed.

### 3. A second prep block in a week

`docs/decisions.md` (MM-4) says the prep block "stays a single weekly block" and that
a household wanting two needs the setting to become a list, "a data-shape change
other tickets read, so it belongs in its own ticket rather than in the page". That
ticket was never created. Not urgent, and `AppPlan.md` only says "Mondays are prep
days" — but it is a decision with a named follow-up and no follow-up.

### Noted, not a gap

- **Adding a one-off item to the grocery list** ("we're out of dish soap") is not
  possible and is not asked for: `AppPlan.md` says the list carries the window's
  ingredients plus the kid backups, and the household crosses off by hand. Worth
  deciding now that MM-8 has shipped a list people will want to add to.
- **A recipe with no ingredients is refused** (the household's answer, MM-5). The
  recipe editor will not save one; a cupboard-only meal lists its ingredients ticked
  *Something we probably already have*. A recipe stored empty before this is still
  pickable until someone next saves it.
- **No pantry tracking** is deliberate, and `AppPlan.md` is explicit about it.
- **"Until you shop, you can re-roll"** is enforced as midnight on the night, not as
  the shopping time, so a night can still change after the shop. That is MM-6's
  decision, and MM-7's "the list moved after the shop" warning is the answer to it.
