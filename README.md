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

> **This app has no login.** It runs on one machine at home and is reachable only on
> the home network or the household's own Tailscale tailnet. Don't port-forward it,
> don't put it on a public hostname, and don't turn on Tailscale Funnel for it. See
> `docs/decisions.md`.

## What's here so far

**Everything the household keeps, they can edit. The planning the app does, it does.
Nothing has reached a phone or a chat yet.**

Working today:

- **The household's own rules**, on **Settings** (`/settings`): the two cooks' names,
  who cooks each night and how long they have, the shopping days and times, the prep
  block, dinner time, the plan-post, dinner-reminder and prep-reminder times, the time zone, the raw-split fridge
  life, the low-stash warning and the thaw time a new freezer meal starts with (MM-25) — and how the picker leans (MM-22): how soon a
  favourite comes back round, how much time she has on her own, whether the freezer
  is kept for her solo nights and 15-minute nights, how strongly two dinners that share a
  bulk pack are preferred (MM-27; 1 means not at all), and the household's walk round
  the store, which the grocery list follows.
- **Slack, from Settings** (MM-31): Settings → Slack says whether the bot is connected
  (*"Connected as milly to the Krebs Kitchen workspace"*, or *"Token rejected"* /
  *"Slack unreachable"* / which `.env` line to add), lets you change the channel the plan
  and reminders go to, and sends a test post. The bot token stays in `.env` and is never
  shown. Not yet tried with the household's real token and channel.
- **The vault and the inventories**: **Recipes** (`/recipes`) for the recipes, their
  ingredients, their upstream prep and their bulk packs; **Kitchen** (`/kitchen`) for
  the recurring projects and the freezer stash; **Kid foods** (`/kid-foods`) for the
  backup inventory. Remove is in each thing's editor (MM-38): the last card of a
  recipe's or a project's page, or the last thing in an opened stash, kid food or bulk
  pack row, behind the same "are you sure?".
- **Finding a recipe** (MM-38): on **Recipes**, type in **Search the vault** (any part of
  the name, or a bulk pack it splits, like "beef"), or tap the chips: **Me can cook** /
  **Partner can cook** (under your own names; a recipe for both counts for either),
  **15 min**, **Splits a bulk pack**. They narrow together, **All** clears them, and
  Back from a recipe keeps them, also after an edit.
- **A recipe at a glance** (MM-41): tap a recipe on **Recipes**, or a dish on **Plan**, and
  it opens to read: the photo, who can cook it, how long it takes, what to start ahead,
  what to keep back for the kids, then **To buy** and **Check you have** as two cards you
  can fold. A long list folds itself and is split by store section. **Edit** opens the
  editor, and saving brings you back. The last link leads back to the list or the plan,
  whichever you came from (MM-42).
- **Recipe rows you can scan** (MM-42): on **Recipes**, each row has the dish's photo or its
  initials, the name, the health rating, and the time over who can cook it, always in the
  same place. A water drop means something to prepare ahead, a split arrow a bulk pack.
- **How to cook it** (MM-50): in a recipe's editor, write the steps, one per line. The recipe
  shows them numbered under **Cook**, folded until you tap. A single line shows as a plain
  reminder. Recipe files and the recipe agent carry the steps too. They are to read while
  you cook: only the steps under **Upstream prep** become Slack reminders. The editor's
  cards open and close (MM-50), and a shut one says in a line what is in it.
- **Rating a recipe healthy, medium or unhealthy** (MM-46): in a recipe's editor, under
  **How healthy**. The rating shows on the recipe and on its row on **Recipes**. A recipe
  nobody has rated says **Not rated yet**.
- **No unhealthy dinners night after night** (MM-48): Milly plans something else when a
  dinner would be the second unhealthy one in a row, also across a shopping day. If
  nothing else fits the night, she plans it anyway. A recipe that isn't rated counts as
  medium. Change how many are fine in **Settings**, **Unhealthy dinners in a row**; 0 turns
  it off.
- **A warning when unhealthy dinners land in a row anyway** (MM-49): on **Plan**, the night
  that goes over your limit says so, like "Second unhealthy dinner in a row, after Quick
  Pasta on Mon 7 Dec." It's the same whether you or Milly chose the dinner. The list under
  **Change** marks those meals before you pick one. Your pick always stands, and the warning
  goes when either night changes.
- **Marking a bulk pack while writing a recipe** (MM-28): every ingredient row in the
  recipe editor has a **Bulk pack** box. Tick it on "Ground beef" and saving makes the
  Ground beef pack (or reuses the one you have, whatever its capitals), tags the recipe
  with it, and the planner can pair it with any other recipe marked the same way. The
  row also takes the pack's fridge life, blank for the Settings default. Untick it and
  the recipe stops splitting that pack. A recipe file marks a row the same way, with
  `"bulk_pack": true`.
- **Loading your own recipes from a file** (MM-29): on **Recipes**, **Upload a recipe
  file** takes one `.json` recipe file and saves it whole, or lists every problem by
  its field and saves nothing. A name already in the vault asks first: replace that
  recipe (its history and planned nights stay) or save this one under another name.
  When the file leaves who cooks it (or the effort, or the kid off-ramp) to you, or
  guessed an amount, the recipe opens in the editor with those marked, and the picker
  leaves it out until you save it there. The format, and instructions to paste into a
  Claude project so it writes these files for you, are at `/recipes/file-format`
  ([`docs/recipe-file-format.md`](docs/recipe-file-format.md)).
- **The recipe agent** (MM-32), a Claude skill in
  [`tools/recipe-agent/`](tools/recipe-agent/) that you install in your own Claude: give
  it a recipe page, a YouTube link, pasted text or a photo of a recipe card, and it
  writes the recipe file to upload (one per dinner, when a video has three). It reads a
  video's description and transcript, and the written recipe the description links to.
  It marks the amounts it guessed, leaves who cooks it and the kid off-ramp to you,
  uses one name per ingredient so the grocery list adds them up, and checks each file
  before handing it over. Its README says how to install it; that step is still yours
  to try.
- **A new recipe arrives already rated** (MM-47): the recipe agent rates every dish it
  writes healthy, medium or unhealthy and says why, and the upload saves that. Change it in
  the recipe's editor if you disagree. Uploading over a recipe you have already rated keeps
  your rating. If you installed the agent before, replace your copy: its README has the
  steps, under "Update a copy you installed before".
- **A photo of each dish** (MM-35): on a recipe's edit page, **Take or choose a photo**
  (a phone offers its camera or its photos), or paste a link to a picture or to the recipe
  page itself, whose share picture Milly finds. Nothing changes until you save; then the
  photo is resized to the two sizes the new look uses and kept on the machine at home, so
  a recipe site going away never breaks it. Replace it or remove it the same way. A file
  or link it can't use (a HEIC, a PDF, an icon, over 20 MB, a site that turns Milly away)
  is refused in a sentence. The photos are in the nightly backup and come back with a
  restore. The edit page, the kitchen dashboard (MM-36), `/plan` (MM-37) and the vault's
  rows (MM-38; a row without one shows the dish's initials, MM-42) show them. Not yet
  tried with a real phone's camera.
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
  after the shop gets a warning. **In the new look since MM-37:** the two shops are a
  two-way switch at the top, a row of badges says when the shop is, how much is still to
  buy and how many projects are on the prep block, and each night is one card — the
  dish's photo (or its icon), the cook in their colour, the time, what to start ahead
  ("Marinate the beef — Start by 4:00 pm on Mon 14 Dec"), the raw split on its own line,
  the kids' plan, and **Lock · Change · Re-roll** in one row (Re-roll greyed out while a
  night is locked). The list is a card per aisle with big tick rows, crossed-off lines
  in green. Not yet tried on two real phones.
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
  `--resend`. The link opens wherever Tailscale is switched on. Nothing has
  been posted to a real channel yet: that check is the household's (see
  [Slack](#the-shopping-day-post-slack)).
- **The kitchen dashboard** for the tablet by the fridge (`/dashboard`, MM-14, in the new
  look since MM-36): along the top the date, the clock and badges for the next shop
  ("Shop in 19 min" on the day), the prep block and the freezer ("Freezer 5 · 1 low");
  tonight's dinner with its photo, who is cooking, the time, a split bulk pack and how
  the kids get fed, in letters you can read across the room; today's jobs as tiles in the
  order they are due — the shop, what to prep or thaw ("Soak the beans — start by
  6:00 pm, for Chili tomorrow"), the prep block and its projects — then tomorrow's; and
  the week along the bottom, a photo per night and the next shop. Nothing to tap and nothing
  to sign in to: it redraws itself every 30 seconds, rolls over to the new day at
  midnight, and reloads itself if the app was down — and says "Last updated …" when it
  has not been able to reach the app for a while (MM-27). The frozen half of a split pack
  shows the day before, under prep, to move to the fridge. Open it on the tablet in the
  browser's full-screen or kiosk mode with the screen set to stay awake. Not yet tried on
  the real tablet.
- **Running it at home** (MM-10): a home deploy that is on your tailnet only and comes
  back by itself after a reboot ([`deploy/docker-compose.yml`](deploy/docker-compose.yml)), updated and
  rolled back with one command that backs up first (MM-39); a daily
  backup of the database and the recipe photos (MM-35), kept a week and copied off the machine, with a one-command
  restore and a one-command check that a backup really restores; an outside alert when a
  shopping-day post does not go out; and `make doctor`, which says what is left to set up.
  Choosing the machine, giving it its address, the alert service and where the backups
  go are the household's: see [Running it at home](#running-it-at-home).
- **The daily reminders in Slack** (MM-13): every morning at 8:00, what has to be
  started ahead ("Soak the beans — Start by 6:00 pm today · for Chili tomorrow", the
  freezer meal to move to the fridge for tomorrow's dinner, and the frozen half of a split
  bulk pack, MM-27); at the shop's time, which
  nights the list buys for and the kitchen projects on it; at the prep block, what is on
  it and which freezer meals are running low; and at 3:00 pm, tonight's dinner, who is
  cooking and the kid off-ramp. The times are on the Settings page. Each goes out once,
  late if the machine was off but never early, and `milly:reminders` lists the coming
  week's without sending anything. Not yet tried in a real channel: see
  [Slack](#the-daily-reminders-slack).
- **The new look's foundation** (MM-34): every page in the "Smart home tiles" theme the
  household chose in MM-30 — the Figtree font, Material Design Icons, basil green, white
  tiles on a light grey page — and **dark in the evening when the phone or tablet is in
  dark mode**, the kitchen dashboard included (it used to be dark all day). On a phone,
  the pages are a **tab bar along the bottom** (Plan, Recipes, Kitchen, Kid foods,
  Settings) instead of links wrapping onto two lines; the Dashboard link is in the top
  row on a bigger screen. The font and the icons come with the app, so nothing is
  fetched from the internet. Not yet looked at on the real phones or the tablet.


**The new look is on every page now.** MM-34 laid the theme and the shared parts; the
dashboard (MM-36), `/plan` (MM-37, above) and Recipes, Kitchen, Kid foods, Settings and
the editors (MM-38, above) are rearranged. Still for a person: the real phones and the
kitchen tablet. The whole
direction is in [`docs/design.md`](docs/design.md), with mockups to open in a browser in
[`docs/design/mockups/`](docs/design/mockups/).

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
| list the next 7 days of reminders, sending nothing | — | `docker compose exec app php artisan milly:reminders` |
| send one reminder now, for testing | — | `docker compose exec app php artisan milly:remind --kind=dinner --date=YYYY-MM-DD` |
| **lint** — check formatting | `make lint` | `docker compose exec app ./vendor/bin/pint --test` |
| **build** — build front-end assets | `make build` | `docker compose exec app npm run build` |
| install dependencies | `make install` | `docker compose exec app composer install` and `… npm ci` |
| fix formatting | `make format` | `docker compose exec app ./vendor/bin/pint` |
| all three checks | `make check` | lint, then test, then build |
| check the home deploy | `make doctor` | `docker compose exec app php artisan milly:doctor` |
| back up the database and the photos now | `make backup` | `docker compose exec app php artisan milly:backup` |
| check a backup restores, photos included | `make restore-check` | `docker compose exec db bash /milly/restore-check.sh` |
| put a backup back (destructive) | `make restore BACKUP=…` | see [Backups](#backups) |
| put a backup's photos back (only adds) | `make restore-photos BACKUP=…` | `docker compose exec app php artisan milly:restore-photos …` |
| start in the background | `make up` | `docker compose up -d` |
| bring a running app up to date after `git pull` | `make refresh` | `docker compose exec app bash docker/entrypoint.sh refresh` |
| pull, then rebuild and refresh | `make update` | `git pull --ff-only`, `docker compose up -d --build`, then `make refresh` |
| put `main` on the home server ([Deploying](#deploying)) | `make deploy` | `scripts/deploy.sh` |
| go back to an earlier version there | `make deploy REF=<sha>` | `scripts/deploy.sh <sha>` |
| stop (keeps the data) | `make down` | `docker compose down` |
| follow the logs | `make logs` | `docker compose logs -f` |
| run migrations | `make migrate` | `docker compose exec app php artisan migrate` |
| drop and re-migrate | `make fresh` | `docker compose exec app php artisan migrate:fresh` |
| a shell in the app container | `make shell` | `docker compose exec app bash` |
| a MySQL prompt | `make db` | `docker compose exec db mysql …` |
| rebuild assets on change | `make watch` | `docker compose exec app npm run watch` |
| regenerate the recipe file schema | `make recipe-schema` | `docker compose exec app php artisan milly:recipe-schema` |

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
3. In `.env` (on the home server, `~/docker/mealplanner-milly/app.env`), paste the token
   into `SLACK_BOT_USER_OAUTH_TOKEN`, then run `docker compose up -d` in the same folder.
   The token stays there: no page shows or edits it.
4. Open **Settings → Slack** (`/settings#slack`). It says *"Connected as … to the …
   workspace"*, or what is wrong and how to fix it. Name the channel there and **Save
   settings**, then **Send a test post** and look for it in the channel.

Until the token is real,
every command that would post says so in one sentence and sends nothing, and the Settings
page says which `.env` line to add.

The channel in `.env`, `SLACK_BOT_USER_DEFAULT_CHANNEL`, is only the fallback (MM-31):
while the Channel field on the Settings page is empty, the posts go there, and the field
shows it greyed out. A channel typed into the field and saved wins from then on; empty the
field and save to follow `.env` again. If you use it, **quote it**, as in `"#meal-plan"`:
an unquoted `#` starts a comment in `.env`, and the channel would be read as empty.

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

**The link opens on any device with Tailscale switched on**, at home or on mobile data
(`docs/decisions.md`, "Decided after MM-10"). It is built from `APP_URL`, which on the home
server is its Tailscale address. Left as `http://localhost:8000`, the link points at the
phone itself.

## The daily reminders (Slack)

`milly:remind` sends the reminders to the same channel, with the same bot (MM-13). The
scheduler runs it every minute and it decides what is due, from the times on the Settings
page ("When things happen"):

| Reminder | When | What it says |
| --- | --- | --- |
| Prep | `Prep reminder`, 8:00 am | Everything to start from where the last one stopped until 8:00 am tomorrow: soaks, marinades, thaws, with the time to start by, and "Overdue" on one already late. Each start is said once, even when the time is changed or a day is missed. Not sent when there is nothing |
| Shopping | the shop's own time | The nights the list buys for, the kitchen projects on it, the link |
| Prep block | the block's start | The projects on it, why, what they make; freezer meals running low |
| Dinner | `Daily reminder`, 3:00 pm | Tonight's dinner, who is cooking, the time, the kid off-ramp, the notes. Also a night off, a night nothing fits, or a night nothing is planned |

Each one is sent once (`reminder_posts`). A machine that was off at the time sends it when
it is back, until it stops being useful: the dinner reminder until dinner, the prep block
one until the block ends, the others until midnight (a shopping reminder that late says so).

**Seeing them before they go.** `milly:reminders` lists today and the next six days, each
with its text exactly as it would be sent, and whether it went out. It sends, saves and
plans nothing. `milly:remind --dry-run` prints what is due right now.

**Trying it in the channel.** Once Slack is set up as above,
`milly:remind --kind=dinner --date=YYYY-MM-DD` sends that day's dinner reminder at once
(`--kind` is `prep`, `shop`, `prep_block` or `dinner`). That uses up the reminder: the
scheduler will not send it again that day.

**When one never arrived.** As with the plan: if Slack never answered, the reminder is not
sent again on a guess, and every run names the command. Look in the channel; if it is not
there, run

```sh
docker compose exec app php artisan milly:remind --kind=dinner --date=2026-01-13 --resend
```

which asks first. The runs' messages are in `storage/logs/remind.log`. The outside
missed-post alert watches the plan post only, not the reminders (`docs/decisions.md`,
"What MM-13 added", says why).

## Running it at home

The app runs on the home server and comes back by itself after a reboot (MM-10, MM-39).
It is published on **one** address, the server's Tailscale address, so any device on the
household's tailnet can open it, at home or on mobile data, and nothing else can: not the
home wifi, not a guest network, not the internet. There is no login (decided after MM-10,
`docs/decisions.md`). That holds only while nobody outside the household can reach it:
**don't port-forward it, don't put it on a public hostname, don't turn on Tailscale
Funnel for it, and don't share the machine with anyone else's tailnet.**

- Every device that opens the app needs the Tailscale app, switched on and signed in to
  your tailnet: both phones and **the kitchen tablet** too.
- In the Tailscale admin console, limit who can reach the machine's port to the
  household's devices (an ACL), if the tailnet has anyone or anything else on it.
- `tailscale funnel status` should say nothing about this port.

**What is where on the server:**

```
~/Claude/mealplanner-milly/    the code: a git checkout that deploys switch to an exact commit
~/docker/mealplanner-milly/
  docker-compose.yml           the stack: app, scheduler, db (a copy of deploy/docker-compose.yml)
  .env                         for compose: the address, the port, the database passwords
  app.env                      Milly's own settings: the app key, Slack, the ping URLs, the backup time
  backups/                     the nightly backups (milly-….sql.gz) and one from before each deploy
  DEPLOYS.log                  every deploy: when, which version, ok or FAILED
```

The photos, the logs and the database are in Docker volumes, so a deploy does not touch
them. **Elsewhere in this README, "`.env`" means `app.env` on the server** for Slack, the
ping URLs, `BACKUP_AT` and `BACKUP_KEEP`, and `.env` for the rest. After editing either,
run `docker compose up -d` in that folder. Never edit the code on the server: fix it here,
push, and deploy.

The server has no `make`. In `~/docker/mealplanner-milly`:

| Task | Command |
| --- | --- |
| is it all up? | `docker compose ps` (`app`, `scheduler` and `db`) |
| what is left to set up | `docker compose exec app php artisan milly:doctor` |
| back up now | `docker compose exec app php artisan milly:backup` |
| check the newest backup restores | `docker compose exec db bash /milly/restore-check.sh` |
| the logs | `docker compose logs -f`; `docker compose exec app tail storage/logs/backup.log` (or `post-plan.log`, `remind.log`) |

### Deploying

From the Mac, in this folder:

```sh
git push origin main
scripts/deploy.sh                   # puts main on the server
scripts/deploy.sh <last-good-sha>   # goes back; the shas are in DEPLOYS.log on the server
```

It refuses a version that is not pushed, or a server checkout with edits in it. Then it
backs up the database, builds the image on the server, restarts the app and the scheduler,
migrates, adds any missing starting settings, and checks the app answers. It ends with
`Deployed <sha> OK`, or says what failed. This is the only way to deploy: a `git pull` on
the server changes nothing that is running.

**You cannot go back to a version from before MM-39:** those have no production image.

**If a bad deploy changed the database**, going back needs its backup too: the file in
`backups/` named after the **bad** sha, taken just before it. See
[putting a backup back on the server](#backups). Everything entered since is lost.

**When `deploy/docker-compose.yml` changes**, copy it to the server before deploying;
`deploy.sh` does not:

```sh
scp deploy/docker-compose.yml <server>:docker/mealplanner-milly/
```

**Once, on the Mac:** `cp deploy.example.env deploy.local.env` and fill it in. It says
where the server is, and is not committed.

**Once, on the server** (done in MM-39; for a new machine):

1. Let Docker publish on the Tailscale address before Tailscale is up. Otherwise, after a
   reboot, `app` cannot publish its port, is left *Created*, and Docker does not try again:
   `echo 'net.ipv4.ip_nonlocal_bind = 1' | sudo tee /etc/sysctl.d/99-docker-tailscale.conf && sudo sysctl --system`
2. Start by itself and stay awake: `sudo systemctl enable docker`,
   `sudo systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target`,
   and in the BIOS *power on after AC loss*.
3. Give it a read-only GitHub deploy key, and clone this repository into
   `~/Claude/mealplanner-milly`.
4. Make `~/docker/mealplanner-milly`, and copy into it `deploy/docker-compose.yml`,
   `deploy/stack.env.example` as `.env` and `deploy/app.env.example` as `app.env`. Fill in
   both and `chmod 600 .env app.env`. Set the passwords before the first deploy. In
   `app.env`, set `APP_URL` to `http://<the Tailscale address>:<APP_PORT>`, which is where the
   links in the Slack posts go.
5. Deploy, run `milly:doctor`, then **reboot it once and check** that all three come back
   and a phone opens the app, before the household relies on it.

### The missed-post alert

A machine that is off or offline cannot say so itself, so the alert lives outside the
house: after each shopping-day post has gone out, the scheduler pings an outside
"dead man's switch", and the service alerts the household when the ping does not come.
That covers the machine being off, the internet being down, and Slack refusing the post
all evening.

Set it up once, with [healthchecks.io](https://healthchecks.io) (free for this) or any
service with ping URLs:

1. Run `milly:doctor`. Under *The missed-post alert* it prints the schedule to give the
   check: with the starting settings, *7:00 pm on Tuesday and Saturday*, as cron
   `0 19 * * 2,6`, in `America/Toronto`.
2. Create a check, choose *Cron* as its schedule, and paste the cron expression and the
   time zone. Set the grace period to **1 hour**: the post can be a little late (the
   machine was busy, Slack was slow), and an hour later is still in time to do something.
3. Add the household's phones or email to it (healthchecks.io → *Integrations*: email,
   SMS, a Slack channel, a push app).
4. Copy the check's ping URL into `app.env` as `MISSED_POST_PING_URL`, run
   `docker compose up -d`, then press *Send
   test ping* on the check's page (or `curl` its URL once). A new check only starts
   watching after its first ping.

**When the shopping days or the post time change on the Settings page, run `milly:doctor`
again and paste the new schedule into the check.** Otherwise it expects the post on the
old days.

Each shop is vouched for once, and only once Slack has confirmed the post. A post that
went out early by hand (`--now`) is vouched for at its usual time, which is when the
check expects it. A ping that fails is tried again the next minute. A second, optional
check, `MISSED_BACKUP_PING_URL`, works the same way for the daily backup: give it a
*Simple* schedule of one day, with a few hours' grace.

### Backups

Every day at `BACKUP_AT` (3:30 am, kitchen clock), or as soon as the machine is next up
after that, the scheduler writes a gzipped `mysqldump` of the database to `BACKUP_DIR`
(`./backups` by default; on the server always `~/docker/mealplanner-milly/backups`), copies it to `BACKUP_COPY_DIR` if that is set, and keeps the
newest `BACKUP_KEEP` (7) in each. The files are called
`milly-2026-01-11-033000.sql.gz`: the moment they were taken. What it did is in
`storage/logs/backup.log`.

**The recipe photos go with it** (MM-35): `milly-2026-01-11-033000.photos.tar` beside the
dump, holding every photo in `storage/app/photos`. It is copied, kept and deleted with
its dump. A household with no photos gets no photos file. Each backup holds all the
photos (a few hundred KB per recipe at most), so seven backups of 100 photographed
recipes is around 150 MB in each folder.

**`BACKUP_COPY_DIR` is the copy that leaves the machine**, so a dead disk or a stolen
laptop doesn't take the backups with the data. Point it at any folder the machine can
write to that ends up somewhere else:

- a folder synced by Dropbox, Google Drive, OneDrive or Syncthing;
- a share on a NAS, mounted on the machine;
- a USB disk that someone takes out of the house now and then.

**Then put an empty file called `.milly-backup-target` in that folder** — on the disk,
share or synced folder itself, once it is mounted:

```sh
touch /mnt/nas/milly-backups/.milly-backup-target
```

It is how the app knows it is writing to the real thing. A NAS or USB disk that is not
mounted leaves an ordinary empty folder at the same path (Docker even makes one), and a
copy written there would be on the same disk as the data while the missed-backup check
was told it was safe. Without the file nothing is copied, nobody is told the backup is
done, `storage/logs/backup.log` says why, and `make doctor` says so too.

Then `docker compose up -d`, and back up once to see the first copy arrive.

On a laptop:

| Task | Command |
| --- | --- |
| back up now | `make backup` |
| check a backup really restores (into an empty scratch database; the household's data is only read), and that every recipe's photo is in it | `make restore-check` (the newest) or `make restore-check BACKUP=milly-2026-01-11-033000.sql.gz` |
| **put a backup back**, replacing everything | `make restore BACKUP=milly-2026-01-11-033000.sql.gz` |
| put only a backup's photos back, after losing the photo folder | `make restore-photos BACKUP=milly-2026-01-11-033000.sql.gz` |

`make restore` checks the backup is there, asks you to type `yes`, and backs up the
database as it is first (in case it is the wrong backup; skipped if the app is not
running; it removes no old backup, so the one being restored is safe), and puts the
backup's photos back: it only adds the files that are missing, never deletes or
overwrites one, so this is safe whatever happens next. Then it stops the
app and the scheduler, loads the backup into an empty scratch database, and only once
all of it has loaded swaps it in for the household's tables in one step. A backup that
will not load leaves the database exactly as it was. Either way it starts the app and
the scheduler again, which migrates anything newer than the backup. Everything since the
backup was taken is lost, including grocery ticks. To restore from the off-machine copy,
put the file (and its `.photos.tar`) in the `backups` folder first.

**Putting a backup back on the server**, in `~/docker/mealplanner-milly`. It takes any file
in `backups/`, a nightly one or one from before a deploy. The same steps as `make restore`,
by hand; the last one is needed because the server migrates when it is deployed, not when
it starts:

```sh
BACKUP=milly-2026-01-11-033000.sql.gz
docker compose exec app php artisan milly:backup --no-prune          # the database as it is now, just in case
docker compose exec app php artisan milly:restore-photos "$BACKUP"   # a nightly backup only: the others have no photos
docker compose stop app scheduler
docker compose exec db bash /milly/restore.sh "$BACKUP" --yes
docker compose start app scheduler
docker compose exec app php artisan migrate --force
```

Check a backup restores (`make restore-check`, or `restore-check.sh` on the server) now and
then: a backup nobody has restored is a hope, not a backup.

### Changing a secret

The secrets live in `.env` (on the server, in `.env` and `app.env`) and nowhere else:
never commit them, and don't paste them into a chat.

- **The Slack bot token, the ping URLs:** edit `app.env` on the server and run
  `docker compose up -d` beside it. Settings → Slack → **Check connection** says whether
  the new token works. (The Slack channel is on the Settings page since MM-31.)
- **A database password.** MySQL reads `DB_PASSWORD` and `DB_ROOT_PASSWORD` only when its
  volume is new, so editing `.env` alone locks the app out. Change it in MySQL first; the
  script asks for the new one twice, so it is never in your shell history:

  ```sh
  docker compose exec db bash /milly/change-password.sh app    # DB_PASSWORD
  docker compose exec db bash /milly/change-password.sh root   # DB_ROOT_PASSWORD
  ```

  then put the same password in `.env` and run `docker compose up -d`. Between the two
  steps the app shows an error page.
- **`APP_KEY`** (encrypts the browser sessions): on the server, put a new one in `app.env`
  (`docker compose exec app php artisan key:generate --show` prints one) and run
  `docker compose up -d`. There is no login, so nobody is signed out of anything.

### After a power cut or a router change

After **a power cut**, once the server is back, in `~/docker/mealplanner-milly`:

1. `docker compose ps`: `app`, `db` and `scheduler` all *Up*, `app` *healthy*. If not,
   `docker compose up -d`.
2. Open the plan page from a phone with Tailscale on.
3. `docker compose exec app php artisan milly:doctor`. If the newest backup is more than a
   day old, the scheduler was off; the next run catches up by itself.
4. If it was off on a post evening, the post goes out as soon as the scheduler is back,
   until the shop's own time (MM-9). The missed-post check may already have alerted; it
   clears when the ping arrives.

After **a new router, or a router reset**, nothing needs changing: the Tailscale address
stays the same. Check the new router does not forward any port to the server. If the
server's Tailscale address ever changes (it was removed from the tailnet and added again),
set `APP_BIND_ADDRESS` in `.env` and `APP_URL` in `app.env`, and run `docker compose up -d`.

## How it's wired

Three services in [`compose.yaml`](compose.yaml), the stack for development:

| Service | Image | What it does |
| --- | --- | --- |
| `app` | built from `Dockerfile` — PHP 8.4, Apache, Node 22 | Serves the web UI on `http://localhost:8000`, and is where every command runs |
| `db` | `mysql:8.4` | The database. Data lives in the named volume `db_data` |
| `scheduler` | the same image as `app` | Runs `php artisan schedule:run` every minute (`docker/scheduler.sh`), in the household time zone |

`app` and `scheduler` reach the database at the hostname **`db`** over the Docker
network. MySQL's port is deliberately not published to the host: use `make db`.

On a laptop the web port binds to all interfaces. The home server runs its own stack,
[`deploy/docker-compose.yml`](deploy/docker-compose.yml): the same three services from the
same `Dockerfile`, but its `prod` image, with the code and the built assets baked in, and
the port on the Tailscale address only. See [Running it at home](#running-it-at-home).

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
(`milly:post-plan`, every minute, see [the Slack section](#the-shopping-day-post-slack)),
the reminders (`milly:remind`, every minute, see [the reminders](#the-daily-reminders-slack)),
and the daily backup (`milly:backup --if-due`, every fifteen minutes, see
[Backups](#backups)).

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
uploaded as recipe files (MM-29), not loaded by a seeder.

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
app/Console/Commands/    milly:plan, milly:groceries, milly:post-plan, milly:backup and milly:doctor
app/Slack/              The shopping-day post: when it is due, its text, the Slack call (MM-9)
app/Reminders/           What to prep or thaw on which day, and when the next shop and prep block are (MM-14)
app/Dashboard/           Everything the kitchen dashboard shows, read in one go (MM-14)
app/Backup/              The daily backup: when, what to keep and copy, the dump itself (MM-10), the photos' tar (MM-35)
app/Photos/              Recipe photos: reading, resizing, the link download, where the files live (MM-35)
app/Alerts/              The pings to the outside missed-post and missed-backup checks (MM-10)
app/Deploy/              What milly:doctor judges about the home deploy (MM-10)
config/                  Laravel config; livewire.php, database.php and app.php are tweaked
database/migrations/     Laravel's own tables, then the household's (MM-3 onwards)
docker/                  Dockerfile support: Apache vhost, php.ini, entrypoint, MySQL init,
                         and the restore and password scripts the db container runs (MM-10)
backups/                 Where the daily backups land by default (BACKUP_DIR); not committed
storage/app/photos/      The recipe photos, two sizes each (MM-35); not committed, in the backup
resources/views/
  layouts/app.blade.php  The shared shell: head, header, nav, footer
  layouts/kiosk.blade.php The tablet's shell: no chrome, dark, reloads itself after an error (MM-14)
  components/            Blade components (navigation, page-heading, buttons, form fields, panels)
  livewire/              The page templates
routes/web.php           / redirects to /plan; the six nav pages and five editors
routes/console.php       Where scheduled work gets declared
tests/Unit/              No framework, no database. Planning logic goes here
tests/Feature/           Boots the app and hits MySQL
compose.yaml             app, db, scheduler, for development
deploy/                  The home server's stack and its two settings files, as templates (MM-39)
scripts/deploy.sh        Puts a version on the home server, or goes back to one (MM-39)
Makefile                 The wrappers listed above
```

**`/plan` is the page the household lives in.** It shows one shopping window — each
night's date, cook, time available, dinner and kid off-ramp — and under it the
grocery list with checkboxes that both phones share. A night can be re-rolled,
locked, given a dinner by hand, handed to a different cook for that date only or
marked a night off; a night that has gone by is read-only. It refreshes itself
every ten seconds, so the other phone's ticks arrive without a reload.

**`/dashboard` is the page the tablet keeps open** (MM-14, MM-36). Tonight with its
photo, today's and tomorrow's jobs as tiles (the shop, prep and thaws, the prep block
and its projects), the week as a photo strip, and badges for the next shop, the prep
block and the freezer, sized for a 1280×800 landscape screen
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

**`make backup` says mysqldump could not run, or was not found.** The image predates
MM-10, which added MySQL's own `mysqldump` to it. `docker compose up -d --build`.

**Saving a recipe photo says the image cannot be read, or the editor has no photo
section.** The image predates MM-35, which added PHP's GD and EXIF extensions (and a
24 MB upload limit) to it. `docker compose up -d --build`.

**Changes to `.env` don't take effect.** `docker compose restart app scheduler` —
and remember compose itself reads `.env` for ports and credentials, so changes
there need `docker compose up -d` again.
