<?php

namespace App\Console\Commands;

use App\Alerts\MissedPostAlert;
use App\Console\Commands\Concerns\ReadsShoppingDate;
use App\Planning\MealPlanner;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use App\Slack\PlanPost;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Post the plan and the grocery list for a shop to the household channel (MM-9).
 *
 * Four ways to run it:
 *
 *   - **`milly:post-plan`** with no flags is what the scheduler runs every minute. It
 *     posts each shop whose post is due (from the evening before it, at
 *     `plan_post_time`, until the shop's own time), and does nothing when nothing is
 *     due or the shop is already posted. Running it twice, or late, cannot post a shop
 *     twice (ShoppingDayPost::claim()). Then it pings the outside missed-post check
 *     for each due shop Slack has confirmed, once (MM-10, MissedPostAlert).
 *   - **`--now`** posts the next shop's plan at once, whatever the time. This is the
 *     send-now for testing (docs/demos/MM-9.md).
 *   - **`--shopping-date=`** does the same for the shop on that date, as `milly:plan`
 *     does.
 *   - **`--shopping-date= --resend`** sends again a post Slack never confirmed, after
 *     asking whether the household has looked in the channel. Never a confirmed one.
 *
 * **`--dry-run`** prints the post exactly as it would be sent, and saves and sends
 * nothing. It needs no Slack token, so the text can be checked before the household
 * has set one up.
 */
class PostPlanCommand extends Command
{
    use ReadsShoppingDate;

    public const RESEND_QUESTION = 'Is the plan missing from the channel, so it should be sent again?';

    protected $signature = 'milly:post-plan
        {--now : Post the next shop\'s plan now, whatever the time is}
        {--shopping-date= : Post the plan for the shop on this date (YYYY-MM-DD) instead of the due one}
        {--resend : With --shopping-date, send again a post Slack never confirmed (asks first)}
        {--dry-run : Print the post as it would be sent, and send and save nothing}';

    protected $description = 'Post the plan and the grocery list for the shop to the household Slack channel';

    public function handle(): int
    {
        $post = new PlanPost(app(MealPlanner::class));
        $now = CarbonImmutable::now();
        $chosen = $this->option('now') || $this->input->hasParameterOption('--shopping-date');

        try {
            if ($this->option('resend') && ! $this->input->hasParameterOption('--shopping-date')) {
                throw new InvalidArgumentException(
                    '--resend needs the shop it is for: add --shopping-date=YYYY-MM-DD, the date of the shop whose post never arrived.',
                );
            }

            if ($this->option('dry-run')) {
                $this->preview($post, $now, $chosen);

                return self::SUCCESS;
            }

            if ($this->option('resend')) {
                return $this->resend($post, $this->window(app(MealPlanner::class)));
            }

            return $chosen
                ? $this->send($post, $this->window(app(MealPlanner::class)))
                : $this->sendWhatIsDue($post, $now);
        } catch (Throwable $exception) {
            // A sentence a person can act on, never a stack trace (MM-9).
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The scheduled run: post every due shop, once, and say nothing when there is
     * nothing to do. One shop's failure does not stop the next.
     */
    private function sendWhatIsDue(PlanPost $post, CarbonImmutable $now): int
    {
        $windows = $post->dueWindows($now);

        if ($windows === []) {
            $next = $post->nextPost($now);

            $this->whenVerbose(sprintf(
                'Nothing is due. The next plan goes out for the shop on %s, at %s on %s.',
                $next['shop']->format('D j M'),
                HouseholdSettings::planPostTime(),
                $next['postsAt']->format('D j M'),
            ));

            return self::SUCCESS;
        }

        $status = self::SUCCESS;

        foreach ($windows as $window) {
            if ($post->recordFor($window)?->isPosted()) {
                $this->whenVerbose(sprintf('The plan for the shop on %s is already posted.', $window->shoppingDate->format('D j M')));

                continue;
            }

            if ($this->send($post, $window) !== self::SUCCESS) {
                $status = self::FAILURE;
            }
        }

        $this->tellTheMissedPostCheck($windows);

        return $status;
    }

    /**
     * Tell the outside missed-post check about each due shop Slack has confirmed, once
     * (MM-10). Only the scheduled run does this: a post sent early by hand is vouched
     * for when it falls due, which is when the check expects to hear. A failed ping
     * is said, and does not fail the run: the post went out, and the next minute's run
     * tries the ping again.
     *
     * @param  array<int, ShoppingWindow>  $windows
     */
    private function tellTheMissedPostCheck(array $windows): void
    {
        $alert = MissedPostAlert::fromConfig();

        if (! $alert->isSetUp()) {
            $this->whenVerbose('The missed-post check is not set up (MISSED_POST_PING_URL), so nobody outside the house is told.');

            return;
        }

        $result = $alert->checkIn($windows);

        foreach ($result['told'] as $line) {
            $this->components->info($line);
        }

        foreach ($result['failed'] as $line) {
            $this->components->warn($line);
        }
    }

    /**
     * `--resend`: ask first when there is a post to re-arm, then send it.
     *
     * The question defaults to no, so a run with nobody to answer it (no terminal, the
     * scheduler, `-n`) sends nothing.
     */
    private function resend(PlanPost $post, ShoppingWindow $window): int
    {
        if ($post->isAwaitingResend($window)) {
            $this->components->warn(sprintf(
                'Slack never confirmed the post for the shop on %s. Look in the channel first: '
                .'if the plan is there, sending it again posts it twice.',
                $window->shoppingDate->format('D j M'),
            ));

            if (! $this->confirm(self::RESEND_QUESTION, false)) {
                $this->components->info('Nothing was sent.');

                return self::SUCCESS;
            }
        }

        return $this->report($window, fn () => $post->resend($window));
    }

    private function send(PlanPost $post, ShoppingWindow $window): int
    {
        return $this->report($window, fn () => $post->send($window));
    }

    /**
     * Run one send and say what happened, in one sentence either way.
     *
     * @param  callable(): array{ts: string, listPosted: bool, note: ?string}  $sending
     */
    private function report(ShoppingWindow $window, callable $sending): int
    {
        try {
            $sent = $sending();
        } catch (Throwable $refused) {
            // Refused, unconfirmed or not sent: said plainly, exit non-zero.
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Posted the plan for the shop on %s to %s.',
            $window->shoppingDate->format('D j M'),
            (string) config('services.slack.notifications.channel'),
        ));

        if ($sent['note'] !== null) {
            $this->components->warn($sent['note']);
        }

        return self::SUCCESS;
    }

    /**
     * `--dry-run`: the text as it would be sent, and whether a real send would be
     * refused. The window is the one a send would use: the one named, the first due
     * one, or the next shop's.
     */
    private function preview(PlanPost $post, CarbonImmutable $now, bool $chosen): void
    {
        $planner = app(MealPlanner::class);

        $window = $chosen
            ? $this->window($planner)
            : ($post->dueWindows($now)[0] ?? $planner->windowFor($post->nextPost($now)['shop']));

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
        } elseif ($post->isAwaitingResend($window)) {
            $this->components->warn(sprintf(
                'Slack never confirmed this shop\'s post. After looking in the channel, re-send it with: %s',
                $post->resendCommand($window),
            ));
        } elseif ($record?->claimed_at !== null) {
            $this->components->warn('A post for this shop is under way, so a real send would be refused.');
        }

        if ($preview['note'] !== null) {
            $this->components->warn($preview['note']);
        }
    }

    private function whenVerbose(string $line): void
    {
        if ($this->output->isVerbose()) {
            $this->components->info($line);
        }
    }
}
