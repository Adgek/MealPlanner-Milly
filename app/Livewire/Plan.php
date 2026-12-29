<?php

namespace App\Livewire;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Grocery\GroceryList;
use App\Grocery\GroceryListBuilder;
use App\Kitchen\KitchenProjects;
use App\Models\FreezerItem;
use App\Models\Plan as PlanRecord;
use App\Models\PlanGroceryItem;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\Exceptions\PlanningException;
use App\Planning\MealPlanner;
use App\Planning\Pick;
use App\Planning\ShoppingWindow;
use App\Reminders\NextBlocks;
use App\Reminders\PrepLines;
use App\Reminders\PrepReminders;
use App\Review\NightCard;
use App\Review\NightCardBuilder;
use App\Review\Refusal;
use App\Settings\HouseholdSettings;
use App\Vault\RecipeFile\RecipeFileSaved;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/**
 * The plan page (MM-8): review the meals for a shopping window, then cross the
 * grocery list off at the fridge.
 *
 * One page for the two things the household does with a window. Above, the
 * nights: the date, who cooks, how long they have, what is for dinner and how
 * the kids get fed from it, each with the five changes the household can make to
 * one night. Below, the grocery list, with checkboxes both phones share.
 *
 * What it reads, and what it does not re-derive:
 *
 *   - **the nights come through MealPlanner** (`planFor()`, `picksFor()`), which
 *     is the one door to what a window was planned as. `plan_nights.date` holds
 *     one row per night across every plan (MM-6), so the picks are keyed by date
 *     and nothing here queries a date range of its own;
 *   - **the list comes through `GroceryListBuilder::currentFor()`**, never
 *     `listFor()`. A recipe's ingredients or the kid off-ramp inventory can be
 *     edited with no plan involved (MM-15), and `currentFor()` is what brings the
 *     stored list up to date, keeps every tick that still means something, and
 *     stamps the plan so the warning below can fire (MM-7);
 *   - **the warning is `Plan::groceryListChangedAfterShopping()`.** No timestamps
 *     are compared here or in the view.
 *
 * What it writes: every change goes through MealPlanner, which keeps the grocery
 * list in step inside its own transaction, and a tick goes through
 * `PlanGroceryItem::check()`, which settles two phones ticking at once in the
 * database rather than in the row this request happens to be holding.
 *
 * What it refuses: anything at all on a night that has gone by. The planner
 * already refuses a re-roll and a hand-pick there (MM-6); the lock and the
 * one-off override it would allow are refused here, because on this page a night
 * that has passed is the record of what the household cooked.
 */
#[Title('Plan')]
class Plan extends Component
{
    /**
     * Which window is on screen, as the shopping date it is bought on.
     *
     * A date rather than a plan id, because the window exists before the plan
     * does — the page has to be able to show "nothing planned for Sunday yet"
     * and offer to plan it.
     */
    public ?string $shoppingDate = null;

    /**
     * The night whose controls are open, by `plan_nights` id.
     *
     * One at a time: on a phone, six nights' worth of selects at once is a page
     * nobody can read.
     */
    public ?int $changing = null;

    /** The dinner picked by hand: "recipe:7" or "freezer:3". */
    public ?string $meal = null;

    /** The one-off override being typed for the open night. */
    public ?string $cook = null;

    public ?string $timeAvailable = null;

    public string $note = '';

    /** The kitchen project whose "done" is waiting for a yes, by `plan_projects` id (MM-12). */
    public ?int $confirmingProject = null;

    /** What the last change did, in a sentence. */
    public ?string $status = null;

    /** Why the last change did not happen. */
    public ?string $problem = null;

    private ?MealPlanner $planner = null;

    private ?GroceryListBuilder $groceries = null;

    /**
     * The two windows this page offers, keyed by shopping date.
     *
     * @var array<string, array{window: ShoppingWindow, label: string}>|null
     */
    private ?array $windows = null;

    public function mount(): void
    {
        // The way back from a recipe names the shop its dish was tapped on (MM-42). One
        // that is no longer one of the two is an old link: open as usual.
        $shop = request()->query('shop');

        $this->shoppingDate = is_string($shop) && isset($this->windows()[$shop])
            ? $shop
            : $this->windowToOpenOn()->shoppingDate->toDateString();
    }

    // -----------------------------------------------------------------
    // Which window is on screen
    // -----------------------------------------------------------------

    /**
     * Show a different window: the one being cooked out of, or the one the next
     * shop is for.
     */
    public function show(string $shoppingDate): void
    {
        $this->shoppingDate = $shoppingDate;
        $this->closeChanges();
        $this->clearNotices();
    }

    /**
     * Plan a window nobody has planned yet.
     *
     * The page's empty state. Until MM-13 schedules it, `milly:plan` is the only
     * thing that makes a plan, and a page that could only show one would be
     * useless the first time the household opened it.
     */
    public function planTheWindow(): void
    {
        $this->clearNotices();

        try {
            $plan = $this->planner()->planWindow($this->shownWindow());
        } catch (Throwable $failure) {
            $this->problem = Refusal::of($failure) ?? throw $failure;

            return;
        }

        $this->status = sprintf(
            'Planned %s. Re-roll a night, lock one or put a dinner on by hand.',
            $plan->window()->label(),
        );
    }

    // -----------------------------------------------------------------
    // Changing one night
    // -----------------------------------------------------------------

    /**
     * Open one night's controls, with the week's cook and time already in the
     * form so changing one of them does not mean retyping the other.
     */
    public function change(int $night): void
    {
        $this->clearNotices();

        $row = $this->nightToChange($night);

        if ($row === null) {
            return;
        }

        $this->changing = $night;
        $this->meal = null;
        $this->cook = $row->cook->value;
        $this->timeAvailable = $row->time_budget->value;
        $this->note = (string) $row->override_note;
    }

    public function closeChanges(): void
    {
        $this->changing = null;
        $this->meal = null;
        $this->cook = null;
        $this->timeAvailable = null;
        $this->note = '';
    }

    /**
     * Roll one night again. The planner releases what it had — a freezer portion
     * goes back in the stash — and will not hand back the same meal.
     */
    public function reroll(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $this->planner()->rerollNight($row);

            return sprintf('%s is now %s.', $this->dateOf($row), $this->dinnerOn($row));
        });
    }

    public function lock(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $this->planner()->lockNight($row);

            return sprintf(
                '%s is locked: a re-plan will leave it exactly as it is.',
                $this->dateOf($row),
            );
        });
    }

    public function unlock(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $this->planner()->unlockNight($row);

            return sprintf('%s is unlocked, so the picker can choose it again.', $this->dateOf($row));
        });
    }

    /**
     * Put a particular recipe or freezer meal on the night, and lock it.
     *
     * The household's own choice, so the picking rules get no vote (MM-6) — and
     * **the lock is what makes that true of the other phone too.** Without it, a
     * tab still showing the Re-roll button from a minute ago would roll the
     * choice away, and a one-off change to who cooks would have the picker
     * quietly swap a 60-minute project off a 30-minute night. A lock is exactly
     * the sentence "this is the dinner for this date", which is what choosing one
     * by hand means; the page says so, and offers the unlock.
     *
     * What is still refused is what MM-19 keeps: a freezer meal with no portion left
     * in the box, which two phones can both reach for, and a meal taken out of the
     * vault. The planner says why in a sentence, and this page shows it.
     */
    public function choose(int $night): void
    {
        $this->clearNotices();

        $meal = $this->chosenMeal();

        if ($meal === null) {
            $this->problem = ($this->meal === null || trim($this->meal) === '')
                ? 'Pick a dinner first, then put it on the night.'
                : 'That dinner is not in the vault any more. Pick another one.';

            return;
        }

        $this->onNight($night, function (PlanNight $row) use ($meal): string {
            $this->planner()->chooseMeal($row, $meal, lock: true);

            return sprintf(
                '%s is now %s, and locked: a re-roll or a re-plan leaves it alone. Unlock it to give the night back to the picker.',
                $this->dateOf($row),
                $this->dinnerOn($row),
            );
        });
    }

    /**
     * Change who cooks or how much time there is, for this date only.
     *
     * The weekly schedule in Settings is untouched, and a re-plan keeps the
     * override. If the dinner no longer fits the night the planner picks again,
     * so the outcome is read back off the night rather than promised in advance.
     */
    public function overrideNight(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $was = $this->planner()->nightPick($row)->mealKey();

            // The night's own cook and time when the form has none, so pressing
            // this always means what the button says: this date is pinned, even
            // if what it is pinned to is what the week already said.
            $this->planner()->setOverride(
                $row,
                cook: CookAssignment::tryFrom((string) $this->cook) ?? $row->cook,
                timeBudget: EffortTier::tryFrom((string) $this->timeAvailable) ?? $row->time_budget,
                // The box as it stands, empty included: emptying it is how the
                // household takes a reason back.
                note: $this->typedNote(),
            );

            $row->refresh();

            return sprintf(
                '%s is just for this date now: %s.%s',
                $this->dateOf($row),
                $this->cookAndTimeOn($row),
                $this->dinnerNews($row, $was),
            );
        });
    }

    /**
     * Nobody is cooking: leftovers, travel or eating out.
     *
     * An override to nobody, which is what the plan records a night off as
     * (MM-6). The meal goes and its freezer portion comes back, lock and all,
     * because a lock says "keep this dinner" and the household has just said
     * there isn't one — so nothing is bought for the night either.
     *
     * The reason stored is theirs or nothing. "Leftovers or eating out" is this
     * page's way of describing the button, and writing it into the night as
     * though they had typed it puts words in their mouth: it comes back in the
     * box the next time the night is opened, and reads on the card as their own.
     */
    public function nightOff(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $this->planner()->setOverride(
                $row,
                cook: CookAssignment::Nobody,
                note: $this->typedNote(),
            );

            return sprintf(
                '%s is a night off: nothing to cook, and nothing bought for it.',
                $this->dateOf($row),
            );
        });
    }

    /**
     * Drop the one-off change and put the night back on the normal week.
     */
    public function backToTheWeek(int $night): void
    {
        $this->onNight($night, function (PlanNight $row): string {
            $was = $this->planner()->nightPick($row)->mealKey();

            $this->planner()->clearOverride($row);
            $row->refresh();

            return sprintf(
                '%s is back on the normal week: %s.%s',
                $this->dateOf($row),
                $this->cookAndTimeOn($row),
                $this->dinnerNews($row, $was),
            );
        });
    }

    // -----------------------------------------------------------------
    // The fridge
    // -----------------------------------------------------------------

    /**
     * Cross a line off the list.
     *
     * The tick is written by `PlanGroceryItem::check()`, which makes the
     * condition part of the update: both partners can be holding a row that says
     * unticked, and a guard read off this request would let them both write and
     * move the timestamp (MM-7). The first tick wins, the second is a no-op, and
     * the phone that lost re-reads the list and shows the tick that won.
     *
     * Crossing off and putting back are two actions rather than one toggle,
     * because what the household taps is what they mean. A toggle would send
     * whatever the line is now and ask for the other thing, so the phone whose
     * screen was a few seconds old would take a line the other phone had just
     * crossed off and put it back on the list.
     */
    public function tick(int $line): void
    {
        $this->clearNotices();

        $this->lineOn($line)?->check();
    }

    /**
     * Put a line back on the list: we do not have it after all.
     */
    public function untick(int $line): void
    {
        $this->clearNotices();

        $this->lineOn($line)?->uncheck();
    }

    /**
     * The line a checkbox belongs to, read off the plan on screen so a row from
     * another window cannot be ticked from here.
     */
    private function lineOn(int $line): ?PlanGroceryItem
    {
        $item = $this->shownPlan()?->groceryItems()->whereKey($line)->first();

        if ($item === null) {
            $this->problem = 'That line is not on the list any more. Here is the list as it stands.';
        }

        return $item;
    }

    // -----------------------------------------------------------------
    // The prep block and the stash (MM-12)
    // -----------------------------------------------------------------

    /**
     * Ask before marking a project done: a mis-tap would add a whole batch to the
     * freezer count, and there is no undo. Inline, like the removals on /kitchen
     * (x-confirm-panel), so it works on a phone with nothing over the page.
     */
    public function confirmProjectDone(int $placement): void
    {
        $this->clearNotices();
        $this->confirmingProject = $placement;
    }

    public function cancelProjectDone(): void
    {
        $this->confirmingProject = null;
    }

    /**
     * Mark a kitchen project on this window's prep block done: the kitchen's date
     * goes on it, and what it made goes in the freezer count.
     *
     * KitchenProjects::markDone() decides on rows it reads under a lock, so two
     * phones tapping at once add the portions once, and the second is told so in a
     * sentence (App\Review\Refusal), never a 500. The page asks first
     * (confirmProjectDone()), because a mis-tap adds a whole batch to the count.
     */
    public function markProjectDone(int $placement): void
    {
        $this->clearNotices();
        $this->confirmingProject = null;

        $row = $this->shownPlan()?->projects()->whereKey($placement)->first();

        if ($row === null) {
            $this->problem = 'That kitchen project is not on this window’s prep block. Here it is as it stands.';

            return;
        }

        try {
            $this->status = $this->kitchen()->markDone($row)->sentence();
        } catch (Throwable $failure) {
            $this->problem = Refusal::of($failure) ?? throw $failure;
        }
    }

    /**
     * What the page shows of the kitchen: the prep block in this window (or when
     * the next one is), the projects on it, and the stash. A fixed number of
     * queries, whatever the household keeps, because the page polls every 10
     * seconds (PlanPageProjectsTest counts them).
     *
     * @return array<string, mixed>
     */
    private function kitchenFor(ShoppingWindow $window, ?PlanRecord $plan): array
    {
        $kitchen = $this->kitchen();
        $threshold = HouseholdSettings::lowFreezerStashPortions();
        $block = HouseholdSettings::prepBlock();
        $calendar = $this->planner()->calendar();
        $prepDate = $kitchen->placement()->prepDateIn($window);
        $nextBlock = null;

        if ($prepDate === null) {
            // Counted from the window on screen, not from now: on the next shop's
            // tab, a block in the window being cooked out of is not "next" for it.
            $next = $kitchen->placement()->nextBlockOnOrAfter($window->firstNight);
            $nextBlock = sprintf(
                'No prep block in these nights. The next one is %s, bought for by the %s shop.',
                $next->format('D j M'),
                $calendar->windowCovering($next)->shoppingDate->format('D j M'),
            );
        }

        return [
            // Which shop buys for it is said out loud, because on a shopping day it
            // is the shop before, like that night's dinner (MM-6).
            'prepBlockLabel' => $prepDate === null ? null : sprintf(
                '%s, %s, bought for on the %s shop, like that night’s dinner.',
                $prepDate->format('D j M'),
                NextBlocks::timeRange(
                    HouseholdSettings::at($block['start'], $prepDate),
                    HouseholdSettings::at($block['end'], $prepDate),
                ),
                $calendar->windowCovering($prepDate)->shoppingDate->format('D j M'),
            ),
            'nextPrepBlock' => $nextBlock,
            'projects' => $plan === null ? collect() : $kitchen->onPlan($plan),
            'stash' => $kitchen->stash($threshold),
            'lowThreshold' => $threshold,
            'kitchenToday' => $this->planner()->today(),
        ];
    }

    // -----------------------------------------------------------------
    // The kitchen clock
    // -----------------------------------------------------------------

    /**
     * The time in the kitchen, which is the clock that decides what counts as a
     * night that has gone by.
     *
     * The app computes in UTC, so this has to convert: it is the display half of
     * the rule that instants are stored absolute and rendered local. Pass a time
     * zone to format without reading the setting.
     */
    public function householdTime(?string $timeZone = null): string
    {
        return Carbon::now()
            ->setTimezone($timeZone ?? $this->householdTimeZone())
            ->format('D j M, g:i:s a');
    }

    /**
     * The household's time zone, as the clock's label.
     */
    public function householdTimeZone(): string
    {
        return HouseholdSettings::timeZone();
    }

    // -----------------------------------------------------------------
    // Rendering
    // -----------------------------------------------------------------

    /**
     * Drawn with every setting read once (HouseholdSettings::readingOnce(), as the
     * dashboard does): the page polls every 10 seconds, and each cook's name, the
     * time zone and the kitchen's settings were a query apiece — 35 a poll by the
     * time MM-12 added the prep block and the stash. Nothing here writes a setting.
     */
    public function render(): View
    {
        return HouseholdSettings::readingOnce(fn () => $this->draw());
    }

    private function draw(): View
    {
        $window = $this->shownWindow();
        $plan = $this->planner()->planFor($window);

        $list = $plan === null ? null : $this->listOf($plan);

        return view('livewire.plan', [
            'windows' => $this->windows(),
            'window' => $window,
            'plan' => $plan,
            'cards' => $plan === null ? [] : $this->cardsFor($plan),
            // After the cards, which load the nights and their recipes.
            'ahead' => $plan === null ? [] : $this->aheadOn($plan),
            // Beside the cards and not on them: the dashboard and Slack build the same
            // NightCard, and the warning is for this page alone (MM-49).
            'unhealthyRows' => $plan === null ? [] : $this->planner()->unhealthyRowWarnings($plan),
            'photos' => $plan === null ? [] : $this->photosOn($plan),
            'recipes' => $plan === null ? [] : $this->recipesOn($plan),
            'list' => $list,
            // Asked after the read above, because that read is what can stamp it.
            'changedAfterShopping' => $plan?->groceryListChangedAfterShopping() ?? false,
            'shopMoment' => $plan?->shoppingMoment(),
            'mealChoices' => $this->changing === null ? [] : $this->mealChoices(),
            'cookChoices' => $this->cookChoices(),
            'timeChoices' => $this->timeChoices(),
            ...$this->kitchenFor($window, $plan),
            // Read here rather than from the view: the view is drawn after
            // render() returns, outside the one settings read.
            'kitchenTimeZone' => $this->householdTimeZone(),
        ]);
    }

    /**
     * The list to show, which is a read that can write (MM-7).
     *
     * currentFor(), not listFor(): the stored list is made again first if the
     * window asks for something else, which is the only way an edited recipe or
     * off-ramp reaches the fridge — and it stamps the plan, so the warning above
     * it is true.
     *
     * That rebuild holds the window's rows, so the other phone's rebuild can
     * time out against it — and this one runs on a poll, where a 500 is a white
     * screen nobody asked for. Then, and only then, the stored list is shown
     * **and said to be** the stored one: the next poll catches up.
     */
    private function listOf(PlanRecord $plan): GroceryList
    {
        try {
            return $this->groceries()->currentFor($plan);
        } catch (Throwable $failure) {
            // Not a 500 (MM-24): the planner has already saved the dinner, and the
            // list is what could not be made. Anything that is not a lock conflict
            // is reported rather than hidden, with what a 500 would have logged.
            if (! Refusal::isLockConflict($failure)) {
                report($failure);
            }

            $this->problem ??= Refusal::listNotMade($failure);

            return $this->groceries()->listFor($plan);
        }
    }

    /**
     * One card per night, in night order.
     *
     * The dinners come from `MealPlanner::picksFor()` so a night reads here
     * exactly as it does in `milly:plan` and in MM-9's post, keyed by date
     * because one night has one dinner across every plan there is (MM-6).
     *
     * @return array<int, NightCard>
     */
    private function cardsFor(PlanRecord $plan): array
    {
        $picks = [];

        foreach ($this->planner()->picksFor($plan) as $pick) {
            $picks[$pick->night->date->toDateString()] = $pick;
        }

        $cards = [];

        foreach ($plan->nights as $night) {
            $pick = $picks[$night->date->toDateString()] ?? $this->planner()->pickFor($night);
            $cards[] = NightCardBuilder::for($night, $pick);
        }

        return $cards;
    }

    /**
     * What each night asks to be started ahead (MM-37), by the night's id: the lines
     * App\Reminders\PrepLines makes from PrepReminders::tasksFrom(), the tasks the
     * dashboard and the Slack prep reminder read, so the three agree.
     *
     * A night that has gone by asks nothing. One more query on a poll, for the
     * recipes' steps; the nights, their recipes and freezer meals are already loaded.
     *
     * @return array<int, array<int, string>> the night's id => its lines
     */
    private function aheadOn(PlanRecord $plan): array
    {
        $plan->nights->loadMissing('recipe.prepSteps');

        $coming = $plan->nights->reject(fn (PlanNight $night) => $night->hasPassed());
        $byDate = PrepLines::fromSettings()->byNight(
            PrepReminders::tasksFrom($coming),
            Carbon::now()->toImmutable(),
        );

        $lines = [];

        foreach ($coming as $night) {
            $lines[(int) $night->getKey()] = $byDate[$night->date->toDateString()] ?? [];
        }

        return $lines;
    }

    /**
     * Each night's photo circle, by the night's id: null shows the dish's tinted
     * icon instead (docs/design.md, "Photos"). From each recipe's `photo` key,
     * loaded with the nights already, so no query; Recipe::photoUrl() also checks
     * the files are there, so a restore without its photos shows the icon.
     *
     * @return array<int, string|null>
     */
    private function photosOn(PlanRecord $plan): array
    {
        $photos = [];

        foreach ($plan->nights as $night) {
            $photos[(int) $night->getKey()] = $this->photoOf($night);
        }

        return $photos;
    }

    /**
     * The recipe on each night that has one, by the night's id: its dish opens the
     * recipe's card (MM-41). A freezer meal, a night off and a night nothing fitted
     * have no recipe to open.
     *
     * @return array<int, int>
     */
    private function recipesOn(PlanRecord $plan): array
    {
        return $plan->nights
            ->filter(fn (PlanNight $night): bool => $night->selection === NightSelection::Recipe && $night->recipe !== null)
            ->mapWithKeys(fn (PlanNight $night): array => [(int) $night->getKey() => (int) $night->recipe_id])
            ->all();
    }

    /**
     * A recipe's photo, the small square file (MM-35), or null for no photo, a
     * freezer meal, a night off and a night nothing fitted.
     */
    private function photoOf(PlanNight $night): ?string
    {
        return $night->selection === NightSelection::Recipe ? $night->recipe?->photoUrl() : null;
    }

    // -----------------------------------------------------------------
    // The window on screen
    // -----------------------------------------------------------------

    /**
     * The two windows the page offers: the one the household is cooking out of,
     * and the one the next shop is for.
     *
     * Both, because the page is for both things the household does here. At the
     * fridge on a shopping morning the window that matters is the one being
     * bought for; on a Tuesday it is the one tonight's dinner is in — which is
     * also the only way a night that has gone by appears on this page at all.
     *
     * @return array<string, array{window: ShoppingWindow, label: string}>
     */
    private function windows(): array
    {
        if ($this->windows !== null) {
            return $this->windows;
        }

        $planner = $this->planner();
        $windows = [];

        foreach ([
            'Cooking now' => $planner->currentWindow(),
            'Next shop' => $planner->nextWindow(),
        ] as $label => $window) {
            $windows[$window->shoppingDate->toDateString()] = [
                'window' => $window,
                'label' => $label,
            ];
        }

        return $this->windows = $windows;
    }

    /**
     * The window being shown, falling back to the one the page would have opened
     * on.
     *
     * A page left open overnight can be pointed at a window that is no longer one
     * of the two: it moves on rather than showing a window nothing can be done
     * with.
     */
    private function shownWindow(): ShoppingWindow
    {
        $shown = $this->windows()[(string) $this->shoppingDate] ?? null;

        if ($shown !== null) {
            return $shown['window'];
        }

        $window = $this->windowToOpenOn();
        $this->shoppingDate = $window->shoppingDate->toDateString();

        return $window;
    }

    /**
     * Which window the page opens on.
     *
     * The one the next shop is for: that is the window the household reviews the
     * evening before, and the one they tick off at the fridge. If it has not been
     * planned yet and the window they are cooking out of has, it opens on that
     * instead — changing tonight's dinner is the other thing this page is for.
     */
    private function windowToOpenOn(): ShoppingWindow
    {
        $planner = $this->planner();
        $next = $planner->nextWindow();

        if ($planner->planFor($next) !== null) {
            return $next;
        }

        $current = $planner->currentWindow();

        return $planner->planFor($current) === null ? $next : $current;
    }

    private function shownPlan(): ?PlanRecord
    {
        return $this->planner()->planFor($this->shownWindow());
    }

    // -----------------------------------------------------------------
    // Doing something to a night
    // -----------------------------------------------------------------

    /**
     * Run a change against one night of the window on screen, and say what it
     * did — or why it did not happen.
     *
     * One place turns a failure into a sentence (App\Review\Refusal): the planner
     * refusing, a row the other phone removed, or both phones writing at once.
     * The household gets words they can act on rather than a 500.
     *
     * @param  Closure(PlanNight): string  $change
     */
    private function onNight(int $id, Closure $change): void
    {
        $this->clearNotices();

        $night = $this->nightToChange($id);

        if ($night === null) {
            return;
        }

        try {
            $this->status = $change($night);
        } catch (Throwable $failure) {
            // The planner refusing, a row the other phone removed, or both
            // phones writing at once. Anything else is a bug and stays a 500,
            // because an error nobody can see is how one lives for months.
            $this->problem = Refusal::of($failure) ?? throw $failure;
        }
    }

    /**
     * The night a control belongs to, if it is still one this page may change.
     *
     * Read off the plan on screen, so an id from another window cannot be driven
     * from here, and refused outright once the night has gone by: the planner
     * refuses a re-roll or a hand-pick there, and the lock and the one-off
     * override it would allow are refused here, because the night is now the
     * record of what the household cooked.
     *
     * Either way this sets `$problem` and returns null, so the caller can stop.
     */
    private function nightToChange(int $id): ?PlanNight
    {
        $night = $this->shownPlan()?->nights()->with(['recipe', 'freezerItem'])->whereKey($id)->first();

        if ($night === null) {
            $this->problem = 'That night is not part of the window on screen. Here it is as it stands.';

            return null;
        }

        if ($night->hasPassed()) {
            // The planner's own words, so the refusals this page adds read
            // exactly like the ones it passes on.
            $this->problem = Refusal::of(PlanningException::pastNight($night));

            return null;
        }

        return $night;
    }

    /**
     * The dinner the planner has just left on a night, read back rather than
     * assumed: a re-roll that found nothing better keeps the meal it had.
     */
    private function dinnerOn(PlanNight $night): string
    {
        return $this->planner()->nightPick($night->load(['recipe', 'freezerItem']))->describe();
    }

    /**
     * What a change did to the dinner, when it did anything.
     *
     * Read off the night afterwards, never promised in advance: an override or a
     * return to the week can send the planner looking for another meal, and it
     * can come back with nothing. A night left with somebody cooking and nothing
     * to cook has to say so — a banner that reads like a success over an empty
     * night is how the household gets to 5pm with no dinner and no warning.
     */
    private function dinnerNews(PlanNight $night, ?string $was): string
    {
        $night->load(['recipe', 'freezerItem']);
        $pick = $this->planner()->nightPick($night);

        if (! $night->hasMeal() && $night->cook->cooks()) {
            return ' Nothing fits it now: add something that does, or put a dinner on by hand.';
        }

        return $pick->mealKey() === $was ? '' : ' The dinner is now '.$pick->describe().'.';
    }

    /**
     * "Milly, 15-min chaos (capped from 60-min+ project)": the cook under the
     * household's name and the time the picker will actually allow, so the
     * sentence after a change agrees with the card under it (MM-20).
     */
    private function cookAndTimeOn(PlanNight $night): string
    {
        $time = $this->planner()->nightPick($night)->timeLabel();

        return HouseholdSettings::cookLabel($night->cook).($time === null ? '' : ', '.$time);
    }

    private function dateOf(PlanNight $night): string
    {
        return $night->date->format('D j M');
    }

    private function clearNotices(): void
    {
        $this->status = null;
        $this->problem = null;
    }

    /**
     * The reason box as the household has left it.
     *
     * Empty is an answer rather than a missing one: the planner reads an empty
     * string as "there is no reason any more" and null as "leave what is there",
     * and a box somebody has just emptied means the first.
     */
    private function typedNote(): string
    {
        return trim($this->note);
    }

    // -----------------------------------------------------------------
    // What the household can choose from
    // -----------------------------------------------------------------

    /**
     * The dinner picked by hand, if it is still something that can be planned.
     *
     * The vault only: a retired recipe or stash item is not offered, because
     * retiring it is the household saying they are not making it again (MM-15).
     */
    private function chosenMeal(): Recipe|FreezerItem|null
    {
        [$kind, $id] = array_pad(explode(':', (string) $this->meal, 2), 2, null);

        if ($id === null || ! ctype_digit($id)) {
            return null;
        }

        return match ($kind) {
            'recipe' => Recipe::query()->inTheVault()->find((int) $id),
            'freezer' => FreezerItem::query()->inTheVault()->find((int) $id),
            default => null,
        };
    }

    /**
     * Everything that could be put on this night by hand, grouped (MM-19).
     *
     * Asked of the planner before anything is offered: a choice it would refuse is
     * left out, so the household is not offered a tap that fails. A meal already on
     * another night of the window is still offered, labelled with where it is, since
     * a repeat is the household's to choose. So is an unhealthy one that would go over
     * the limit in Settings, labelled with how many that makes in a row (MM-49).
     * Freezer meals with nothing in the box are left out too, and the hint says so.
     *
     * @return array<string, string|array<string, string>>
     */
    private function mealChoices(): array
    {
        $night = $this->shownPlan()?->nights()->whereKey($this->changing)->first();

        if ($night === null || $night->hasPassed()) {
            return [];
        }

        $recipes = [];
        $freezer = [];

        foreach ($this->planner()->handPickChoicesFor($night) as $choice) {
            if (! $choice->choosable()) {
                continue;
            }

            $meal = $choice->meal;
            $label = $choice->isFreezer()
                ? sprintf(
                    '%s — %d %s left',
                    $meal->name,
                    $choice->portionsAvailable,
                    $choice->portionsAvailable === 1 ? 'portion' : 'portions',
                )
                : $meal->name.' — '.$meal->effort_tier->label();

            if ($choice->alreadyOn !== null) {
                $label .= ' ('.$choice->alreadyOn.')';
            }

            // It can still be chosen: the household's pick stands (MM-49).
            if ($choice->unhealthyRow !== null) {
                $label .= ' ('.$choice->unhealthyRow.')';
            }

            // Offered, since a hand-pick is the household's choice (MM-19), but
            // saying what a recipe file left open: the picker itself skips it
            // until it is saved in the editor (MM-29).
            if ($meal instanceof Recipe && $meal->isWaitingToBeChecked()) {
                $label .= ' (still to check: '.RecipeFileSaved::fieldList($meal->to_check).')';
            }

            if ($choice->isFreezer()) {
                $freezer[$choice->key()] = $label;
            } else {
                $recipes[$choice->key()] = $label;
            }
        }

        return array_filter([
            '' => 'Pick a dinner…',
            'From the vault' => $recipes,
            'From the freezer' => $freezer,
        ], fn ($group) => $group !== []);
    }

    /**
     * Who could be cooking, under the household's own names (MM-4).
     *
     * @return array<string, string>
     */
    private function cookChoices(): array
    {
        $choices = [];

        foreach (CookAssignment::cases() as $cook) {
            $choices[$cook->value] = HouseholdSettings::cookLabel($cook);
        }

        return $choices;
    }

    /**
     * How much time the night has — the same tiers a recipe's effort is in, which
     * is what lets the picker match them (MM-6).
     *
     * @return array<string, string>
     */
    private function timeChoices(): array
    {
        $choices = [];

        foreach (EffortTier::cases() as $tier) {
            $choices[$tier->value] = $tier->label();
        }

        return $choices;
    }

    private function planner(): MealPlanner
    {
        return $this->planner ??= new MealPlanner;
    }

    private function kitchen(): KitchenProjects
    {
        return $this->planner()->kitchen();
    }

    /**
     * The grocery list, reading the window through the same planner as the page.
     */
    private function groceries(): GroceryListBuilder
    {
        // From the container, so a test can stand in a list that cannot be made.
        return $this->groceries ??= app(GroceryListBuilder::class);
    }
}
