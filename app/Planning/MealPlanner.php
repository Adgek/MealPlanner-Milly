<?php

namespace App\Planning;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Enums\NightSelection;
use App\Grocery\GroceryListBuilder;
use App\Kitchen\KitchenProjects;
use App\Kitchen\ProjectCard;
use App\Models\FreezerItem;
use App\Models\MealHistoryEntry;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\Exceptions\PlanningException;
use App\Settings\HouseholdSettings;
use App\Support\DatabaseErrors;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The meal picker, as the rest of the app uses it.
 *
 * Everything other tickets need is here, and the rules themselves are not: this
 * class reads Settings, loads the vault, writes the plan and keeps the freezer
 * count honest, while NightPicker and WindowPicker decide what dinner is from
 * plain values. That split is what lets every rule be unit-tested without a
 * database (AGENTS.md).
 *
 * The five functions the other tickets call:
 *
 *   planWindow()    plan a window, saving it (MM-7 grocery list, MM-9 the post)
 *   rerollNight()   roll one night again (MM-8's re-roll button)
 *   lockNight() / unlockNight()
 *   chooseMeal()    swap in a particular recipe or freezer meal by hand
 *   setOverride()   change who cooks or how long they have, for one date only
 *
 * Plus the two that keep the data true: previewWindow() for a dry run, and
 * recordPastNightsAsCooked() for meal history.
 *
 * Every one of those that can change what is for dinner also makes the grocery
 * list again (MM-7), because "the list matches the plan" is a property of the
 * app rather than something each caller has to remember. It does so after the
 * change is saved, never inside it, so a list that cannot be made cannot undo the
 * dinner (MM-24) — see keepGroceriesInStep(). The list reconciles rather than
 * being replaced, so the ticks that still mean something survive a re-roll — see
 * GroceryListBuilder::rebuild().
 */
final class MealPlanner
{
    /**
     * How many meal-history rows one INSERT carries. Four placeholders a row, so
     * this stays far inside MySQL's 65,535; a catch-up is a few nights, and only a
     * backlog (an import) ever needs a second statement.
     */
    private const HISTORY_ROWS_PER_INSERT = 1000;

    /**
     * Every collaborator is optional and read from Settings when it is missing,
     * so `new MealPlanner` is the household's own configuration and a test can
     * hand in a different week or a different rule set.
     */
    public function __construct(
        private readonly ?ShoppingCalendar $calendar = null,
        private readonly ?WeeklyCookSchedule $schedule = null,
        private readonly ?WindowPicker $picker = null,
        private readonly ?GroceryListBuilder $groceries = null,
        private readonly ?KitchenProjects $kitchen = null,
    ) {}

    // -----------------------------------------------------------------
    // The calendar
    // -----------------------------------------------------------------

    /**
     * Today, on the kitchen clock.
     *
     * Not the server's date: at 11pm in Toronto, UTC is already tomorrow, and
     * planning from the wrong day would shift the whole window (docs/decisions.md).
     */
    public function today(): CarbonImmutable
    {
        return CalendarDate::today(HouseholdSettings::timeZone());
    }

    /**
     * The next window to plan: the one the next shop is for.
     */
    public function nextWindow(?DateTimeInterface $now = null): ShoppingWindow
    {
        return $this->calendar()->nextWindow($this->dateOf($now));
    }

    /**
     * The window in force: the one tonight's dinner belongs to.
     */
    public function currentWindow(?DateTimeInterface $now = null): ShoppingWindow
    {
        return $this->calendar()->currentWindow($this->dateOf($now));
    }

    /**
     * The window a shop on a given date covers.
     */
    public function windowFor(DateTimeInterface $shoppingDate): ShoppingWindow
    {
        return $this->calendar()->windowFor($shoppingDate);
    }

    /**
     * The saved plan for a window, if there is one.
     */
    public function planFor(ShoppingWindow|DateTimeInterface $window): ?Plan
    {
        $shoppingDate = $window instanceof ShoppingWindow
            ? $window->shoppingDate
            : CalendarDate::of($window);

        return Plan::query()->firstWhere('shopping_date', $shoppingDate->toDateString());
    }

    // -----------------------------------------------------------------
    // Planning a window
    // -----------------------------------------------------------------

    /**
     * Plan a window and save it.
     *
     * Called again for the same window it fills in whatever is still open and
     * leaves the rest alone; with $replan it rolls every night again except the
     * ones the household locked. Nights that carry a one-off override keep their
     * cook and time; the others are refreshed from the weekly schedule, so a
     * change in Settings reaches a plan that hasn't been shopped yet.
     *
     * "Still open" includes a night nothing fitted (PlanNight::needsPicking()):
     * its stored reason is advice, and taking the advice has to be enough.
     *
     * The kitchen projects due by the window's prep block are put on it in the
     * same transaction (MM-12, KitchenProjects::placeOn()): "once the meals and any
     * due Kitchen Projects for the window are set" (AppPlan.md), the list is made.
     * Called again for a plan already out, it adds a project that has come due
     * since and takes off one that is not due any more; one already done stays.
     *
     * Meal history is caught up first: variety is measured against what we
     * actually ate, and nothing else in the app does that yet. It is caught up
     * inside the plan's own transaction (MM-21), so a plan that fails to save
     * leaves no history behind, and the picks below read the history it wrote.
     */
    public function planWindow(?ShoppingWindow $window = null, ?int $seed = null, bool $replan = false): Plan
    {
        $window ??= $this->nextWindow();

        [$plan, $gaveNightsUp] = DB::transaction(function () use ($window, $seed, $replan) {
            $this->recordPastNightsAsCooked();

            $plan = $this->savePlan($window);

            // The plans that gave nights up need their lists made again too: they
            // are buying for one night fewer than they were.
            $gaveNightsUp = $this->claimNightsOfOtherPlans($plan, $window);
            $this->syncNightsWith($plan, $window);
            $this->fillNights($plan, $seed, $replan);

            // The due kitchen projects go on the window's prep block as part of
            // the plan (MM-12), after the dinners, so a plan that spends the stash
            // down to the warning level puts the project that restocks it on its
            // own block. A plan that gave its block up needs its list made again.
            $gaveBlockUp = $this->kitchen()->placeOn($plan, $window);

            return [$plan, [...$gaveNightsUp, ...$gaveBlockUp]];
        });

        $this->keepGroceriesInStep($plan, ...$gaveNightsUp);

        return $plan->load(['nights.recipe', 'nights.freezerItem']);
    }

    /**
     * What planning the window would choose, without keeping it.
     *
     * It really does plan — same code, same seed, same freezer arithmetic — inside
     * a transaction that is then rolled back, because a preview that took a
     * different path would be a preview of the wrong thing. Nothing survives but
     * the picks, which are plain values. (Auto-increment ids are spent; nothing
     * else is.)
     *
     * @return array<int, Pick>
     */
    public function previewWindow(?ShoppingWindow $window = null, ?int $seed = null, bool $replan = false): array
    {
        return $this->previewWindowAndBlock($window, $seed, $replan)[0];
    }

    /**
     * The same preview, with the kitchen projects the plan would put on its prep
     * block (MM-12), so a dry run can show them too. Both are plain values, so
     * they outlive the rollback.
     *
     * @return array{0: array<int, Pick>, 1: array<int, ProjectCard>}
     */
    public function previewWindowAndBlock(?ShoppingWindow $window = null, ?int $seed = null, bool $replan = false): array
    {
        DB::beginTransaction();

        try {
            $plan = $this->planWindow($window, $seed, $replan);

            return [$this->picksFor($plan), $this->kitchen()->onPlan($plan)->all()];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A saved plan as a list of picks, so a saved window prints exactly like a
     * freshly rolled one.
     *
     * @return array<int, Pick>
     */
    public function picksFor(Plan $plan): array
    {
        return $this->readWindow($plan)[0];
    }

    /**
     * A saved plan as its picks and its raw splits (MM-11), from one read.
     *
     * For a caller that needs both — the grocery list labels a split pack's line
     * with each half's night — without reading the window twice.
     *
     * @return array{0: array<int, Pick>, 1: array<int, RawSplit>}
     */
    public function readWindow(Plan $plan): array
    {
        $rules = $this->nightPicker()->rules();
        $plan->load(['nights.recipe.bulkIngredients', 'nights.freezerItem']);
        $splits = $this->splitsOfLoaded($plan);
        $notes = RawSplitPairing::notesByDate($splits);

        $picks = $plan->nights
            ->map(fn (PlanNight $night) => Pick::fromPlanNight($night, $rules)
                ->withSplitNote($notes[$night->date->toDateString()] ?? null))
            ->all();

        return [$picks, $splits];
    }

    /**
     * One saved night as a pick, read with the household's rules — so it carries
     * the time the picker allows on it, not just the time the week gave it
     * (MM-20), and the raw-split note its window gives it (MM-11).
     *
     * The split note needs the other nights of the window, so this reads them. A
     * caller drawing a whole window should ask picksFor() once instead.
     */
    public function pickFor(PlanNight $night): Pick
    {
        $pick = Pick::fromPlanNight($night, $this->nightPicker()->rules());
        $plan = $this->planOf($night);

        if ($plan === null) {
            return $pick;
        }

        $notes = RawSplitPairing::notesByDate($this->splitsFor($plan));

        return $pick->withSplitNote($notes[$night->date->toDateString()] ?? null);
    }

    /**
     * One saved night as a pick, without its window: the meal, the cook and the
     * time the rules allow (MM-20), but no raw-split note (MM-11).
     *
     * For a caller that wants mealKey(), describe() or timeLabel() — the sentences
     * /plan says after a change — and never explain(). pickFor() reads the night's
     * whole window for the split note; asked two or three times per click, that
     * was the window read two or three times over for words that never print it
     * (MM-27).
     */
    public function nightPick(PlanNight $night): Pick
    {
        return Pick::fromPlanNight($night, $this->nightPicker()->rules());
    }

    /**
     * The raw splits on a saved window (MM-11): which dinners share a bulk pack, and
     * whether the raw half keeps for the second, counted from the plan's shopping
     * day.
     *
     * Worked out on every read rather than stored, the way the time available is
     * (MM-20): a split belongs to two nights, so a re-roll, a hand-pick, a recipe's
     * packs being edited or a pack's fridge life changing would each have to
     * rewrite a note on the *other* night, and the path that forgot would leave
     * Monday telling the household to keep beef for a Tuesday dinner that is no
     * longer beef. A hand-pick or a locked night that breaks the fridge life is
     * not refused (MM-19); it reads here as a split that does not keep raw, and
     * the first night says to freeze the second half.
     *
     * Retired recipes still count: a locked night can hold one, and its beef is
     * still bought.
     *
     * @return array<int, RawSplit>
     */
    public function splitsFor(Plan $plan): array
    {
        $plan->load(['nights.recipe.bulkIngredients']);

        return $this->splitsOfLoaded($plan);
    }

    /**
     * The raw-split notes for any saved nights, across however many plans they
     * belong to, keyed "YYYY-MM-DD" (MM-11). For a reader that shows nights rather
     * than a window — MM-14's dashboard — so it says the same as `/plan`.
     *
     * @param  iterable<PlanNight>  $nights
     * @return array<string, string>
     */
    public function splitNotesFor(iterable $nights): array
    {
        return RawSplitPairing::notesByDate($this->splitsAcross($nights));
    }

    /**
     * The raw splits of the windows any saved nights belong to (MM-11), across
     * however many plans that is: what splitNotesFor() words, and what MM-27's
     * thaw-the-frozen-half task is made from (PrepReminders), from one read.
     *
     * A fixed number of reads whatever the data: one to ask whether any of these
     * nights' recipes has a pack at all, which is where a board with no bulk-pack
     * dinner on it stops, and then four for the windows — their plans, the plans'
     * nights, those nights' recipes and their packs. The nights given only need
     * `plan_id`, `selection` and `recipe_id`.
     *
     * @param  iterable<PlanNight>  $nights
     * @return array<int, RawSplit>
     */
    public function splitsAcross(iterable $nights): array
    {
        $planIds = [];
        $recipeIds = [];

        foreach ($nights as $night) {
            if ($night->selection === NightSelection::Recipe && $night->recipe_id !== null) {
                $planIds[$night->plan_id] = true;
                $recipeIds[$night->recipe_id] = true;
            }
        }

        $anyPack = $recipeIds !== [] && DB::table('bulk_ingredient_recipe')
            ->whereIn('recipe_id', array_keys($recipeIds))
            ->exists();

        if (! $anyPack) {
            return [];
        }

        $splits = [];

        $plans = Plan::query()
            ->whereKey(array_keys($planIds))
            ->with('nights.recipe.bulkIngredients')
            ->get();

        foreach ($plans as $plan) {
            array_push($splits, ...$this->splitsOfLoaded($plan));
        }

        return $splits;
    }

    /**
     * The nights from $first to $last that hold an unhealthy dinner, and the ones either
     * side of them, across every plan (MM-48): Wednesday's dinner counts for Thursday,
     * whichever shop bought it, and so does one that has been eaten.
     *
     * It reads as far out as the longest row Settings allows, so whether a night in the
     * range has too many in a row can always be answered. Rated by the recipe as it is
     * now, retired ones included. A freezer meal and a night off are never unhealthy.
     */
    public function unhealthyNightsAround(DateTimeInterface $first, DateTimeInterface $last): UnhealthyNights
    {
        return new UnhealthyNights(
            $this->unhealthyDinnersAround($first, $last)
                ->get(['date'])
                ->map(fn (PlanNight $night) => $night->date),
        );
    }

    /**
     * What to say on each of a plan's nights whose dinner takes a row of unhealthy ones
     * past the household's limit (MM-49), by the night's id. Whoever chose the dinner,
     * and worked out on every read, so it goes when either night changes.
     *
     * A night that has gone by still counts, but gets no warning: nobody can change it.
     * Two queries at most, whatever the number of nights, because the page polls.
     *
     * @return array<int, string>
     */
    public function unhealthyRowWarnings(Plan $plan): array
    {
        $allowed = $this->nightPicker()->rules()->unhealthyDinnersInARow;

        if ($allowed === 0) {
            return [];
        }

        $dinners = $this->unhealthyDinnersAround($plan->first_night, $plan->last_night)
            ->with('recipe:id,name')
            ->get(['id', 'date', 'recipe_id'])
            ->keyBy(fn (PlanNight $night) => $night->date->toDateString());
        $unhealthy = new UnhealthyNights($dinners->map(fn (PlanNight $night) => $night->date));
        $warnings = [];

        foreach ($plan->nights as $night) {
            if ($night->hasPassed() || ! $unhealthy->isPastLimitOn($night->date, $allowed)) {
                continue;
            }

            // Past a limit of at least one, so the night before holds one too.
            $before = $dinners[CalendarDate::of($night->date)->subDay()->toDateString()];

            $warnings[(int) $night->getKey()] = UnhealthyRow::warning(
                $unhealthy->placeInRow($night->date),
                $before->recipe->name,
                $before->date,
            );
        }

        return $warnings;
    }

    /**
     * @return Builder<PlanNight>
     */
    private function unhealthyDinnersAround(DateTimeInterface $first, DateTimeInterface $last): Builder
    {
        $reach = PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW;

        return PlanNight::query()
            ->where('selection', NightSelection::Recipe)
            ->whereBetween('date', [
                CalendarDate::of($first)->subDays($reach)->toDateString(),
                CalendarDate::of($last)->addDays($reach)->toDateString(),
            ])
            ->whereRelation('recipe', 'healthiness', Healthiness::Unhealthy);
    }

    // -----------------------------------------------------------------
    // One night at a time
    // -----------------------------------------------------------------

    /**
     * Roll one night again.
     *
     * The night lets go of what it had first — a freezer portion goes back in the
     * stash — and the roll will not hand back the same meal, because a re-roll
     * that changes nothing is not a re-roll. If nothing else fits, the night keeps
     * what it had rather than losing a perfectly good dinner, and the note says
     * why.
     *
     * A locked night is refused: unlock it first. So is a night that has already
     * gone by, because that is no longer a plan — it is what the household ate.
     *
     * The lock is checked twice, and the second one is the one that counts. The
     * model handed in says what it said when the caller read it — the page that
     * drew the Re-roll button, the phone that has been in a pocket — so a lock
     * landing milliseconds earlier from the other phone would be missed, and the
     * dinner they had just settled would be rolled away. The row is read **for
     * update** inside the transaction, so one of the two waits for the other.
     */
    public function rerollNight(PlanNight $night, ?int $seed = null): PlanNight
    {
        if ($night->is_locked) {
            throw PlanningException::lockedNight($night);
        }

        $this->refuseIfPast($night);

        DB::transaction(function () use ($night, $seed) {
            if (PlanNight::query()->whereKey($night->getKey())->lockForUpdate()->firstOrFail()->is_locked) {
                // Keep the caller's model honest about why it was refused.
                $night->is_locked = true;

                throw PlanningException::lockedNight($night);
            }

            $previous = [
                'selection' => $night->selection,
                'recipe_id' => $night->recipe_id,
                'freezer_item_id' => $night->freezer_item_id,
                'holds_freezer_portion' => $night->holdsFreezerPortion(),
            ];
            $previousKey = Pick::fromPlanNight($night, $this->nightPicker()->rules())->mealKey();
            $previousMeal = $night->hasMeal() ? $this->mealNameOf($night) : null;

            $pick = $this->rollOneNight(
                $night,
                $seed,
                $previousKey === null ? [] : [$previousKey],
            );

            if ($pick->selection === NightSelection::NothingFits && $previousMeal !== null) {
                // The picker's reason travels with the note rather than being
                // written into it: the note is the planner's own words, and the
                // reason still has to be rendered with the household's names.
                $this->restore($night, $previous, $pick->noted(sprintf(
                    'Kept %s: nothing else fits.',
                    $previousMeal,
                )));
            }
        });

        $this->keepGroceriesInStep($this->planOf($night));

        return $night;
    }

    /**
     * Lock a night, so a re-plan leaves it exactly as it is.
     */
    public function lockNight(PlanNight $night): PlanNight
    {
        $night->is_locked = true;
        $night->save();

        return $night;
    }

    public function unlockNight(PlanNight $night): PlanNight
    {
        $night->is_locked = false;
        $night->save();

        return $night;
    }

    /**
     * Put a particular recipe or freezer meal on a night.
     *
     * The household's own choice, so the picking rules do not get a vote: if they
     * want the 60-minute project on a Tuesday, that is the plan ("until you shop,
     * you can re-roll, lock or swap any night", docs/decisions.md). That covers
     * the cook, the time, the solo-night gate on the stash, and "no meal twice in
     * one window": the same recipe may go on two nights, and a freezer meal may go
     * on a shared night.
     *
     * Two things are still refused, because neither is a preference (MM-19,
     * docs/decisions.md "What MM-19 added"):
     *
     *   - a freezer meal with no portion in the box. Planning one spends a real
     *     portion, and the count must not go below nothing;
     *   - a meal the household has taken out of circulation.
     *
     * A refusal is a PlanningException whose message names the meal and the night,
     * and nothing is written: the night keeps what it had, portion included. A page
     * that wants to know before it offers a choice asks handPickChoicesFor() instead.
     *
     * Pass lock: true to make the choice survive the next re-plan.
     *
     * A night that has already gone by is refused: swapping its meal would let go
     * of a freezer portion that was eaten, and rewrite the history the variety
     * rule is measured against.
     */
    public function chooseMeal(PlanNight $night, Recipe|FreezerItem $meal, bool $lock = false): PlanNight
    {
        $this->refuseIfPast($night);

        $night = DB::transaction(function () use ($night, $meal, $lock) {
            // First, so swapping a freezer meal for itself or for another portion
            // of the same item hands the old one back before taking the new one.
            $this->releaseNight($night);

            // Read under a lock, after the release above: a portion this night was
            // holding is back in the box by now, so re-choosing it is not refused.
            $this->refuseIfNotChoosable($night, $meal);

            if ($meal instanceof FreezerItem) {
                $this->reservePortionFor($night, $meal->getKey());
                $night->selection = NightSelection::FreezerItem;
                $night->freezer_item_id = $meal->getKey();
            } else {
                $night->selection = NightSelection::Recipe;
                $night->recipe_id = $meal->getKey();
            }

            if ($lock) {
                $night->is_locked = true;
            }

            $night->save();

            return $night->load(['recipe', 'freezerItem']);
        });

        $this->keepGroceriesInStep($this->planOf($night));

        return $night;
    }

    /**
     * Every meal in the vault, and whether a hand-pick of each would be refused on
     * this night, asked before anything is offered (MM-19).
     *
     * The page leaves out the choices that come back refused and says on the others
     * which nights already hold the meal. Freezer meals with nothing in the box are
     * included, refused, so a caller can say why rather than guess. A retired meal is
     * not in the vault and is not listed at all.
     *
     * The answer is read without a lock, so it can be out of date by the time the
     * household taps. chooseMeal() is the check that counts, and it refuses with the
     * same sentence this gives.
     *
     * @return array<int, HandPickChoice>
     */
    public function handPickChoicesFor(PlanNight $night): array
    {
        $rules = $this->nightPicker()->rules();

        // Read once, not per meal: the kitchen clock is a settings read, and this
        // runs on every poll while a night's controls are open.
        $passed = $night->hasPassed();
        $refusedAsPast = $passed ? PlanningException::pastNight($night)->getMessage() : null;

        $onOtherNights = [];

        $siblings = PlanNight::query()
            ->with(['recipe', 'freezerItem'])
            ->where('plan_id', $night->plan_id)
            ->whereKeyNot($night->getKey())
            ->orderBy('date')
            ->get();

        foreach ($siblings as $sibling) {
            if (($key = Pick::fromPlanNight($sibling, $rules)->mealKey()) !== null) {
                $onOtherNights[$key][] = $this->labelOf($sibling);
            }
        }

        $meals = [
            ...Recipe::query()->inTheVault()->orderBy('name')->get()->all(),
            ...FreezerItem::query()->inTheVault()->orderBy('name')->get()->all(),
        ];

        // One answer for the night, and so for every unhealthy recipe on the list (MM-49).
        $unhealthyRow = null;

        if ($rules->unhealthyDinnersInARow > 0) {
            $unhealthy = $this->unhealthyNightsAround($night->date, $night->date);

            if ($unhealthy->tooManyWith($night->date, $rules->unhealthyDinnersInARow)) {
                $unhealthyRow = UnhealthyRow::mark($unhealthy->inARowWith($night->date));
            }
        }

        $choices = [];

        foreach ($meals as $meal) {
            $held = $this->nightHolds($night, $meal);

            $choices[] = new HandPickChoice(
                meal: $meal,
                refusal: $refusedAsPast ?? $this->refusalFor($night, $meal, $held),
                alreadyOn: HandPick::alreadyOn($onOtherNights[HandPickChoice::keyFor($meal)] ?? []),
                portionsAvailable: $meal instanceof FreezerItem
                    ? HandPick::portionsAvailable($meal->portions_left, $held)
                    : null,
                unhealthyRow: $meal instanceof Recipe && $meal->healthiness === Healthiness::Unhealthy
                    ? $unhealthyRow
                    : null,
            );
        }

        return $choices;
    }

    /**
     * Change one date only: who cooks, how long they have, or just why.
     *
     * This is the one-off override — travel, leftovers, eating out — and it lives
     * on the night rather than in the weekly schedule, so the household's normal
     * week is untouched and a re-plan keeps the override. Arguments left out mean
     * "leave that as it is"; clearOverride() is how a night goes back to the
     * normal week.
     *
     * The note has a third state: an **empty string clears it**, where null
     * leaves it alone. A caller with a text box needs to be able to say "there is
     * no reason any more" — without it, a reason typed once could never be taken
     * back, and MM-8's page reported a change it had not made.
     *
     * The meal is kept if it still fits the night. If it doesn't — my 60-minute
     * Saturday becoming my partner's solo night, or anybody's night becoming
     * nobody's — the night is rolled again, and the freezer portion goes back if
     * there was one. A locked night is left alone.
     *
     * Only a change to who cooks or how long they have sends the meal back to the
     * picker. A note on its own changes nothing about what fits, so it keeps the
     * meal, as docs/decisions.md ("What MM-19 added") records.
     */
    public function setOverride(
        PlanNight $night,
        ?CookAssignment $cook = null,
        ?EffortTier $timeBudget = null,
        ?string $note = null,
        bool $repick = true,
    ): PlanNight {
        if ($cook === null && $timeBudget === null && $note === null) {
            return $night;
        }

        DB::transaction(function () use ($night, $cook, $timeBudget, $note, $repick) {
            // A note does not change what fits a night, so only a change to who cooks
            // or how long they have sends the meal back to the picker (MM-19).
            $fitChanged = ($cook !== null && $cook !== $night->cook)
                || ($timeBudget !== null && $timeBudget !== $night->time_budget);

            $night->cook = $cook ?? $night->cook;
            $night->time_budget = $timeBudget ?? $night->time_budget;
            $night->override_note = match (true) {
                $note === null => $night->override_note,
                trim($note) === '' => null,
                default => trim($note),
            };
            $night->overrides_schedule = true;
            $night->save();

            if ($repick && $fitChanged) {
                $this->repickIfNeeded($night);
            }
        });

        $this->keepGroceriesInStep($this->planOf($night));

        return $night;
    }

    /**
     * Put a night back on the normal week, dropping its override.
     */
    public function clearOverride(PlanNight $night, bool $repick = true): PlanNight
    {
        DB::transaction(function () use ($night, $repick) {
            $brief = $this->schedule()->nightOn($night->date);

            $night->cook = $brief->cook;
            $night->time_budget = $brief->timeBudget;
            $night->override_note = null;
            $night->overrides_schedule = false;
            $night->save();

            if ($repick) {
                $this->repickIfNeeded($night);
            }
        });

        $this->keepGroceriesInStep($this->planOf($night));

        return $night;
    }

    // -----------------------------------------------------------------
    // Meal history
    // -----------------------------------------------------------------

    /**
     * Write every night that has passed into meal history, and say how many were
     * new.
     *
     * What variety is measured against. Nothing confirms that a planned dinner was
     * actually cooked yet — a "we cooked it" button is in the parking lot
     * (docs/decisions.md) — so a planned night whose date has gone by counts as
     * cooked. It is the best evidence the app has, and being wrong only means a
     * recipe comes up again a little later than it might.
     *
     * Freezer meals are not recorded: meal history is recipes, and the portion
     * that was spent is already the record (MM-18 reads the stash's recency from
     * the nights holding portions). Idempotent, so it can run as often as it likes.
     *
     * **A fixed number of queries, however long the household has used the app
     * (MM-21).** The kitchen's time zone, to know which day is today; one
     * question — which past recipe nights have no history row yet — answered by
     * the database rather than night by night; and one INSERT for the answer. A
     * caught-up household pays the first two and writes nothing. The answer is nights since the
     * last catch-up, so the write stays a few rows; it is chunked only so a huge
     * backlog (an import) cannot outgrow one statement's placeholders.
     *
     * The question is a plain read, not INSERT … SELECT, so it takes no shared
     * locks on plan_nights inside planWindow()'s transaction, where the other
     * phone may be re-rolling tonight. The write is INSERT IGNORE on the
     * (cooked_on, recipe_id) key: two catch-ups racing write each dinner once
     * rather than one of them failing a plan over a row the other just wrote, and
     * two plans holding the same dinner on one date (older data) make one row.
     * Rows go in key order so two racing writers take their locks in the same
     * order.
     *
     * It runs inside planWindow()'s transaction, so a plan that fails leaves no
     * history. Called on its own it is one atomic statement, so anything else
     * (a scheduled job) may call it at any time.
     *
     * $now is an instant, like every other "now" on this class, and is read as the
     * date the household is living in. That matters because it is the difference
     * between right and a day early: 8pm in Toronto is already tomorrow in UTC, so
     * a caller passing `now()` after 7pm all winter — which is exactly what a
     * scheduled catch-up would do — would otherwise record tonight's dinner as cooked
     * before anybody ate it, and suppress that recipe for the whole lookback.
     */
    public function recordPastNightsAsCooked(?DateTimeInterface $now = null): int
    {
        $today = $this->dateOf($now);
        $history = (new MealHistoryEntry)->getTable();
        $nights = (new PlanNight)->getTable();

        $missing = PlanNight::query()
            ->toBase()
            ->distinct()
            ->select(["{$nights}.date", "{$nights}.recipe_id"])
            ->where("{$nights}.selection", NightSelection::Recipe->value)
            ->whereNotNull("{$nights}.recipe_id")
            ->where("{$nights}.date", '<', $today->toDateString())
            ->whereNotExists(fn ($recorded) => $recorded
                ->selectRaw('1')
                ->from($history)
                ->whereColumn("{$history}.cooked_on", "{$nights}.date")
                ->whereColumn("{$history}.recipe_id", "{$nights}.recipe_id"))
            ->orderBy("{$nights}.date")
            ->orderBy("{$nights}.recipe_id")
            ->get();

        $stamp = now();
        $recorded = 0;

        foreach ($missing->chunk(self::HISTORY_ROWS_PER_INSERT) as $chunk) {
            $recorded += MealHistoryEntry::query()->insertOrIgnore($chunk->map(fn (object $night) => [
                'cooked_on' => $night->date,
                'recipe_id' => $night->recipe_id,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ])->values()->all());
        }

        return $recorded;
    }

    // -----------------------------------------------------------------
    // Settings-backed collaborators
    // -----------------------------------------------------------------

    public function calendar(): ShoppingCalendar
    {
        return $this->calendar ?? ShoppingCalendar::fromSettings();
    }

    public function schedule(): WeeklyCookSchedule
    {
        return $this->schedule ?? WeeklyCookSchedule::fromSettings();
    }

    public function picker(): WindowPicker
    {
        return $this->picker ?? WindowPicker::fromSettings();
    }

    public function nightPicker(): NightPicker
    {
        return $this->picker()->nightPicker();
    }

    /**
     * The kitchen projects and the stash (MM-12): what goes on a window's prep
     * block when it is planned.
     */
    public function kitchen(): KitchenProjects
    {
        return $this->kitchen ?? new KitchenProjects;
    }

    /**
     * The grocery list, which this planner keeps in step with the plan (MM-7).
     *
     * It is handed this planner, so the list reads the window through the same
     * door the rest of the app does rather than deriving one of its own.
     */
    public function groceries(): GroceryListBuilder
    {
        return $this->groceries ?? new GroceryListBuilder(planner: $this);
    }

    // -----------------------------------------------------------------
    // Saving a plan
    // -----------------------------------------------------------------

    private function savePlan(ShoppingWindow $window): Plan
    {
        $plan = Plan::query()->firstOrNew([
            'shopping_date' => $window->shoppingDate->toDateString(),
        ]);

        // The window is stored, not derived, so a plan already out keeps the
        // nights it was built for — but while we are planning it, the current
        // shopping days win.
        $plan->first_night = $window->firstNight->toDateString();
        $plan->last_night = $window->lastNight->toDateString();
        $plan->save();

        return $plan;
    }

    /**
     * Take the nights of this window off any other plan that still claims them.
     *
     * Changing the shopping days is a first-class MM-4 action, and it moves where
     * the windows fall. The plan already out was built for the old days, so its
     * nights can land inside the window being planned now — and nothing else
     * revisits it, because syncNightsWith() only ever prunes the plan it is
     * handed. Two rows for one date is not a cosmetic problem: MM-9's daily
     * reminder and MM-14's dashboard both ask `plan_nights.date` what the
     * household is eating tonight and there is no tiebreak, the no-repeat ledger
     * is per plan so the night could duplicate a dinner either side of it, and
     * recordPastNightsAsCooked() would write two history rows for one dinner.
     *
     * The window being planned wins, because it is the shop that will actually
     * buy the food — but the **night moves rather than being destroyed and built
     * again**. The lock, the one-off override, the dinner and the freezer portion
     * it is holding all belong to the night, not to the shop that paid for it: a
     * lock survives a re-plan, so it has to survive the shopping days moving under
     * it. Only a night this plan already has a row for is given up, and then it is
     * the other plan's row that goes, with its portion handed back.
     *
     * A night that has gone by is history and stays with the plan that fed it. A
     * plan left with no nights is no longer a plan, so it goes; one left shorter
     * has its stored window narrowed to the nights it still has.
     *
     * The plans that survive having given a night up come back, because their
     * grocery lists are now buying for one night fewer (MM-7).
     *
     * @return array<int, Plan>
     */
    private function claimNightsOfOtherPlans(Plan $plan, ShoppingWindow $window): array
    {
        $claimed = PlanNight::query()
            ->where('plan_id', '!=', $plan->getKey())
            ->whereBetween('date', [
                $window->firstNight->toDateString(),
                $window->lastNight->toDateString(),
            ])
            ->get()
            ->reject(fn (PlanNight $night) => $night->hasPassed());

        // Read before anything moves: once a night's plan_id is rewritten it no
        // longer says where it came from.
        $origins = $claimed->pluck('plan_id')->unique()->all();
        $ours = $plan->nights()->get()->keyBy(fn (PlanNight $night) => $night->date->toDateString());

        foreach ($claimed as $night) {
            if ($ours->has($night->date->toDateString())) {
                $this->releaseNight($night);
                $night->delete();

                continue;
            }

            $night->plan_id = $plan->getKey();
            $night->save();
        }

        $survivors = [];

        foreach ($origins as $planId) {
            $survivor = $this->reshapeOrDrop(Plan::query()->find($planId));

            if ($survivor !== null) {
                $survivors[] = $survivor;
            }
        }

        return $survivors;
    }

    /**
     * Leave a plan that has given nights up describing the nights it has left,
     * and hand it back if it is still a plan at all.
     */
    private function reshapeOrDrop(?Plan $plan): ?Plan
    {
        if ($plan === null) {
            return null;
        }

        $nights = $plan->nights()->get();

        if ($nights->isEmpty()) {
            $plan->delete();

            return null;
        }

        $plan->first_night = $nights->first()->date->toDateString();
        $plan->last_night = $nights->last()->date->toDateString();
        $plan->save();

        return $plan;
    }

    /**
     * One night row per night of the window, each carrying the cook and the time
     * in force for that date.
     *
     * A night that has gone by is left out of all of it. It is not invented — a
     * window that starts in the past (which is what currentWindow() returns) would
     * otherwise mint a row for a night another plan is already the record of, and
     * nothing could ever fill it. Its cook and time are not refreshed from the
     * week as it is now, because the plan is the record of who actually cooked and
     * the dinner was chosen for the cook it had. And it is not pruned when the
     * window shrinks: a shorter window does not un-happen a night that was cooked.
     */
    private function syncNightsWith(Plan $plan, ShoppingWindow $window): void
    {
        $schedule = $this->schedule();
        $existing = $plan->nights()->get()->keyBy(fn (PlanNight $night) => $night->date->toDateString());
        $wanted = [];

        foreach ($window->nights() as $date) {
            $key = $date->toDateString();
            $wanted[$key] = true;
            $night = $existing->get($key);

            if ($night === null) {
                if (CalendarDate::hasPassed($date, HouseholdSettings::timeZone())) {
                    continue;
                }

                $brief = $schedule->nightOn($date);

                $plan->nights()->create([
                    'date' => $key,
                    'cook' => $brief->cook,
                    'time_budget' => $brief->timeBudget,
                ]);

                continue;
            }

            // A night that has gone by keeps the cook it was cooked by. A one-off
            // override is the household's answer for this date, and a locked night
            // is settled: all three outrank the weekly schedule.
            if ($night->hasPassed() || $night->overrides_schedule || $night->is_locked) {
                continue;
            }

            $brief = $schedule->nightOn($date);

            if ($night->cook === $brief->cook && $night->time_budget === $brief->timeBudget) {
                continue;
            }

            $night->cook = $brief->cook;
            $night->time_budget = $brief->timeBudget;
            $night->save();

            // The week changed under a meal that was already chosen.
            $this->releaseIfMealNoLongerFits($night);
        }

        // Nights this window no longer covers, because the shopping days changed.
        // A night that has gone by stays: the plan is the only record that it
        // happened, and meal history is written off these rows.
        foreach ($existing as $key => $night) {
            if (isset($wanted[$key]) || $night->hasPassed()) {
                continue;
            }

            $this->releaseNight($night);
            $night->delete();
        }
    }

    /**
     * Roll the nights that are open, keeping the ones that are not.
     *
     * A night that has gone by is never rolled, whatever is asked: re-planning a
     * finished window would change dinners the household already cooked, and meal
     * history — the only input the variety rule has — would then record both the
     * meal they ate and the one the re-plan put there. Three dinners would become
     * six suppressed recipes.
     */
    private function fillNights(Plan $plan, ?int $seed, bool $replan): void
    {
        $nights = $plan->nights()->with('recipe.bulkIngredients')->get();

        $toRoll = $nights->filter(
            fn (PlanNight $night) => ! $night->is_locked
                && ! $night->hasPassed()
                && ($replan || $night->needsPicking())
        );
        $rollingIds = $toRoll->modelKeys();

        foreach ($toRoll as $night) {
            $this->releaseNight($night);
        }

        $rules = $this->nightPicker()->rules();
        $kept = $nights->reject(fn (PlanNight $night) => in_array($night->getKey(), $rollingIds, true));
        $keep = $kept
            ->map(fn (PlanNight $night) => Pick::fromPlanNight($night, $rules))
            ->values()
            ->all();

        $picks = $this->picker()->pick(
            briefs: $toRoll->map(fn (PlanNight $night) => $this->briefFor($night))->values()->all(),
            pool: $this->pool(),
            random: SeededRandom::fromSeed($seed),
            keep: $keep,
            // The draw prefers dinners that split a bulk pack inside its fridge
            // life, counted from this shop (MM-11), with the kept nights' recipes
            // read from the nights, so a retired one on a lock still pairs (MM-27).
            shoppingDate: $plan->shopping_date,
            keptMeals: $this->plannedMealsOf($kept),
            // Read after the nights being rolled have let go of their dinners, so a
            // dinner about to be replaced doesn't count (MM-48).
            unhealthy: $this->unhealthyNightsAround($plan->first_night, $plan->last_night),
        );

        $byDate = $toRoll->keyBy(fn (PlanNight $night) => $night->date->toDateString());

        foreach ($picks as $pick) {
            $this->applyPick($byDate->get($pick->night->date->toDateString()), $pick);
        }
    }

    // -----------------------------------------------------------------
    // Rolling and un-rolling a single night
    // -----------------------------------------------------------------

    /**
     * @param  array<int, string>  $exclude
     */
    private function rollOneNight(PlanNight $night, ?int $seed = null, array $exclude = []): Pick
    {
        $this->releaseNight($night);

        $pool = $this->pool();

        // The other nights of the same window still hold their meals, so this roll
        // cannot repeat one of them — and can pair with one of them (MM-11). Their
        // recipes are read from the nights, not the pool, so a retired one a lock
        // kept still pairs (MM-27): its beef is still bought.
        $rules = $this->nightPicker()->rules();
        $plan = $this->planOf($night);
        $siblings = $this->siblingNightsOf($night);

        foreach ($siblings as $sibling) {
            if (($key = Pick::fromPlanNight($sibling, $rules)->mealKey()) !== null) {
                $pool->markUsed($key);
            }
        }

        $window = $plan === null ? null : new WindowMeals($plan->shopping_date, array_values($this->plannedMealsOf($siblings)));

        $pick = $this->nightPicker()->pick(
            $this->briefFor($night),
            $pool,
            SeededRandom::fromSeed($seed),
            $exclude,
            $window,
            $this->unhealthyNightsAround($night->date, $night->date),
        );

        $this->applyPick($night, $pick);

        return $pick;
    }

    /**
     * Keep the meal a night already has when it still fits, roll again when it
     * doesn't.
     *
     * A lock outranks the picking rules: the household wants this dinner on this
     * night, so an override that narrows the night does not take it away. The one
     * exception is an override that leaves **nobody** cooking. A lock says "keep
     * this dinner" and nobody says "there isn't one", and the household typed the
     * second one just now — so the meal goes. Otherwise the night would read
     * "Nobody cooking" against a dinner on MM-8's page, MM-9's post and MM-14's
     * dashboard, and a freezer portion would be held for a meal nobody will ever
     * eat. The lock itself stands: a settled night off is still settled.
     *
     * **A lock keeps a dinner, so a locked night with no dinner keeps nothing.**
     * That is the state the paragraph above leaves behind: the night off took the
     * meal and the lock stayed. Put the night back on the week afterwards and it
     * had somebody cooking, nothing to cook and nothing bought for it — with no
     * way back, because a locked night is offered no re-roll (MM-8). So the lock
     * only short-circuits a night that still has a meal to protect.
     */
    private function repickIfNeeded(PlanNight $night): void
    {
        // The household may still record that they were away last Tuesday; the
        // dinner that was cooked stands either way.
        if ($night->hasPassed()) {
            return;
        }

        if ($night->is_locked && $night->cook->cooks() && $night->hasMeal()) {
            return;
        }

        if (! $night->isPlanned()) {
            return;
        }

        if ($night->hasMeal() && $this->mealStillFits($night)) {
            return;
        }

        $this->rollOneNight($night);
    }

    private function releaseIfMealNoLongerFits(PlanNight $night): void
    {
        if ($night->hasPassed()) {
            return;
        }

        if ($night->is_locked || ! $night->hasMeal() || $this->mealStillFits($night)) {
            return;
        }

        $this->releaseNight($night);
    }

    private function mealStillFits(PlanNight $night): bool
    {
        $option = $this->optionFor($night);

        return $option !== null
            && $this->nightPicker()->accepts($this->briefFor($night), $option);
    }

    private function applyPick(PlanNight $night, Pick $pick): void
    {
        if ($pick->selection === NightSelection::FreezerItem && $pick->freezerItemId !== null) {
            $this->reservePortionFor($night, $pick->freezerItemId);
        }

        $night->selection = $pick->selection;
        $night->recipe_id = $pick->recipeId;
        $night->freezer_item_id = $pick->freezerItemId;
        $night->pick_note = $pick->note;
        $night->pick_reason = $pick->reason?->toArray();
        $this->saveNight($night);
    }

    /**
     * Let go of whatever a night was holding, portion included.
     *
     * The portion only goes back if the night was really holding one: the night
     * carries its own reservation, so this is safe to call on a night that was
     * already released, on a row somebody wrote by hand, and on a night that
     * never had a freezer meal at all.
     */
    private function releaseNight(PlanNight $night): void
    {
        $night->releaseFreezerPortion();

        $night->selection = null;
        $night->recipe_id = null;
        $night->freezer_item_id = null;
        $night->pick_note = null;
        $night->pick_reason = null;
        $this->saveNight($night);
    }

    /**
     * Save a night whose meal has changed, and drop the loaded relations with it.
     *
     * Without this, a caller holding the model it passed in — a Livewire component
     * re-rolling a night (MM-8) — would read $night->recipe and get the recipe from
     * before the roll, because Eloquent keeps the relation it already loaded.
     */
    private function saveNight(PlanNight $night): void
    {
        $night->save();
        $night->unsetRelation('recipe');
        $night->unsetRelation('freezerItem');
    }

    /**
     * Put back what a night had, after a roll that found nothing better.
     *
     * The portion is taken out again only if the night was holding one, exactly as
     * the release hands one back only if it was. Reserving on the strength of "the
     * meal was a freezer meal" would spend a portion for a row that never had one
     * — a re-roll that changed nothing, quietly costing the household a portion,
     * and refusing outright once the box was down to its last.
     *
     * @param  array{selection: NightSelection|null, recipe_id: int|null, freezer_item_id: int|null, holds_freezer_portion: bool}  $previous
     */
    private function restore(PlanNight $night, array $previous, Pick $pick): void
    {
        if ($previous['holds_freezer_portion'] && $previous['freezer_item_id'] !== null) {
            $this->reservePortionFor($night, $previous['freezer_item_id']);
        }

        $night->selection = $previous['selection'];
        $night->recipe_id = $previous['recipe_id'];
        $night->freezer_item_id = $previous['freezer_item_id'];
        $night->pick_note = $pick->note;
        $night->pick_reason = $pick->reason?->toArray();
        $this->saveNight($night);
    }

    /**
     * Spend one portion of a freezer meal on a night, and record on the night
     * that it is holding it.
     *
     * The flag is what makes the release side safe, so the two are written
     * together: this is the only place a portion leaves the stash, and
     * PlanNight::releaseFreezerPortion() the only place one comes back.
     */
    private function reservePortionFor(PlanNight $night, int $freezerItemId): void
    {
        $item = FreezerItem::query()->lockForUpdate()->findOrFail($freezerItemId);

        if (! $item->isAvailable()) {
            throw PlanningException::noPortionsLeft($item, $night->date);
        }

        $item->decrement('portions_left');
        $night->holds_freezer_portion = true;
    }

    // -----------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------

    private function pool(): MealPool
    {
        return MealPool::fromVault();
    }

    /**
     * The night as the picker sees it: the weekly schedule's cook and time, with
     * this date's override already applied, because that is what the row holds.
     */
    private function briefFor(PlanNight $night): NightBrief
    {
        return new NightBrief(
            date: $night->date,
            cook: $night->cook,
            timeBudget: $night->time_budget,
            overridesSchedule: $night->overrides_schedule,
            note: $night->override_note,
        );
    }

    private function optionFor(PlanNight $night): ?MealOption
    {
        return match ($night->selection) {
            NightSelection::Recipe => $night->recipe === null
                ? null
                : RecipeOption::fromModel($night->recipe),
            NightSelection::FreezerItem => $night->freezerItem === null
                ? null
                : FreezerOption::fromModel($night->freezerItem),
            default => null,
        };
    }

    /**
     * The splits on a plan whose nights, recipes and packs are already loaded.
     *
     * @return array<int, RawSplit>
     */
    private function splitsOfLoaded(Plan $plan): array
    {
        return RawSplitPairing::pairs($this->plannedMealsOf($plan->nights), $plan->shopping_date);
    }

    /**
     * The recipes on these nights as the raw-split rule reads them, packs and all,
     * from the nights themselves: a retired recipe a lock kept is still dinner and
     * its pack is still bought, so it pairs like any other (MM-11, MM-27). Expects
     * `recipe.bulkIngredients` loaded. The fridge-life setting is read once, and
     * only when a dinner has a pack.
     *
     * @param  iterable<PlanNight>  $nights
     * @return array<int, PlannedMeal>
     */
    private function plannedMealsOf(iterable $nights): array
    {
        $fridgeLife = null;
        $meals = [];

        foreach ($nights as $night) {
            if ($night->selection !== NightSelection::Recipe || $night->recipe === null) {
                continue;
            }

            if ($fridgeLife === null && $night->recipe->bulkIngredients->isNotEmpty()) {
                $fridgeLife = HouseholdSettings::rawSplitFridgeLifeDays();
            }

            $meals[] = new PlannedMeal($night->date, RecipeOption::fromModel($night->recipe, null, $fridgeLife));
        }

        return $meals;
    }

    private function mealNameOf(PlanNight $night): ?string
    {
        return $night->recipe?->name ?? $night->freezerItem?->name;
    }

    /**
     * @return Collection<int, PlanNight>
     */
    private function siblingNightsOf(PlanNight $night)
    {
        return PlanNight::query()
            ->where('plan_id', $night->plan_id)
            ->whereKeyNot($night->getKey())
            ->with('recipe.bulkIngredients')
            ->get();
    }

    private function refuseIfPast(PlanNight $night): void
    {
        if ($night->hasPassed()) {
            throw PlanningException::pastNight($night);
        }
    }

    /**
     * The check a hand-pick cannot skip, read again inside the transaction (MM-19).
     *
     * The meal is read fresh and locked, recipe and freezer meal alike, so the other
     * phone cannot retire the meal or take the last portion between this check and
     * the write: a retirement that commits first is seen here, and one that comes
     * after waits for this pick to finish. The model the caller handed in says what
     * it said when their page loaded it.
     *
     * Called after releaseNight(), so the night's own portion is already back in the
     * box and is not counted as held here.
     */
    private function refuseIfNotChoosable(PlanNight $night, Recipe|FreezerItem $meal): void
    {
        $current = $meal instanceof FreezerItem
            ? FreezerItem::query()->lockForUpdate()->findOrFail($meal->getKey())
            : Recipe::query()->lockForUpdate()->findOrFail($meal->getKey());

        $refusal = $this->refusalFor($night, $current, heldByThisNight: false);

        if ($refusal !== null) {
            throw PlanningException::handPickRefused($refusal);
        }
    }

    /**
     * Why this meal cannot go on this night by hand, or null when it can. The
     * rules and their wording are HandPick's; this only reads the row.
     */
    private function refusalFor(PlanNight $night, Recipe|FreezerItem $meal, bool $heldByThisNight = false): ?string
    {
        return HandPick::refusal(
            meal: (string) $meal->name,
            isFreezer: $meal instanceof FreezerItem,
            night: $this->labelOf($night),
            isRetired: $meal->isRetired(),
            portionsLeft: $meal instanceof FreezerItem ? $meal->portions_left : null,
            heldByThisNight: $heldByThisNight,
        );
    }

    /**
     * Does this night hold one of this freezer meal's portions? Always false for a
     * recipe. The night's own hold is the one a choice would hand back.
     */
    private function nightHolds(PlanNight $night, Recipe|FreezerItem $meal): bool
    {
        return $meal instanceof FreezerItem
            && $night->holdsFreezerPortion()
            && (int) $night->freezer_item_id === $meal->getKey();
    }

    /**
     * A night's date as the household reads it ("Tue 13 Jan"), for a sentence.
     */
    private function labelOf(PlanNight $night): string
    {
        return $night->date->format('D j M');
    }

    /**
     * The plan a night belongs to, read fresh: the night may have been moved
     * between plans a moment ago.
     */
    private function planOf(PlanNight $night): ?Plan
    {
        return $night->plan()->first();
    }

    /**
     * Make the grocery list again for every plan a change touched, once the change
     * is saved and not as part of it (MM-24).
     *
     * The household's dinner is the thing they asked for, and the list is worked
     * out from it. So the dinner is committed first, and the list is made in its
     * own transaction after that (GroceryListBuilder::rebuild() is all or nothing).
     * A failure there is reported, not thrown: the household keeps the dinner, the
     * list stays as it was last made, and the next read of it
     * (GroceryListBuilder::currentFor()) makes it again and says on the page if it
     * still cannot. docs/decisions.md ("What MM-24 added") has the reasoning.
     *
     * One exception. A true deadlock (MySQL 1213) raised while this runs inside a
     * caller's own transaction (Retirement, MM-15) has already rolled that whole
     * transaction back. The caller must not carry on and commit what is left of
     * it, so the deadlock is rethrown, and the caller's own DB::transaction rolls
     * back the change it made. A lock-wait timeout (1205) is not a deadlock: MySQL
     * rolls back only the statement, so it is reported like any other failure,
     * even though Laravel rethrows it as a DeadlockException when nested. See
     * App\Support\DatabaseErrors, and docs/decisions.md ("What MM-24 added").
     *
     * Nulls are allowed through so a caller does not have to prove a night still
     * has a plan, and rebuilding is idempotent: a change that left the meals alone
     * (a note-only override, a lock) writes nothing and stamps nothing.
     */
    private function keepGroceriesInStep(?Plan ...$plans): void
    {
        foreach (array_filter($plans) as $plan) {
            try {
                $this->groceries()->rebuild($plan);
            } catch (Throwable $failure) {
                if (DatabaseErrors::isDeadlock($failure) && DB::transactionLevel() > 0) {
                    throw $failure;
                }

                report($failure);
            }
        }
    }

    /**
     * The calendar date an instant falls on in the kitchen.
     *
     * For "now"-shaped arguments only: this converts, so a UTC timestamp late in
     * the evening still reports the day the household is living in.
     */
    private function dateOf(?DateTimeInterface $moment): CarbonImmutable
    {
        return $moment === null
            ? $this->today()
            : CalendarDate::in($moment, HouseholdSettings::timeZone());
    }
}
