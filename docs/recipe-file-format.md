# The recipe file format (`milly-recipe/1`)

A **recipe file** is one recipe as a small JSON file. The household's recipe agent, in
their own Claude, writes it from a web page, a video or a recipe card (MM-32). The
**Upload recipe** button on `/recipes` reads it and saves it (MM-29). The app never
calls the agent, and the agent never calls the app. This page and the schema are
everything they share.

- **The schema:** [`docs/recipe-file.schema.json`](recipe-file.schema.json) (JSON
  Schema 2020-12). It is generated from the app's own rules with `php artisan
  milly:recipe-schema`, so it is never edited by hand. The agent carries a
  byte-for-byte copy.
- **Examples that upload:** [`docs/examples/recipe.json`](examples/recipe.json) has
  every field filled in. [`docs/examples/recipe-from-a-video.json`](examples/recipe-from-a-video.json)
  leaves some fields to the household and marks guessed amounts.
- **In the app:** `/recipes/file-format` shows this page, with download buttons for
  the schema and both examples.

## The fields

One JSON object per file. Fields not listed here are refused, so a typo like
`"ammount"` is reported, not silently dropped. A list with nothing in it is `[]`
or left out, never `null`. Text is measured as written, spaces at the ends
included. A name (the recipe's, an ingredient's, a pack's) is one line: it must
have a visible character and no control characters, so a name that is only a
no-break space, or that holds a tab or a newline, is refused.

| Field | Required | What it holds |
|---|---|---|
| `format` | yes | Always `"milly-recipe/1"`. |
| `name` | yes | What the household calls the dinner, at most 120 characters. One name is one recipe in the vault (see "Uploading" below). |
| `source` | no | Where the recipe came from: the page's URL, `"YouTube: <url>"`, or a note like `"Grandma's card"`. At most 500 characters. |
| `cookable_by` | yes, unless waiting | Who will cook it: `"me"`, `"partner"` or `"both"`. |
| `effort_tier` | yes, unless waiting | How much cooking it is: `"15_min_chaos"`, `"30_min_workhorse"` or `"60_min_project"`. |
| `kid_off_ramp` | no | How to adapt it for the kids, at most 1000 characters. |
| `waiting_on_household` | no | A list of fields only the household can answer: any of `"cookable_by"`, `"effort_tier"`, `"kid_off_ramp"`. |
| `bulk_packs` | no | A list of bulk-pack names this recipe draws on that no ingredient row is named like, e.g. `["Ground beef"]` for a recipe whose row is "Lean ground beef". Usually `[]`: mark the row with `"bulk_pack": true` instead (below). |
| `ingredients` | yes, at least one | A list of ingredient objects (below), at most 80. |
| `prep_steps` | no | A list of prep-step objects (below), at most 20, in order. |

**An ingredient** has these keys. All but the two marked optional must be present;
`amount`, `unit` and `store_section` may be `null`.

| Key | What it holds |
|---|---|
| `name` | The ingredient as it goes on the grocery list, e.g. `"Ground beef"`. At most 120 characters. |
| `amount` | A number greater than 0 with at most two decimal places, at most 999999.99. `null` for something nobody measures. |
| `unit` | One of the units below, spelled exactly as shown. `null` exactly when `amount` is `null`. |
| `store_section` | The aisle, e.g. `"Produce"`. At most 60 characters, or `null` if unsure. |
| `pantry_basic` | `true` for something the household probably already has (salt, oil, rice, spices); it is listed under "Check you have" instead of on the shopping list. Otherwise `false`. |
| `amount_guessed` | Optional. `true` when the amount is a guess, e.g. a video that never says how much. Only allowed when there is an amount. |
| `bulk_pack` | Optional. `true` when this row is a bulk pack: bought in a family pack and split between two dinners. The pack is named like the row. `false` or left out otherwise. |

**A prep step** is something that has to happen *before* the night's cooking: soaking,
marinating, thawing, an overnight dough. The app keeps no cooking method, so don't
write the recipe's ordinary steps here.

| Key | What it holds |
|---|---|
| `description` | What to do, e.g. `"Soak the beans"`. At most 255 characters. |
| `hours_ahead` | A whole number of hours before dinner that it starts: 0 for the night of, 24 for the night before, at most 168 (a week). |

## Allowed values

**Cooks (`cookable_by`).** The app has two cooks, named in Settings: `"me"` is the
first one and `"partner"` the second. `"both"` means either of them. On a night when
one of them cooks alone, the app only picks recipes tagged for that person or for
`"both"`. A recipe page can't know any of this, so an agent leaves it to the
household.

**Effort tiers (`effort_tier`)**, matched against how much time a night has:

| Value | Means |
|---|---|
| `15_min_chaos` | About 15 minutes of hands-on time on the night. Quick staples, or something mostly made ahead. |
| `30_min_workhorse` | About 30 minutes. A standard weeknight meal. |
| `60_min_project` | 60 minutes or more. Cooking for when there is time. |

**Units (`unit`).** Spell them exactly like this:

`g`, `kg`, `oz`, `lb`, `ml`, `l`, `tsp`, `tbsp`, `cup`, `count`, `clove`, `slice`,
`bunch`, `head`, `stalk`, `can`, `jar`, `bottle`, `tub`, `packet`, `bag`, `box`, `loaf`

Use `count` for things you count ("3 onions" is `3`, `"count"`). The grocery list only
adds two amounts together when the units are spelled the same, and it never
converts, so `1 lb` and `500 g` stay two lines. That's why the list is closed. Anything
that isn't measured ("salt to taste", "a handful of herbs") gets `null` for both amount
and unit. If it has to be bought, give it a buyable amount instead, like 1 `bunch`.

**Store sections (`store_section`)** are free text, because they depend on the
household's shop. The app starts with `Produce`, `Meat`, `Dairy`, `Pantry` and
`Dry goods`. `Seafood`, `Bakery` and `Frozen` are good additions. When you upload, a
section matches one the household already uses, ignoring case, and takes that
spelling. So `"produce"` lands under `Produce`.

**Bulk packs** are shared ingredients bought in bulk and split between two dinners,
so the planner can pair them ("use half, keep the rest raw for Tuesday"). Mark the
ingredient row with `"bulk_pack": true`: the pack is named like the row, the way the
recipe editor's "Bulk pack" box on a row works. Then the grocery list labels that
line with both nights. Two rows of one name (in two units) are one pack.

`bulk_packs` is for the rare pack no row is named like. The recipe's packs are the
marked rows and `bulk_packs` together, each pack once, so a row that is both marked
and listed is one pack. Files written before `bulk_pack` existed list their packs in
`bulk_packs`, and still upload as they did.

On upload a pack's name matches an existing pack, ignoring case and accents. A new
name creates a pack that keeps as long as the Settings default says.

## Things the household must answer, and guesses

- **`waiting_on_household`** lists the fields the file can't know. Such a field can
  be `null` or left out. If it does have a value, that value is kept as a suggestion.
  The upload saves the recipe, opens it in the editor with those fields marked, and
  the planner does not choose it until the household has saved it there. A
  `cookable_by` or `effort_tier` with no value is refused unless it is listed here.
- **`amount_guessed: true`** marks a guessed amount. It is shown beside the amount in
  the editor, and the recipe waits for the household the same way.

## What the upload also checks

The schema says almost everything. The upload also refuses four things a JSON Schema
can't express:

- an amount with more than two decimal places (`1.005`);
- the same ingredient in the same unit twice on one recipe, ignoring case. Put the
  whole amount on one row. Two different units, like `2 clove` and `1 tbsp` of
  garlic, are fine;
- the same bulk pack named twice in `bulk_packs`, ignoring case and accents (a
  marked row that `bulk_packs` also lists is fine: it is one pack);
- a new bulk pack when the household already keeps 60, which is the most the Bulk
  ingredients page allows.

## Uploading

On `/recipes`, under **Upload a recipe file**, choose the `.json` file and press
**Upload recipe**. What can happen:

- **It's saved.** You go back to the list, which now shows the recipe. If the file
  left something to the household, you go to the recipe's editor instead, with those
  fields marked. Fill them in and save.
- **It's refused.** Nothing is saved. Every problem is listed at once, each starting
  with the field as the file spells it (counting from 0, as JSON does):

  ```
  Chicken Fajitas was not saved. The file has 2 problems:
  effort_tier: "45_min" is not an effort tier. Use "15_min_chaos", "30_min_workhorse" or "60_min_project".
  ingredients[3].unit (Lime): "handful" is not a unit. Use one of: g, kg, oz, lb, …
  ```

  Fix the file, or paste the lines back to the agent and ask it to correct them.
- **The name is already in the vault.** This compares names ignoring case, and
  includes recipes taken out of the vault. Nothing is saved until you choose:
  - **Replace it with this file.** The same recipe is kept, so its cooking history,
    the nights it is planned on, its name and whether it is in the vault don't
    change. Its fields, ingredients, prep steps and bulk packs come from the file,
    and a night it is planned on buys the new ingredients. A field the file leaves
    to the household keeps your answer if you have saved the recipe since it was
    last asked. One you never got to is asked again. A file with no `source` keeps
    the recipe's. If the recipe has been renamed or deleted since you were asked,
    nothing is replaced: upload the file again.
  - **Save as a different recipe** under another name.
  - **Cancel.**

Uploading never deletes a recipe or a bulk pack.

## A complete example

This is [`docs/examples/recipe.json`](examples/recipe.json), and it uploads as it is:

```json
{
    "format": "milly-recipe/1",
    "name": "Chicken Fajitas",
    "source": "https://www.example.com/recipes/chicken-fajitas",
    "cookable_by": "both",
    "effort_tier": "30_min_workhorse",
    "kid_off_ramp": "Take some chicken out before the peppers go in; plain chicken, cheese and a warm tortilla.",
    "waiting_on_household": [],
    "bulk_packs": [],
    "ingredients": [
        { "name": "Chicken thighs", "amount": 1.5, "unit": "lb", "store_section": "Meat", "pantry_basic": false, "bulk_pack": true },
        { "name": "Bell pepper", "amount": 3, "unit": "count", "store_section": "Produce", "pantry_basic": false },
        { "name": "Onion", "amount": 1, "unit": "count", "store_section": "Produce", "pantry_basic": false },
        { "name": "Lime", "amount": 2, "unit": "count", "store_section": "Produce", "pantry_basic": false },
        { "name": "Flour tortillas", "amount": 8, "unit": "count", "store_section": "Bakery", "pantry_basic": false },
        { "name": "Sour cream", "amount": 1, "unit": "tub", "store_section": "Dairy", "pantry_basic": false },
        { "name": "Chili powder", "amount": 2, "unit": "tsp", "store_section": "Pantry", "pantry_basic": true },
        { "name": "Cumin", "amount": 1, "unit": "tsp", "store_section": "Pantry", "pantry_basic": true },
        { "name": "Olive oil", "amount": 2, "unit": "tbsp", "store_section": "Pantry", "pantry_basic": true },
        { "name": "Salt", "amount": null, "unit": null, "store_section": null, "pantry_basic": true }
    ],
    "prep_steps": [
        { "description": "Marinate the chicken in lime, oil and spices", "hours_ahead": 4 }
    ]
}
```

## Instructions for the recipe agent

Paste this block into your Claude project's instructions as it is. Add
`recipe-file.schema.json` to the project's files too. Then give Claude a recipe page,
pasted text or a video's transcript and description, and ask for the recipe file.

~~~text
You turn one recipe into one recipe file for our household meal planner. The file is
JSON in the format "milly-recipe/1". The attached recipe-file.schema.json is the exact
contract: the file you give back must be valid against it. Rules:

1. Output only the JSON object, in one ```json code block, nothing else in the block.
   Suggest a filename like chicken-fajitas.json. Use 4-space indentation.
2. "format" is always "milly-recipe/1". "name" is the dish's usual short name
   ("Chicken Fajitas", "Chilli con Carne", not "The Best Easy Fajitas Ever"). "source"
   is the page URL, or "YouTube: <video URL>" for a video, or a short note if neither.
3. Never invent what only we know. "cookable_by" (who of us cooks it: "me",
   "partner" or "both") is ours: set it to null and list "cookable_by" in
   "waiting_on_household", unless I told you. "kid_off_ramp" (how to adapt it for our
   kids) is ours too: write one short practical suggestion if the dish makes it
   obvious, otherwise null, and either way list "kid_off_ramp" in
   "waiting_on_household".
4. "effort_tier" is the whole time on the night, from starting to cook to food on
   the table, simmering, baking and resting included (what is done ahead in
   "prep_steps" is not): "15_min_chaos" (about 15 minutes), "30_min_workhorse" (about
   30), "60_min_project" (60 or more). Judge it from the recipe's own times; between
   two tiers, take the longer one. If the recipe gives no times, or they are unclear,
   give your best guess AND list "effort_tier" in "waiting_on_household".
5. "ingredients": everything to buy or check for, at least one. Each row has all of
   "name", "amount", "unit", "store_section", "pantry_basic".
   - "name" is the plain shopping-list name, without brand, size or preparation:
     "Diced tomatoes", not "Mutti chopped tomatoes (400g can)"; "Onion", not "1
     large onion, diced". Where the recipe offers a choice ("hot chilli powder, or
     mild"), take the first. Use North American grocery names ("Ground beef" for minced
     beef, "Sour cream" for soured cream). Call the same thing by the same name in
     every recipe, so our grocery list can add them up.
   - "unit" must be one of: g, kg, oz, lb, ml, l, tsp, tbsp, cup, count, clove,
     slice, bunch, head, stalk, can, jar, bottle, tub, packet, bag, box, loaf.
     Spelled exactly so. Use "count" for things you count ("3 onions"). Something
     bought in a can, jar, bottle or packet is counted in those ("400g can chopped
     tomatoes" is 1 "can"). Otherwise keep the recipe's own unit where it is on the
     list, or pick the unit you would buy it in. Never output a unit that is not on
     the list ("handful", "pinch", "dash", "piece", "to taste" are not units).
   - "amount" is a number above 0 with at most two decimals (1.5, not "1 1/2").
     Use the recipe's quantities for its own servings; do not scale.
   - Something nobody measures ("salt to taste", "oil for frying"): "amount" null and
     "unit" null. Amount and unit are both set or both null. Seasoning that only the
     method mentions (salt, pepper) is still a row, like that. Water never is.
   - Things the recipe lists "to serve" are ingredients. If it gives no amount, give
     a buyable one (1 tub of sour cream) with "amount_guessed": true, or null/null for
     a pantry basic like rice.
   - If the source does not say how much and you had to guess (common in videos),
     give your best guess and add "amount_guessed": true to that row. Never present
     a guess as fact.
   - "bulk_pack": true only on the row of a bulk pack (rule 6). Leave it out on
     every other row.
   - "pantry_basic": true for things a home kitchen usually has: salt, pepper,
     oils, vinegar, dried spices, flour, sugar, rice, dried pasta, stock, soy sauce.
     Otherwise false.
   - "store_section": one of Produce, Meat, Seafood, Dairy, Bakery, Frozen, Pantry
     (cans, jars, sauces, oils, spices, stock), Dry goods (rice, pasta, flour, grains,
     dried beans), or null if unsure.
   - One row per ingredient and unit: never list the same ingredient in the same unit
     twice. Merge amounts instead (a recipe that uses butter twice gets one row).
   - Garnishes and optional extras only if the recipe treats them as part of the dish.
6. Bulk packs: only a main protein we would buy in a family pack and split between
   two dinners (ground beef, chicken thighs, pork shoulder). Mark its ingredient row
   with "bulk_pack": true; the pack takes the row's plain name from rule 5 ("Ground
   beef"). Most recipes have one or none. Leave "bulk_packs" as [].
7. "prep_steps": only what must start BEFORE the night's cooking: soaking beans,
   marinating for more than 30 minutes, thawing, an overnight rise. "hours_ahead" is a
   whole number of hours before dinner it starts (24 = the night before, at most 168).
   Do not copy the method; we keep the source for that. Most recipes have [].
8. No other fields than the schema's. Before answering, check the file against the
   schema and these rules. If the recipe is missing or unreadable, say so instead of
   making one up.
~~~

## Changing the format

- **The schema is generated.** Change a bound in `App\Vault\RecipeRules` or a list in
  `App\Vault\RecipeFile\RecipeFileFormat`, then run `php artisan milly:recipe-schema`
  (`make recipe-schema`) and commit the regenerated `docs/recipe-file.schema.json`
  in the same commit. `RecipeFileSchemaTest` fails until you do.
- **The app moves first, and the agent's copy follows in the same commit.** Objects
  are closed: the schema has `additionalProperties: false`, and the upload refuses
  a field it doesn't know. So a field is only added to the agent's copy (MM-32) in
  the commit that teaches the app to read it, and MM-32's contract tests fail when
  the two copies differ. An agent copy newer than the app is therefore something
  the household would only meet by updating one without the other. The upload
  then says exactly which field it doesn't know, and updating the app fixes it.
- **The format name changes only when an old file would be wrong.** Adding an
  optional field keeps `milly-recipe/1`, because every file written before still
  uploads. Renaming, removing or newly requiring a field, or dropping an allowed
  value, moves the format to `milly-recipe/2`, and the app should go on reading
  `/1` files. So `/1` names a family of schemas that only ever grow: a file valid
  against an older `/1` schema is valid against every newer one.
- **The bulk mark per ingredient row (MM-28)** was the first such addition: the
  optional `"bulk_pack": true` on an ingredient object, meaning "this row is a bulk
  pack named like the row". `bulk_packs` at recipe level stays valid, and the
  recipe's packs are the two together. The format stayed `milly-recipe/1`. See
  `docs/decisions.md`, "What MM-28 added".
