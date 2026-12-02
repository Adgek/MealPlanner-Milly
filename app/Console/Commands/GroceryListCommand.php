<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsShoppingDate;
use App\Grocery\GroceryLine;
use App\Grocery\GroceryList;
use App\Grocery\GroceryListBuilder;
use App\Grocery\GroceryListText;
use App\Grocery\GroceryListUpdate;
use App\Grocery\GrocerySection;
use App\Models\Plan;
use App\Planning\MealPlanner;
use App\Planning\NightRuns;
use App\Settings\HouseholdSettings;
use Illuminate\Console\Command;
use Throwable;

/**
 * Print a window's grocery list.
 *
 * The list's front door until the plan page (MM-8) and the Slack post (MM-9)
 * exist — the household can take a terminal's worth of list to the fridge, which
 * is what the list is for (AppPlan.md, section 3). `--text` prints exactly what
 * MM-9 will post.
 */
class GroceryListCommand extends Command
{
    use ReadsShoppingDate;

    protected $signature = 'milly:groceries
        {--shopping-date= : Show the list for this shopping day (YYYY-MM-DD) instead of the next one}
        {--rebuild : Make the list again from the plan as it stands, and say what moved}
        {--text : Print the plain text a chat message carries, and nothing else}';

    protected $description = "Print the grocery list for a shopping window's plan";

    public function handle(): int
    {
        $planner = new MealPlanner;
        $groceries = new GroceryListBuilder(planner: $planner);

        try {
            $window = $this->window($planner);
            $plan = $planner->planFor($window);
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($plan === null) {
            $this->components->error(sprintf(
                'No plan for the %s shop yet. Run `milly:plan` first.',
                $window->shoppingDate->format('D j M'),
            ));

            return self::FAILURE;
        }

        // A list nobody has ever made is not a list somebody is holding, so
        // making it now cannot overwrite anything — and one that has fallen behind
        // an edited recipe or off-ramp is worth correcting before it is read at
        // the fridge. That makes this read a write, which is a decision (MM-7,
        // kept in MM-20) and not a secret: the footer says so whenever it wrote.
        $firstMake = ! $plan->hasGroceryList();
        $update = $this->option('rebuild') || $firstMake || $groceries->isStale($plan)
            ? $groceries->rebuild($plan)
            : null;

        if ($this->option('text')) {
            $this->line($groceries->textFor($plan->refresh()));

            return self::SUCCESS;
        }

        $this->show($plan->refresh(), $groceries->listFor($plan), $update, $firstMake);

        return self::SUCCESS;
    }

    private function show(Plan $plan, GroceryList $list, ?GroceryListUpdate $update, bool $firstMake): void
    {
        // The nights the plan holds, not the span its stored first and last
        // night describe: a plan that gave a night in the middle up to another
        // plan is not buying for it (MM-20).
        $nights = $plan->nights->pluck('date')->all();

        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>Groceries for %s</> — %d %s: %s',
            $plan->shopping_date->format('D j M'),
            NightRuns::count($nights),
            NightRuns::count($nights) === 1 ? 'night' : 'nights',
            NightRuns::label($nights),
        ));

        if ($list->isEmpty()) {
            $this->newLine();
            $this->line('  Nothing to buy for this window.');
            $this->newLine();

            return;
        }

        foreach ($list->allSections() as $section) {
            $this->newLine();
            $this->line('  <options=bold>'.$section->name.'</>'.(
                $section->name === GrocerySection::PANTRY_BASICS ? '  <comment>(look, don’t buy)</comment>' : ''
            ));

            foreach ($section->lines as $line) {
                $this->line($this->row($line));
            }
        }

        $this->footer($plan, $list, $update, $firstMake);
    }

    /**
     * One line of the list, the way it reads at the fridge.
     */
    private function row(GroceryLine $line): string
    {
        $meals = $line->mealsLabel();

        return sprintf(
            '    %s %s%s',
            $line->checked ? '<info>[x]</info>' : '[ ]',
            $line->checked ? '<fg=gray>'.$line->describe().'</>' : $line->describe(),
            $meals === null ? '' : ' <comment>('.$meals.')</comment>',
        );
    }

    private function footer(Plan $plan, GroceryList $list, ?GroceryListUpdate $update, bool $firstMake): void
    {
        $this->newLine();
        $this->line(sprintf(
            '  %d line%s, %d already crossed off.%s',
            $list->count(),
            $list->count() === 1 ? '' : 's',
            $list->checkedCount(),
            $plan->grocery_list_changed_at === null ? '' : sprintf(
                ' Last changed %s.',
                $plan->grocery_list_changed_at
                    ->setTimezone(HouseholdSettings::timeZone())
                    ->format('D j M g:ia'),
            ),
        ));

        // Naming every line of a list that did not exist a moment ago is not
        // news; being told the window is over and the list was left alone is —
        // and so is being told that looking just saved something (MM-20).
        if ($update !== null && $firstMake && $update->leftAlone === null) {
            // Only claim a save that happened: rows already stored but never
            // stamped (written before the stamp, or by hand) can match the plan
            // exactly, and then this look wrote nothing.
            $this->line($update->changedAnything()
                ? '  <comment>First look at this list, so it was made and saved just now.</comment>'
                : '  <comment>First look at this list: it already matched the plan, so nothing was saved.</comment>');
        } elseif ($update !== null) {
            $this->line('  <comment>'.$update->summary().'</comment>');
        }

        // The warning the plan page shows too, and `--text` carries: the list
        // moved after the shop.
        if ($plan->groceryListChangedAfterShopping()) {
            $this->newLine();
            $this->components->warn(GroceryListText::CHANGED_AFTER_SHOPPING);
        }

        $this->newLine();
    }
}
