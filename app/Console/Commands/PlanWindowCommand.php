<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsShoppingDate;
use App\Enums\NightSelection;
use App\Kitchen\ProjectCard;
use App\Planning\MealPlanner;
use App\Planning\NightRuns;
use App\Planning\Pick;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use Illuminate\Console\Command;
use Throwable;

/**
 * Plan the next shopping window and print it.
 *
 * The picker's front door until the plan page (MM-8) and the Slack post (MM-9)
 * exist — and after that, still the way to see what the rules did and why a
 * night came out empty.
 */
class PlanWindowCommand extends Command
{
    use ReadsShoppingDate;

    protected $signature = 'milly:plan
        {--shopping-date= : Plan the window for this shopping day (YYYY-MM-DD) instead of the next one}
        {--seed= : Roll with a fixed seed, so the same plan comes out twice}
        {--replan : Roll every night again, keeping the ones that are locked}
        {--dry-run : Show what it would choose without saving anything}';

    protected $description = "Plan the next shopping window's dinners and print them";

    public function handle(): int
    {
        $planner = app(MealPlanner::class);
        $seed = $this->option('seed') === null ? null : (int) $this->option('seed');
        $dryRun = (bool) $this->option('dry-run');
        $replan = (bool) $this->option('replan');

        try {
            $window = $this->window($planner);

            $plan = $dryRun ? null : $planner->planWindow($window, $seed, $replan);
            [$picks, $projects] = $dryRun
                ? $planner->previewWindowAndBlock($window, $seed, $replan)
                : [$planner->picksFor($plan), $planner->kitchen()->onPlan($plan)->all()];
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->heading($window, $dryRun);
        $this->table(
            ['Night', 'Cook', 'Time', 'Dinner', 'Note'],
            array_map(fn (Pick $pick) => $this->row($pick), $picks),
        );
        // The dinners are saved even when the list is not (MM-24): say so, rather
        // than printing "Planned" as though the shop were ready.
        $listBehind = $plan !== null && $planner->groceries()->isStale($plan);

        $this->prepBlock($projects, $dryRun);

        $this->footer($picks, $dryRun, $listBehind);

        return self::SUCCESS;
    }

    private function heading(ShoppingWindow $window, bool $dryRun): void
    {
        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>Shopping %s</> — %d %s: %s',
            $window->shoppingDate->format('D j M'),
            $window->nightCount(),
            $window->nightCount() === 1 ? 'night' : 'nights',
            NightRuns::label($window->nights()),
        ));

        if ($dryRun) {
            $this->line('  <comment>Dry run: nothing was saved.</comment>');
        }

        $this->newLine();
    }

    /**
     * @return array<int, string>
     */
    private function row(Pick $pick): array
    {
        return [
            $pick->night->label(),
            // The household's own name for the cook, not the enum's: renaming a
            // cook in Settings has to rename them here too (MM-4).
            HouseholdSettings::cookLabel($pick->night->cook).($pick->night->overridesSchedule ? ' *' : ''),
            // The time the picker allowed, and the week's when the solo cap
            // narrowed it — not the week's alone, which on her solo Saturday is
            // an hour nobody had (MM-20). Blank on a night nobody cooks.
            $pick->timeLabel() ?? '',
            $pick->describe(),
            $this->note($pick),
        ];
    }

    /**
     * The note column: the household's one-off reason for the date, and then
     * whatever the planner and the picker have to say about the night — each on
     * its own line, because they are two different people talking.
     *
     * Both, always (MM-20). The household's reason used to be printed *instead*
     * of the planner's, so on exactly the night they had changed, "Kept Chili:
     * nothing else fits." went missing.
     *
     * The household's line carries the same star as the Cook column: it is the
     * reason for the one-off change. Not on a night off, whose dinner line
     * already says it, as NightCard::householdNote() does on the page. The picker's reason is rendered here rather
     * than stored, with the household's own name for the cook: the enum's label
     * reads fine ("Partner") right up until somebody types their name in
     * Settings (MM-4).
     */
    private function note(Pick $pick): string
    {
        return implode("\n", array_filter([
            match (true) {
                ! $pick->night->overridesSchedule => null,
                // A night off: the Dinner column already reads "Nobody
                // cooking — Out for dinner", so the reason is not said twice
                // on one row. The star in the Cook column still marks it.
                $pick->selection === NightSelection::NightOff => null,
                default => '* '.($pick->night->note ?? 'one-off change for this date'),
            },
            $pick->explain(HouseholdSettings::cookLabel(...)),
        ]));
    }

    /**
     * The kitchen projects the plan put on its prep block (MM-12), in the plan
     * page's words — or, on a dry run, would have: the preview rolls them back
     * with everything else, but hands them back as plain values first.
     *
     * @param  array<int, ProjectCard>  $projects
     */
    private function prepBlock(array $projects, bool $dryRun): void
    {
        if ($projects === []) {
            return;
        }

        $this->newLine();
        $this->line(sprintf(
            '  Prep block %s: %s. Their ingredients %s on the list.',
            $projects[0]->prepDate->format('D j M'),
            implode(', ', array_map(
                fn (ProjectCard $project) => $project->name.' ('.$project->status().')',
                $projects,
            )),
            $dryRun ? 'would be' : 'are',
        ));
    }

    /**
     * @param  array<int, Pick>  $picks
     */
    private function footer(array $picks, bool $dryRun, bool $listBehind): void
    {
        $unfilled = array_filter(
            $picks,
            fn (Pick $pick) => $pick->selection === NightSelection::NothingFits,
        );

        if ($unfilled !== []) {
            $this->newLine();
            $this->components->warn(sprintf(
                '%d night(s) have nothing that fits. The rest of the plan stands.',
                count($unfilled),
            ));
        }

        // What the star means, on the runs that print one: it marks the
        // household's own change, so their reason is never mistaken for the
        // planner's (MM-20).
        if (array_filter($picks, fn (Pick $pick) => $pick->night->overridesSchedule) !== []) {
            $this->newLine();
            $this->line('  * Just this date: your one-off change and your reason for it. The normal week is untouched.');
        }

        if ($listBehind) {
            $this->newLine();
            $this->components->warn('The shopping list could not be made just now, so it is the one last made. /plan will try again when it is opened.');
        }

        if (! $dryRun) {
            $this->newLine();
            $this->line('  <info>Saved.</info> Re-roll a night, lock one or swap it on the plan page.');
        }

        $this->newLine();
    }
}
