<!--
  Copy this to docs/demos/MM-<id>.md and fill it in. Delete the comments and any
  heading you genuinely don't need. One page is the budget.

  The rule behind it is in AGENTS.md, "Every ticket ends with something to demo".
  Walk your own steps before you commit them.
-->

# MM-\<id>: \<what the household can do now, in their words>

**Ticket:** MM-\<id> — \<title>
**Landed:** \<YYYY-MM-DD> · **Takes:** \<about two minutes>

## How to see it

<!-- Exact and copy-pasteable. Assume the reader has Docker and nothing else, and
     has not looked at this app in a month. -->

```sh
cp .env.example .env     # first time only
make up                  # app, db and scheduler
make fresh               # migrate + seed the defaults and the example recipes (destructive)
```

Then:

1. Open <http://localhost:8000/plan>
2. \<click this>
3. \<then this>

<!-- For a command rather than a page, give the line and say what it prints:

```sh
docker compose exec app php artisan milly:plan --seed=42
```
-->

## What you should see

<!-- Concrete, from the seeded data: real recipe names, real dates, real counts.
     "Four nights, Thu–Sun, each with a cook and a dinner" beats "the plan appears".
     Note anything that looks wrong but isn't — two lines for one ingredient, say. -->

## What's functional now

<!-- The flow from AppPlan.md that works today and didn't before. -->

-

## What it still doesn't do

<!-- The honest edges, so a demo doesn't walk into one. Name the ticket for each. -->

- \<…> (MM-\<id>)

## Still needs a person

<!-- Anything a container can't see: a real phone, the kitchen tablet, a Slack post
     landing in the actual group chat. Tick what you did check; leave the rest open
     and say why you couldn't. -->

- [ ] \<…>

<!--
  FOR A FIX WITH NO NEW SCREEN (a bug, a constraint, a refactor), swap
  "What you should see" for a before-and-after a person can watch:

  ## Before

  \<the command or the click, and the wrong thing it did — the duplicate checkbox,
   the time the picker never used, the silent rollback>

  ## After

  \<the same steps, and what happens instead>
-->
