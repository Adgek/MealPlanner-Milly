# MM-5: a recipe can't be saved with nothing in it

**Ticket:** MM-5 — Load our recipes and starting data
**Landed:** 2026-12-06 · **Takes:** about a minute

MM-5 closed without its import. The household's recipes will come in as recipe files
from the recipe agent (MM-32), uploaded on `/recipes` (MM-29). What MM-5 did land is
the household's two answers, recorded in `docs/decisions.md` ("What MM-5 decided"),
and one of them changes the recipe editor.

## How to see it

```sh
cp .env.example .env     # first time only
make up
make fresh
```

1. Open <http://localhost:8000/recipes/new>
2. Name it "Leftovers night".
3. Press **Remove** on the empty ingredient row, then **Add the recipe**.

## Before

The recipe saved with no ingredients. The picker could plan it, and that night added
nothing to the grocery list. Nobody noticed until dinner.

## After

The save is refused, and the page says: "Add at least one ingredient. Something you
already have counts: tick 'Something we probably already have' and it goes under
'Check you have' instead of on the shopping list." The empty list says "A recipe
needs at least one, even if it is only something you already have." Walked on
2026-12-06.

## What it still doesn't do

- Load the household's recipes from a file: MM-29 (upload) and MM-32 (the recipe agent).
- A recipe stored empty before this is not hidden from the picker. The editor asks
  for an ingredient the next time someone saves it.
- Kid foods, kitchen projects and the freezer stash have no import. Type them in on
  `/kid-foods` and `/kitchen`.

## Still needs a person

- [ ] Nothing beyond the walk above. It is the same on a phone; that wasn't checked
  separately.
