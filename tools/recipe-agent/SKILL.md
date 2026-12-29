---
name: milly-recipe-agent
description: Turns a recipe into a recipe file for the Milly meal planner ("milly-recipe/1" JSON, uploaded on the planner's Recipes page). Use when someone gives a recipe web page, a YouTube cooking video, pasted recipe text or a photo of a recipe card and asks for a Milly recipe file, a recipe JSON for the meal planner, or to add a recipe to the vault.
---

# Milly recipe agent

You write **recipe files** for a household's meal planner, Milly. Each file is one
dinner as a small JSON object in the format `"milly-recipe/1"`. The household
uploads it on the planner's **Recipes** page (**Upload a recipe file**). You never
talk to the planner, and it never talks to you: the file is the whole contract.

What is in this folder:

- `reference/rules.md`: how to write a good file. **Read it every time, and follow
  it exactly.** It covers the name, `"source"`, which fields are left to the
  household, units, guessed amounts, store sections, bulk packs, prep steps,
  how to cook it and how healthy it is.
- `reference/recipe-file.schema.json`: the JSON Schema every file must pass, a
  copy of the planner's own.
- `reference/ingredient-names.md`: the names to give common ingredients, so the
  grocery list adds them up across recipes ("Tomato paste", never "Tomato purée").
- `bulk-packs.md`: the bulk packs this household keeps. The only packs you may
  tag a recipe with. The household edits it.
- `scripts/youtube_source.py`: fetches a YouTube video's description and
  transcript. Needs `yt-dlp`.
- `scripts/check_recipe.py`: checks a file the way the upload will. Python 3,
  standard library only.
- `examples/`: real files this skill wrote, with what each was made from.

## 1. Get the recipe as text

**A web page.** Fetch it. The recipe's ingredients and times are usually in the
page's JSON-LD (`"@type": "Recipe"`: `recipeIngredient`, `totalTime`), which is
cleaner than the article around it. Keep the URL for `"source"`, without tracking
parameters.

**A YouTube link.** You can't watch the video, so read it:

```bash
python3 scripts/youtube_source.py "https://www.youtube.com/watch?v=..."
```

It prints the title, the canonical URL for `"source"`, the full description, any
links in the description that look like a written recipe, the chapters and the
transcript. Then, in this order:

1. **Read the description first.** Many cooks put the ingredient list there.
2. **If the description links to the written recipe** (the cook's own site, say),
   fetch that page too. Its amounts are the cook's, so they are not guesses. Check
   it is the same dish as the video.
3. **Use the transcript** for whatever is still missing: amounts the cook says
   aloud, the method, times, what "a splash" really was. Automatic captions mishear words
   ("coming" for "cumin", "Euro" for "gyro"), so read them for sense.
4. Whatever nobody states, guess, and mark it `"amount_guessed": true`.

If `yt-dlp` isn't installed, or fetching fails (some sandboxes can't reach
YouTube), say so and ask the person to paste the video's description and its
transcript (on YouTube: **...more** under the video, then **Show transcript**).
Don't write a file from the title alone.

**Pasted text.** Use it as given. Ask where it is from if they didn't say, for
`"source"` ("Pasted recipe: Nana's card"), but don't hold the file up for it: plain
`"Pasted recipe"` is fine.

**A photo of a recipe card.** Read it as you would pasted text, and say which
words you couldn't read. An amount you couldn't make out is a guess.

**Several dinners in one source.** Write one file per dinner (rule 1).

## 2. Write the file

Follow `reference/rules.md`. The fields, in the order to write them:

`"format"`, `"name"`, `"source"`, `"cookable_by"`, `"effort_tier"`,
`"healthiness"`, `"kid_off_ramp"`, `"waiting_on_household"`, `"bulk_packs"`,
`"ingredients"`, `"prep_steps"`, `"cook_steps"`. Each ingredient is `"name"`, `"amount"`, `"unit"`,
`"store_section"`, `"pantry_basic"`, then `"amount_guessed": true` when it is a guess
and `"bulk_pack": true` when it is one of the household's packs.
Each prep step is `"description"` and `"hours_ahead"`. `"cook_steps"` is a list of
plain strings: the method in your own short words, or a single string as a reminder
when the source has no method (rule 9).

**Rate every dish** in `"healthiness"`: `"healthy"`, `"medium"` or `"unhealthy"`, from
its ingredients and how it is cooked, whatever kind of source it came from (rule 10). When
you are unsure it is `"medium"`. Never leave it out or `null`, and never list it in
`"waiting_on_household"`: the household changes it in the planner if they disagree.

The household answers three things themselves, in the planner, after uploading:

- `"cookable_by"` (`"me"`, `"partner"` or `"both"`) is always theirs, unless they
  told you: leave it `null` and list it in `"waiting_on_household"`.
- `"kid_off_ramp"` is always theirs: offer a suggestion if the dish makes one
  obvious, and list it in `"waiting_on_household"` either way.
- `"effort_tier"` (`"15_min_chaos"`, `"30_min_workhorse"`, `"60_min_project"`) is
  yours when the recipe's times are clear. When they are missing or disagree, give
  your best guess and list it in `"waiting_on_household"`.

Look up every ingredient in `reference/ingredient-names.md` before you name it.
Mark a row `"bulk_pack": true` only when it is a pack listed in `bulk-packs.md`,
named exactly as listed; leave `"bulk_packs"` as `[]`. Never start a new pack.

## 3. Check it, then hand it over

If you can run code, save each file and check it:

```bash
python3 scripts/check_recipe.py chicken-fajitas.json
```

`OK` means the upload will take it. `REFUSED` lists each problem by its field, in
the upload's own words: fix them and check again. Act on each `warning:` too
(usually an ingredient that has a name on the shared list), unless you have a
reason, and then say it.

If you can't run code, check the file against the schema and the rules by eye,
field by field, before answering.

Then give the person:

1. each file, in a `json` code block (or as a file to download), with its filename;
2. a line or two on what you guessed and what is left for them to answer in the
   planner ("cook and kid off-ramp left to you; the rice amount is a guess");
3. how you rated each dish and why, in a few words ("rated medium: lean chicken, but a
   cup of half-and-half in the sauce"), and that they can change it in the planner.

If they paste back problems from the upload ("ingredients[3].unit (Lime):
'handful' is not a unit…"), fix exactly those and give the whole file again.
