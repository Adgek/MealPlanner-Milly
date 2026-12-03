# MM-9: the plan and the list reach the household chat the evening before each shop

**Ticket:** MM-9 — Group chat bot: shopping-day post
**Landed:** 2026-12-03 · **Takes:** about five minutes, and one step only a person can do (Slack)

## How to see it

```sh
cp .env.example .env     # first time only; then set the Slack values, see the last section
make up                  # app, db and scheduler
make fresh               # migrate + seed the defaults and the example recipes (destructive)
```

Then, in order:

1. Preview the post the evening's scheduler would send. It needs no Slack token, saves
   nothing and sends nothing:

   ```sh
   docker compose exec app php artisan milly:post-plan --dry-run
   ```

2. Check the scheduler's entry:

   ```sh
   docker compose exec app php artisan schedule:list
   ```

3. Try to send it now. With the placeholder token from `.env.example`, it says why and stops:

   ```sh
   docker compose exec app php artisan milly:post-plan --now
   ```

4. The twice-run refusal. A shop's post is recorded once it is sent. To see the refusal
   without a real token, this demo writes a "posted" record for the shop on Sun 6 Dec and
   passes a dummy token to that one command, so the record is what refuses. The record is
   deleted afterwards. (The walk below ran exactly these lines.)

   ```sh
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::factory()->posted()->create(["shopping_date" => "2026-12-06"]);'
   docker compose exec -T -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::query()->delete();'
   ```

## What you should see

Step 1, from the seeded example data (the dinners are picked fresh each time, so yours
will differ; the shape does not):

```
   INFO  Preview for the shop on Sun 6 Dec. Nothing was saved and nothing was sent.

Groceries for Sun 6 Dec
Mon 7 Dec to Wed 9 Dec, 3 nights

Dinners
Mon 7 Dec: Quick Pasta (Together, 30-min workhorse)
    Kids: Plain buttered noodles set aside before the sauce.
Tue 8 Dec: Beef Bulgogi (Together, 30-min workhorse)
    Kids: Pull some plain beef and rice out before the sauce goes on.
Wed 9 Dec: White Boy Tacos (Together, 30-min workhorse)
    Kids: Deconstructed: plain beef, cheese and a tortilla, nothing touching.

Dairy
[ ] Cheddar — 200 g (White Boy Tacos)
...
Check you have
[ ] Brown sugar — 2 tbsp (Beef Bulgogi)
...

Plan and ticks: http://localhost:8007/plan
(Opens on home wifi, not on mobile data.)
```

Each night has its cook under the household's own name, its time, and its kid off-ramp,
the same things `/plan` shows. The list is the one `milly:groceries --text` prints, with
the amounts merged and the pantry basics in "Check you have". The link is `APP_URL` plus
`/plan`: `localhost:8000` on a fresh clone, and `localhost:8007` in the walk, whose `.env`
sets `APP_PORT=8007`.

Step 2:

```
  * * * * *  php artisan milly:post-plan ....... Next Due: 54 seconds from now
```

It runs every minute, and decides for itself whether a post is due. It is due the evening
before a shop, at 7:00 pm (`plan_post_time`), until the shop begins.

Step 3, with the placeholder:

```
   ERROR  SLACK_BOT_USER_OAUTH_TOKEN in .env is still the placeholder from .env.example. Paste the Slack bot token there, then run the command again.
```

Exit 1, no stack trace, nothing planned and nothing saved.

Step 4:

```
   ERROR  The plan for the shop on Sun 6 Dec was already posted at Tue 13 Jan, 2:00 pm, so it was not sent again.
```

Exit 1. The `posted_at` in that line is the demo's fixed fixture, not a real post. Nothing
was sent: the refusal happens before any call to Slack. Running `--dry-run` for the same
shop then warns: *"This shop is already posted, so a real send would be refused."*

## What's functional now

- Each evening before a shop, the scheduler posts that shop's plan to the household channel
  once: the nights, the dinners, who cooks, how long they have, each kid off-ramp, a note
  when the planner or a person changed a night, the grocery list with the after-the-shop
  warning if it moved, and a link to `/plan`.
- A second run, a late run, or a retry does not post the shop again.
- A list that cannot be made does not hold back the dinners: the post says so, and the
  page tries again.
- `--dry-run` shows the post; `--now` and `--shopping-date=YYYY-MM-DD` send one by hand.
- A missing or placeholder token, or a channel that is not set, is one sentence, before
  anything is planned or saved.
- Slack's refusals are sentences too: "the bot is not in that channel", and what to do.
- The post time is read from Settings every minute, so changing it needs no restart.

Found and fixed while walking this: `.env.example` had `SLACK_BOT_USER_DEFAULT_CHANNEL=#meal-plan`
unquoted, and dotenv reads `#` as the start of a comment, so the channel came out empty.
It is quoted now, with a comment saying why.

## What it still doesn't do

- **The daily dinner reminder and the prep and thaw nudges** (MM-13). The post only covers
  the shop; nothing goes out on a day that is not the evening before a shop.
- **The kitchen dashboard** (MM-14).
- **An alert when a post never went out** (MM-10). A refusal is retried every minute until the
  shop begins and written to `storage/logs/post-plan.log`, but nothing tells a person.
- **Buttons or replies in the chat**: out of scope, as the ticket says.
- **`--now` on a shopping day that has begun** posts that day's window, which is what
  `milly:plan` plans next. Use `--shopping-date` to name the shop.
- **The link opens on home wifi only** (MM-1). It does not reach a phone on mobile data.
- `milly:groceries --text` still prints without the kid off-ramps; only the post adds them.

## Still needs a person

Nothing here has been posted to a real Slack channel. The check is the household's, and
these are the steps, in order:

- [ ] **Create the Slack app.** At <https://api.slack.com/apps>, create an app, add the
      `chat:write` bot scope under *OAuth & Permissions*, and install it to the workspace.
- [ ] **Put the two values in `.env`.** Paste the Bot User OAuth Token (it starts `xoxb-`)
      into `SLACK_BOT_USER_OAUTH_TOKEN`, and invite the bot to the household channel with
      `/invite @<bot name>`. Quote the channel in `SLACK_BOT_USER_DEFAULT_CHANNEL="#meal-plan"`.
      Set `APP_URL` to the home machine's LAN address, for example
      `http://192.168.1.50:8000`, so the link in the post opens on the household's phones.
- [ ] **Run the send-now command.** `docker compose exec app php artisan milly:post-plan --now`
      sends the next window's plan to the channel. To see the text first, run the same line with
      `--dry-run` (it prints the post and sends nothing). It posts a real message, so point
      `SLACK_BOT_USER_DEFAULT_CHANNEL` at a test channel for the first run, then at the household's. **A send-now uses up that shop's one post.** Once a
      shop is recorded as posted, the scheduler will not post it again, so a test on the upcoming
      shop means no evening post for that shop. To keep that shop's real post, test on a shop the
      household will not use, not on the upcoming one.
- [ ] **Look at the channel.** Check the header, the dinners and each kid off-ramp against
      `/plan`, the list, and that the link opens on a phone on home wifi. Check that a second
      `--now` for the same shop is refused.
- [ ] Check the post's `&`, `<` and `>` text reads plainly in Slack (a dish name with an
      ampersand is the case to look for).
