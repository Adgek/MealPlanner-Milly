---
title: "Portion control in Milly"
subtitle: "Status: approved by the household"
date: 2026-12-27
---

This is the result of the MM-43 kickoff. The household asked for a setting for portion
control, and this page says what was decided and why.

## The decision

For now, Milly does no portion control in the literal sense. She doesn't count
calories, size plates or scale the shopping. Instead, every recipe is rated **healthy,
medium or unhealthy**, and Milly avoids planning unhealthy dinners back to back. The
household can still choose any dinner for any night, and Milly warns when that puts
unhealthy dinners in a row.

## How the household got there

The request covered several things: sometimes cooking far too much or too little,
wanting to count calories, wanting to know how much to put on each adult's plate, and
wanting to set aside leftovers for lunch. The kids' plates were never part of it.
Plate sizes would have depended on a calorie goal for each adult that steps down over
the weeks, so the kickoff looked into that (see "Research kept for later").

The household then decided this was too much to take on before using the meal planning
itself, and proposed the rating as a smaller start.

## First version

| What | Why | Ticket |
|---|---|---|
| Rate a recipe healthy, medium or unhealthy on its edit page, and see the rating on the recipe list | The planner needs to know which dinners are unhealthy, and the household decides what counts | MM-46 |
| The recipe agent rates every recipe it writes, including from YouTube, and the upload saves that rating | Most new recipes come in this way, and rating each by hand would get tedious. The household can change it | MM-47 |
| Milly avoids a second unhealthy dinner in a row, with a setting for how many are allowed | This is the thing the household asked for | MM-48 |
| A warning on the plan page when unhealthy dinners land in a row anyway | The household wants to be told, not stopped | MM-49 |

MM-46 comes first. MM-47 and MM-48 each need only MM-46. MM-49 needs MM-48.

### The rules

- **It is a strong preference, not a ban.** Milly leaves out an unhealthy dinner that
  would go over the limit as long as anything else fits the night. If nothing else
  fits, she plans it anyway. A strict rule would leave some nights with no dinner,
  most likely a solo night with few quick recipes to choose from.
- **"In a row" means consecutive nights,** counted across a shopping day as well.
- **Healthy and medium are only labels.** Milly doesn't prefer one over the other.
- **A recipe with no rating counts as medium.** It shows "Not rated yet" until somebody
  rates it. The recipes already in the vault all start this way.
- **Freezer meals and nights off are not rated and never count as unhealthy.** Milly may
  therefore use a freezer meal to avoid a second unhealthy night.
- **The household's own picks always stand.** They count towards the run, and Milly
  warns about them, but she never refuses or changes them.

### Recipes with no servings

No recipe says how many people it feeds, and that stays true. The grocery list goes on
buying exactly what each recipe says.

### Settings

| Setting | Starts at | What it does |
|---|---|---|
| Unhealthy dinners in a row | 1 | How many Milly allows before she looks for something else. 0 turns off both the rule and the warning |

The rating itself belongs to each recipe, so it is not a setting.

## A worked example

The planner rule isn't built yet, so this example was worked out by hand from the rules
above, using the recipes that come with `make fresh`. The ratings are made up for the
example.

| Recipe | Rating | Time |
|---|---|---|
| Quick Pasta | unhealthy | 15 min |
| Pupusas | unhealthy | 15 min |
| White Boy Tacos | unhealthy | 30 min |
| Beef Bulgogi | medium | 30 min |
| Chili | healthy | 60 min or more |

The shop is on Sunday, both adults cook together each night with 30 minutes, and Quick
Pasta is locked on Monday. Chili never fits, because it needs an hour.

| Night | What fits | What Milly does |
|---|---|---|
| Monday | Locked | Keeps Quick Pasta, which is unhealthy |
| Tuesday | Pupusas, White Boy Tacos, Beef Bulgogi | Plans Beef Bulgogi, because the other two would be a second unhealthy dinner in a row |
| Wednesday | Pupusas, White Boy Tacos | Plans Pupusas. Tuesday wasn't unhealthy, so the health rule has no objection to either. The tacos are left out by the older rule about raw ground beef, which keeps for 2 days after the shop |

If Beef Bulgogi were not in the vault, Tuesday would still get Pupusas or the tacos, and
the plan page would warn that it is the second unhealthy dinner in a row.

The ticket asked for an example with servings and scaled grocery lines. The decision
dropped both, so the grocery lines here are the same as today's: Beef Bulgogi still
adds 1 lb of ground beef.

## Later

| Idea | What would make it worth doing |
|---|---|
| Servings on a recipe, and a grocery list scaled to the household | Dinners keep coming out too big or too small. This has to come before the next two |
| Planned leftovers for lunch, on recipes that suit it | The household wants to count on them when planning |
| How much to put on each adult's plate, from a daily calorie goal | The household starts working towards a calorie goal. Recipes need servings and calories first |

Scaling the shopping raises questions nobody has answered yet: half an egg, bulk packs
split across two dinners, freezer meals and kitchen projects, amounts with no number,
and a list that is already partly ticked.

## Out

| Idea | Why |
|---|---|
| Milly working out a weight-loss plan from weight, height and age | The NIH Body Weight Planner already helps with this. It would also put health data in an app with no login |
| Blocking an unhealthy dinner | The household wants a warning only |
| Rating freezer meals | Not needed for a first version. Worth another look if the stash fills with unhealthy meals |

## Known limits

- Milly fills nights in date order and doesn't go back to change an earlier one, so she
  can use up the only healthy option before the night that needed it.
- The agent's rating is a judgement from the ingredients, not a calculation.
- With few healthy or medium recipes that fit a short night, the rule can't do much. The
  warnings will show whether that happens often.

## Research kept for later

Looked up on 2026-12-27, for when calorie goals come back. This is general guidance,
not medical advice.

- **Size of the cut.** The NHS suggests eating
  [around 600 calories a day less](https://www.nhs.uk/better-health/lose-weight/calorie-counting/).
  Standard diets cut 500 to 750 a day, which usually means
  [1,200 to 1,500 a day for women and 1,500 to 1,800 for men](https://pmc.ncbi.nlm.nih.gov/articles/PMC6163457/).
  Going from 2,500 to 1,500 would be a cut of 1,000.
- **Pace.** The CDC says people who lose
  [about 1 to 2 pounds a week](https://www.cdc.gov/healthy-weight-growth/losing-weight/index.html)
  are more likely to keep the weight off. The search found no study that tested stepping
  a target down week by week.
- **Dinner's share.** The UK rule of thumb is
  [30% of the day's calories](https://www.gov.uk/government/news/behind-the-headlines-calorie-guidelines-remain-unchanged),
  so about 570 on a day of 1,900.
- **Setting a goal.** The [NIH Body Weight Planner](https://www.niddk.nih.gov/bwp) is a
  free tool that uses weight, height, age and activity. It isn't meant for anyone under 18,
  pregnant or breastfeeding, and it says to ask a health care provider about specific
  health questions.
- **Calories for a recipe.** Recipe websites have a
  [standard format for publishing nutrition](https://schema.org/NutritionInformation) that
  the recipe agent could read. The US government's
  [FoodData Central](https://fdc.nal.usda.gov/api-guide) has free, public-domain data for
  single ingredients.
