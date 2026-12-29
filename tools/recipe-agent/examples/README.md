# Examples

Real recipe files this skill wrote, each from a real input, following `SKILL.md`
and `reference/rules.md` as they are in this folder. Each one passes
`scripts/check_recipe.py`, and the meal planner's test suite uploads each one
through the app's own validator, so they double as the contract's test cases.

The household picked the video and the web page. For the pasted recipe they asked
for a typical family recipe, so that text was written for the test. All were made
on 12 Dec 2026 (MM-32).

| File | Made from | What the agent had to decide |
|---|---|---|
| `steak-gyros.json` | YouTube: [Healthy Weeknight Meals Done In 30 Minutes](https://www.youtube.com/watch?v=_f4ArgoSmoM) (Joshua Weissman), the first of its three dinners | The description has no ingredients but links the written recipe ([joshuaweissman.com](https://www.joshuaweissman.com/post/healthyweeknightmeals)); its amounts match the transcript, so none is a guess. The garlic sauce and cucumber salad belong to the gyros. "4 oz (113g)" takes the first unit. |
| `chicken-tikka-masala.json` | The same video, the second dinner | Garlic in the marinade and the sauce is one row (8 cloves), cumin likewise (2.5 tsp). Two knobs of ginger are 1 count. "6 cups steamed jasmine rice" is 2 cups to buy, and the cilantro garnish 1 bunch, both marked guessed. Overnight marination is optional, so it isn't a prep step. The household keeps no chicken pack, so no bulk pack, even though the alfredo uses chicken breasts too. |
| `cauliflower-chicken-alfredo.json` | The same video, the third dinner | Named for its cauliflower sauce (the household's call), so a classic alfredo can come in under its own name. The video says under 30 minutes, the written recipe 10 + 30, so the effort tier is a guess left to the household. Parmigiano Reggiano is "Parmesan", skim milk "Milk", unsalted butter "Butter" (the shared names). |
| `carlas-tomato-soup.json` | Web page: [Carla's Tomato Soup](https://www.bonappetit.com/recipe/carlas-tomato-soup) (Bon Appétit), read from its JSON-LD | No times given, but the steps add up to 20 + 1 + 25–35 minutes plus blending and frying bread: an hour. The tracking parameter (`srsltid`) is dropped from the source. "San Marzano" tomatoes are "Whole peeled tomatoes". |
| `nanas-shepherds-pie.json` | Pasted text: [`inputs/nanas-shepherds-pie.txt`](inputs/nanas-shepherds-pie.txt), a typical family recipe in UK wording | Beef mince is "Ground beef", and its row is marked `"bulk_pack": true` because the household keeps that pack (`bulk-packs.md`), tomato purée "Tomato paste", plain flour "All-purpose flour", Worcester sauce "Worcestershire sauce". "A handful", "a knob", "a splash" are guessed amounts, marked. "Can be made the day before" is optional, so no prep step. |

Every file leaves `cookable_by` and `kid_off_ramp` to the household (rule 4).

`cook_steps` (rule 9) were added on 28 Dec 2026 (MM-50) from the same sources, in short
words. The tikka masala's written recipe stops at blending the sauce, so its last two steps
are from the video's transcript.

`healthiness` (rule 10) was added on 28 Dec 2026 (MM-47):

| Dish | Rated | Why |
|---|---|---|
| Steak Gyros | medium | Lean steak and a fresh salad, but 4 oz of feta in the sauce for two pitas |
| Chicken Tikka Masala | medium | Lean chicken, yogurt and tomatoes, but a cup of half-and-half in the sauce |
| Cauliflower Chicken Alfredo | healthy | Lean chicken, and the sauce is a head of cauliflower, with half a cup of cheese and no cream |
| Carla's Tomato Soup | medium | Mostly vegetables, but 6 tbsp of oil and 3 of butter, and fried bread |
| Nana's Shepherd's Pie | medium | Beef, potato and vegetables, with some butter and cheese |
