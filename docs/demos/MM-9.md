# MM-9: the plan and the list reach the household chat the evening before each shop

**Ticket:** MM-9 — Group chat bot: shopping-day post
**Landed:** 2026-12-03 · **Takes:** about five minutes, and one step only a person can do (Slack)

## How to see it

```sh
cp .env.example .env     # first time only; then set the Slack values, see the last section
make up                  # app, db and scheduler
make fresh               # migrate + seed the defaults and the example recipes (destructive)
```

Then, in order. Steps 4 to 6 use the shop the preview names in step 1: it was Sun 6 Dec
(`2026-12-06`) in the walk, so put your own date in. They pass a dummy token to one command
at a time (`-e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy`) so the app gets past "set up
Slack first"; each one is refused, or fails to connect, before anything reaches Slack.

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

4. **Twice-run refusal.** Write a "posted" record for the shop, then try to send it again,
   and try `--resend` on it:

   ```sh
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::factory()->posted()->create(["shopping_date" => "2026-12-06"]);'
   docker compose exec -T -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06
   docker compose exec -T -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06 --resend
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::query()->delete();'
   ```

5. **A post Slack never confirmed, and re-sending it.** Write a claim with no post, the
   state a Slack timeout or a restart halfway leaves. Run the command, then `--resend` and
   answer `no`:

   ```sh
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::factory()->claimed()->create(["shopping_date" => "2026-12-06"]);'
   docker compose exec -T -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06
   docker compose exec -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06 --resend
   docker compose exec -T app php artisan tinker --execute='\App\Models\ShoppingDayPost::query()->delete();'
   ```

6. **Slack can't be reached, so the shop is given back.** Point the command at a proxy that
   doesn't exist, the way a wifi drop looks to it. The connection fails before anything
   leaves the container. Then read the record:

   ```sh
   docker compose exec -T -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy -e HTTPS_PROXY=http://proxy.invalid:3128 -e https_proxy=http://proxy.invalid:3128 app php artisan milly:post-plan --shopping-date=2026-12-06
   docker compose exec -T app php artisan tinker --execute='$r=\App\Models\ShoppingDayPost::query()->first(); echo "claimed_at=".($r->claimed_at ?? "null").PHP_EOL;'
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
Mon 7 Dec: White Boy Tacos (Together, 30-min workhorse)
    Kids: Deconstructed: plain beef, cheese and a tortilla, nothing touching.
Tue 8 Dec: Pupusas (Together, 30-min workhorse)
    Kids: Cheese only, no beans, cut into strips.
...
Dairy
[ ] Cheddar — 200 g (White Boy Tacos)
...
Check you have
...

Plan and ticks: http://localhost:8007/plan
(Opens on home wifi, not on mobile data.)
```

Each night has its cook under the household's own name, its time, and its kid off-ramp,
the same things `/plan` shows. The list is the one `milly:groceries --text` prints. The
link is `APP_URL` plus `/plan`: `localhost:8000` on a fresh clone, and `localhost:8007` in
the walk, whose `.env` sets `APP_PORT=8007`.

Step 2: `* * * * *  php artisan milly:post-plan`. It runs every minute, never two at once,
and decides for itself whether a post is due: from 7:00 pm (`plan_post_time`) the evening
before a shop until the shop's own time (Sunday 10:00).

Step 3: *"SLACK_BOT_USER_OAUTH_TOKEN in .env is still the placeholder from .env.example.
Paste the Slack bot token there, then run the command again."* Exit 1, no stack trace,
nothing planned or saved.

Step 4, both refused, exit 1 (the times are the demo record's fixed fixture):

```
   ERROR  The plan for the shop on Sun 6 Dec was already posted at 2:00 pm on Tue 13 Jan, so it was not sent again.
   ERROR  The plan for the shop on Sun 6 Dec was posted at 2:00 pm on Tue 13 Jan, and Slack confirmed it, so it is not sent again. --resend only sends a post Slack never confirmed.
```

Step 5. The command names the way out, and `--resend` asks before it sends:

```
   ERROR  A post for the shop on Sun 6 Dec was started at 2:00 pm on Tue 13 Jan, and Slack never confirmed it. Look in the channel. If the plan is not there, run: docker compose exec app php artisan milly:post-plan --shopping-date=2026-12-06 --resend (it asks before it sends).

   WARN  Slack never confirmed the post for the shop on Sun 6 Dec. Look in the channel first: if the plan is there, sending it again posts it twice.

 Is the plan missing from the channel, so it should be sent again? (yes/no) [no]:
 > no

   INFO  Nothing was sent.
```

(The walk had no terminal, so the answer was piped in:
`echo no | docker compose exec -T -e SHELL_INTERACTIVE=1 -e SLACK_BOT_USER_OAUTH_TOKEN=xoxb-demo-dummy app php artisan milly:post-plan --shopping-date=2026-12-06 --resend`.)
Answering `yes` would send it. With a dummy token Slack would refuse, so that path is in the
tests rather than in this walk. A run with nobody to answer (no terminal, `-n`) sends nothing.

Step 6:

```
   ERROR  Could not reach Slack, so the plan was not posted. The next run tries again. (cURL error 5: Could not resolve proxy: proxy.invalid ...)
claimed_at=null
```

The shop is given back, so the next minute's run sends it when the wifi is back. Before the
review's fix this kept the claim, and the shop was never posted.

## What's functional now

- From the evening before each shop until the shop starts, the scheduler posts that shop's
  plan to the household channel, once: the nights, the dinners, who cooks, how long they
  have, each kid off-ramp, the planner's and the household's notes, the grocery list with
  the after-the-shop warning if it moved, and a link to `/plan`.
- A second run, a late run, or a retry does not post the shop again. If the machine was off
  in the evening, the post still goes out on the morning of the shop, before the shop.
- If Slack can't be reached (the wifi is down, DNS fails, the connection is refused),
  nothing was sent and the next minute tries again. If Slack took the request and never
  answered, the app can't know whether the post landed, so it does not guess: it names the
  `--resend` command, which asks first and never re-sends a confirmed post.
- A list that cannot be made does not hold back the dinners. A post too long for one Slack
  message is cut and points at the plan.
- A dish name or note cannot ping the channel: `@channel`, `@here` and `@everyone` are
  neutralised.
- `--dry-run` shows the post; `--now` and `--shopping-date=YYYY-MM-DD` send one by hand.
- A missing or placeholder token is one sentence, before anything is planned or saved, and
  so is each Slack refusal.
- The post time and the shopping times are read from Settings every minute: no restart.

Found and fixed while walking this: `.env.example` had `SLACK_BOT_USER_DEFAULT_CHANNEL=#meal-plan`
unquoted, and `.env` reads `#` as a comment, so the channel came out empty. It is quoted now.

## What it still doesn't do

- **The daily dinner reminder and the prep and thaw nudges** (MM-13).
- **The kitchen dashboard** (MM-14).
- **An alert when a post never went out** (MM-10). A refusal, or a post waiting on `--resend`,
  is retried or repeated every minute until the shop and written to
  `storage/logs/post-plan.log`, but nothing tells a person.
- **Buttons or replies in the chat**: out of scope, as the ticket says.
- **`--now` on a shopping day before the shop** posts that day's window, which is what
  `milly:plan` plans next. Use `--shopping-date` to name the shop.
- **The link opens on home wifi only** (MM-1).
- `milly:groceries --text` still prints without the kid off-ramps; only the post adds them.

## Still needs a person

Nothing here has been posted to a real Slack channel. The check is the household's, and
these are the steps, in order:

- [ ] **Create the Slack app.** At <https://api.slack.com/apps>, create an app, add the
      `chat:write` bot scope under *OAuth & Permissions*, and install it to the workspace.
- [ ] **Put the two values in `.env`.** Paste the Bot User OAuth Token (it starts `xoxb-`)
      into `SLACK_BOT_USER_OAUTH_TOKEN`, and invite the bot to the channel with
      `/invite @<bot name>`. Quote the channel in `SLACK_BOT_USER_DEFAULT_CHANNEL="#meal-plan"`.
      Set `APP_URL` to the home machine's LAN address, for example
      `http://192.168.1.50:8000`, so the link in the post opens on the household's phones.
- [ ] **Run the send-now command.** `docker compose exec app php artisan milly:post-plan --now`
      sends the next window's plan to the channel. To see the text first, run the same line with
      `--dry-run` (it prints the post and sends nothing). It posts a real message, so point
      `SLACK_BOT_USER_DEFAULT_CHANNEL` at a test channel for the first run, then at the household's.
      **A send-now uses up that shop's one post.** Once a shop is recorded as posted, the
      scheduler will not post it again, so a test on the upcoming shop means no evening post for
      that shop. To keep that shop's real post, test on a shop the household will not use.
- [ ] **Look at the channel.** Check the header, the dinners and each kid off-ramp against
      `/plan`, the list, and that the link opens on a phone on home wifi. Check that a second
      `--now` for the same shop is refused.
- [ ] Check that a dish name with `&` reads plainly in Slack, and that one with `@here` in it
      notifies nobody.
- [ ] The `--resend` "yes" path against real Slack: it is covered by tests with Slack faked,
      but no real post has been re-sent.
