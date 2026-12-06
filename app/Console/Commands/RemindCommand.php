<?php

namespace App\Console\Commands;

use App\Enums\ReminderKind;
use App\Models\ReminderPost;
use App\Planning\CalendarDate;
use App\Planning\MealPlanner;
use App\Reminders\DailyReminders;
use App\Reminders\Reminder;
use App\Settings\HouseholdSettings;
use App\Slack\ReminderSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Send the Slack reminders (MM-13): what to start ahead, the shop, the prep block,
 * and tonight's dinner.
 *
 *   - **`milly:remind`** with no flags is what the scheduler runs every minute. It
 *     sends each reminder that is due (ReminderTiming: late, never early) and has not
 *     been sent, once (`reminder_posts`). A quiet run prints nothing.
 *   - **`--kind= --date=`** sends that reminder now, whatever the time: the send-now
 *     for trying it with a real channel. Still once: a reminder already sent is refused.
 *   - **`--kind= --date= --resend`** sends again a reminder Slack never confirmed,
 *     after asking. Never a confirmed one.
 *   - **`--dry-run`** prints what would be sent (now, or the one named), and sends
 *     and claims nothing. `milly:reminders` lists the whole week the same way.
 */
class RemindCommand extends Command
{
    public const RESEND_QUESTION = 'Is the reminder missing from the channel, so it should be sent again?';

    protected $signature = 'milly:remind
        {--kind= : With --date, the reminder to send now: prep, shop, prep_block or dinner}
        {--date= : With --kind, the kitchen day it is for (YYYY-MM-DD)}
        {--resend : With --kind and --date, send again a reminder Slack never confirmed (asks first)}
        {--dry-run : Print what would be sent, and send and claim nothing}';

    protected $description = 'Send the dinner, prep, shopping and prep block reminders that are due to the household Slack channel';

    public function handle(): int
    {
        try {
            return HouseholdSettings::readingOnce(function (): int {
                $reminders = DailyReminders::fromSettings(app(MealPlanner::class));
                $sender = new ReminderSender($reminders);
                $named = $this->named();

                if ($this->option('resend') && $named === null) {
                    throw new InvalidArgumentException(
                        '--resend needs the reminder it is for: add --kind= and --date=YYYY-MM-DD, as the refusal named them.',
                    );
                }

                if ($this->option('dry-run')) {
                    return $this->dryRun($reminders, $sender, $named);
                }

                if ($this->option('resend')) {
                    return $this->resend($sender, ...$named);
                }

                if ($named !== null) {
                    return $this->report(fn () => $sender->send($sender->reminderOrRefuse(...$named)), Reminder::describeOf(...$named));
                }

                return $this->sendWhatIsDue($reminders, $sender);
            });
        } catch (Throwable $exception) {
            // A sentence a person can act on, never a stack trace (MM-9).
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The scheduled run: every due reminder not yet sent, once. One reminder's
     * failure does not stop the next.
     */
    private function sendWhatIsDue(DailyReminders $reminders, ReminderSender $sender): int
    {
        $status = self::SUCCESS;

        foreach ($reminders->dueAt(CarbonImmutable::now()) as $reminder) {
            if (ReminderPost::for($reminder->kind(), $reminder->day())?->isPosted()) {
                $this->whenVerbose(ucfirst($reminder->describe()).' is already sent.');

                continue;
            }

            if ($reminder->isSkipped()) {
                $this->whenVerbose(sprintf('Nothing to send for %s: %s.', $reminder->describe(), $reminder->skipped));

                continue;
            }

            if ($this->report(fn () => $sender->send($reminder), $reminder->describe()) !== self::SUCCESS) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    /**
     * `--resend`: ask first when there is a reminder to re-arm, then send it. The
     * question defaults to no, so nobody to answer it means nothing is sent.
     */
    private function resend(ReminderSender $sender, ReminderKind $kind, CarbonImmutable $day): int
    {
        if ($sender->isAwaitingResend($kind, $day)) {
            $this->components->warn(sprintf(
                'Slack never confirmed %s. Look in the channel first: if it is there, sending it again posts it twice.',
                Reminder::describeOf($kind, $day),
            ));

            if (! $this->confirm(self::RESEND_QUESTION, false)) {
                $this->components->info('Nothing was sent.');

                return self::SUCCESS;
            }
        }

        return $this->report(fn () => $sender->resend($kind, $day), Reminder::describeOf($kind, $day));
    }

    /**
     * @param  callable(): string  $sending
     */
    private function report(callable $sending, string $what): int
    {
        try {
            $sending();
        } catch (Throwable $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Sent %s to %s.',
            $what,
            (string) config('services.slack.notifications.channel'),
        ));

        return self::SUCCESS;
    }

    /**
     * `--dry-run`: what a send would send, now or for the one named. Nothing claimed.
     *
     * @param  array{0: ReminderKind, 1: CarbonImmutable}|null  $named
     */
    private function dryRun(DailyReminders $reminders, ReminderSender $sender, ?array $named): int
    {
        $due = $named === null
            ? $reminders->dueAt(CarbonImmutable::now())
            : [$sender->reminderOrRefuse(...$named)];

        if ($due === []) {
            $this->components->info('Nothing is due now. Nothing was sent. milly:reminders lists the week ahead.');

            return self::SUCCESS;
        }

        $this->components->info('Preview. Nothing was sent and nothing was claimed.');

        foreach ($due as $reminder) {
            $record = ReminderPost::for($reminder->kind(), $reminder->day());

            $this->line(ucfirst($reminder->describe()).match (true) {
                $record?->isPosted() === true => ' — already sent, so a real send would be refused:',
                $record?->claimed_at !== null => ' — a send was started and never confirmed, so a real send would be refused:',
                $reminder->isSkipped() => ' — nothing to send: '.$reminder->skipped.'.',
                default => ':',
            });

            if (! $reminder->isSkipped()) {
                $this->newLine();
                $this->line($reminder->text);
                $this->newLine();
            }
        }

        return self::SUCCESS;
    }

    /**
     * The reminder named by --kind and --date, or null when neither was given.
     *
     * @return array{0: ReminderKind, 1: CarbonImmutable}|null
     */
    private function named(): ?array
    {
        $kind = $this->option('kind');
        $date = $this->option('date');

        if ($kind === null && $date === null) {
            return null;
        }

        if ($kind === null || $date === null) {
            throw new InvalidArgumentException('--kind and --date go together: name the reminder, like --kind=dinner --date=2026-01-13.');
        }

        $parsedKind = ReminderKind::tryFrom(trim((string) $kind));

        if ($parsedKind === null) {
            throw new InvalidArgumentException(sprintf(
                '--kind is one of %s. "%s" is not one.',
                implode(', ', ReminderKind::values()),
                $kind,
            ));
        }

        try {
            $day = CalendarDate::parse((string) $date);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(sprintf(
                '--date takes a date written YYYY-MM-DD, like 2026-01-13. "%s" is not one.',
                $date,
            ));
        }

        return [$parsedKind, $day];
    }

    private function whenVerbose(string $line): void
    {
        if ($this->output->isVerbose()) {
            $this->components->info($line);
        }
    }
}
