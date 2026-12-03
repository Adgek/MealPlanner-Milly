<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsShoppingDate;
use App\Planning\MealPlanner;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use App\Slack\Exceptions\PlanAlreadyPosted;
use App\Slack\PlanPost;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Post the plan and the grocery list for a shop to the household channel (MM-9).
 *
 * Three ways to run it:
 *
 *   - **`milly:post-plan`** with no flags is what the scheduler runs every minute. It
 *     posts the shop whose post is due (the evening before it, at `plan_post_time`),
 *     and does nothing when nothing is due or the shop is already posted. Running it
 *     twice, or late, cannot post a shop twice (ShoppingDayPost::claim()).
 *   - **`--now`** posts the next shop's plan at once, whatever the time. This is the
 *     send-now for testing (docs/demos/MM-9.md).
 *   - **`--shopping-date=`** does the same for the shop on that date, as `milly:plan`
 *     does.
 *
 * **`--dry-run`** prints the post exactly as it would be sent, and saves and sends
 * nothing. It needs no Slack token, so the text can be checked before the household
 * has set one up.
 */
class PostPlanCommand extends Command
{
    use ReadsShoppingDate;

    protected $signature = 'milly:post-plan
        {--now : Post the next shop\'s plan now, whatever the time is}
        {--shopping-date= : Post the plan for the shop on this date (YYYY-MM-DD) instead of the due one}
        {--dry-run : Print the post as it would be sent, and send and save nothing}';

    protected $description = 'Post the plan and the grocery list for the shop to the household Slack channel';

    public function handle(): int
    {
        $post = new PlanPost(app(MealPlanner::class));
        $now = CarbonImmutable::now();
        $chosen = $this->option('now') || $this->input->hasParameterOption('--shopping-date');

        try {
            if ($this->option('dry-run')) {
                $this->preview($post, $now, $chosen);

                return self::SUCCESS;
            }

            return $chosen ? $this->sendChosen($post) : $this->sendIfDue($post, $now);
        } catch (Throwable $exception) {
            // A sentence a person can act on, never a stack trace (MM-9).
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The scheduled run: post the due shop, once, and say nothing when there is
     * nothing to do.
     */
    private function sendIfDue(PlanPost $post, CarbonImmutable $now): int
    {
        $window = $post->dueWindow($now);

        if ($window === null) {
            $next = $post->nextPost($now);

            $this->whenVerbose(sprintf(
                'Nothing is due. The next plan goes out for the shop on %s, at %s on %s.',
                $next['shop']->format('D j M'),
                HouseholdSettings::planPostTime(),
                $next['postsAt']->format('D j M'),
            ));

            return self::SUCCESS;
        }

        if ($post->recordFor($window)?->isPosted()) {
            $this->whenVerbose(sprintf('The plan for the shop on %s is already posted.', $window->shoppingDate->format('D j M')));

            return self::SUCCESS;
        }

        return $this->send($post, $window);
    }

    /**
     * `--now` or `--shopping-date`: post the window the person named, now.
     */
    private function sendChosen(PlanPost $post): int
    {
        return $this->send($post, $this->window(app(MealPlanner::class)));
    }

    private function send(PlanPost $post, ShoppingWindow $window): int
    {
        try {
            $sent = $post->send($window);
        } catch (PlanAlreadyPosted $refused) {
            // Refused rather than sent again (MM-9): said plainly, exit non-zero.
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Posted the plan for the shop on %s to %s.',
            $window->shoppingDate->format('D j M'),
            (string) config('services.slack.notifications.channel'),
        ));

        if (! $sent['listPosted']) {
            $this->components->warn('The grocery list could not be made just now, so the post says so. The plan page tries again.');
        }

        return self::SUCCESS;
    }

    /**
     * `--dry-run`: the text as it would be sent, and whether a real send would be
     * refused. The window is the one a send would use: the one named, the due one, or
     * the next shop's.
     */
    private function preview(PlanPost $post, CarbonImmutable $now, bool $chosen): void
    {
        $planner = app(MealPlanner::class);

        if ($chosen) {
            $window = $this->window($planner);
        } else {
            $window = $post->dueWindow($now)
                ?? $planner->windowFor($post->nextPost($now)['shop']);
        }

        $preview = $post->preview($window);

        $this->components->info(sprintf(
            'Preview for the shop on %s. Nothing was saved and nothing was sent.',
            $window->shoppingDate->format('D j M'),
        ));

        $this->newLine();
        $this->line($preview['text']);
        $this->newLine();

        $record = $post->recordFor($window);

        if ($record?->isPosted()) {
            $this->components->warn('This shop is already posted, so a real send would be refused.');
        } elseif ($record !== null) {
            $this->components->warn('A post for this shop is under way, so a real send would be refused.');
        }

        if (! $preview['listPosted']) {
            $this->components->warn('The grocery list could not be made just now, so the post would say so.');
        }
    }

    private function whenVerbose(string $line): void
    {
        if ($this->output->isVerbose()) {
            $this->components->info($line);
        }
    }
}
