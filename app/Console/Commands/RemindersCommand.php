<?php

namespace App\Console\Commands;

use App\Models\ReminderPost;
use App\Planning\MealPlanner;
use App\Reminders\DailyReminders;
use App\Reminders\Reminder;
use App\Settings\HouseholdSettings;
use App\Slack\ReminderSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * The next seven days of Slack reminders, without sending them (MM-13).
 *
 * Read only: nothing is sent, claimed or planned. Each reminder is composed by
 * DailyReminders::compose(), the code the scheduled send calls, so the text here is
 * the text that goes out at that time, as the plan stands now. Beside each one, when
 * it goes out and whether it already has.
 */
class RemindersCommand extends Command
{
    protected $signature = 'milly:reminders';

    protected $description = 'List the next 7 days of Slack reminders, as they would be sent, without sending anything';

    public function handle(): int
    {
        return HouseholdSettings::readingOnce(function (): int {
            $reminders = DailyReminders::fromSettings(app(MealPlanner::class));
            $sender = new ReminderSender($reminders);
            $now = CarbonImmutable::now()->setTimezone($reminders->timing()->timeZone);
            $week = $reminders->week($now);
            $first = $reminders->timing()->today($now);
            $last = $first->addDays(DailyReminders::PREVIEW_DAYS - 1);

            // One read of what has been sent this week, not one per reminder.
            $records = ReminderPost::query()
                ->whereBetween('day', [$first->toDateString(), $last->toDateString()])
                ->get()
                ->keyBy(fn (ReminderPost $post) => $post->kind->value.' '.$post->day->toDateString());

            $this->components->info(sprintf(
                'Reminders for %s to %s, on the kitchen clock (%s). Nothing was sent, claimed or planned.',
                $first->format('D j M'),
                $last->format('D j M'),
                $reminders->timing()->timeZone,
            ));

            foreach (collect($week)->groupBy(fn (Reminder $reminder) => $reminder->day()->toDateString()) as $day => $onTheDay) {
                $this->newLine();
                $this->line('<options=bold>'.CarbonImmutable::parse($day)->format('l j F').'</>');

                /** @var Collection<int, Reminder> $onTheDay */
                foreach ($onTheDay as $reminder) {
                    $record = $records->get($reminder->slot->key());

                    $this->line(sprintf(
                        '  %s  %s — %s',
                        $reminder->slot->from->format('g:i a'),
                        $reminder->kind()->label(),
                        $this->status($reminder, $record, $now, $sender),
                    ));

                    // One already sent, or on its way, is in the channel as it was then;
                    // composed again from today's plan and settings it could say
                    // something it never said.
                    if (! $reminder->isSkipped() && $record?->claimed_at === null) {
                        foreach (explode("\n", (string) $reminder->text) as $line) {
                            $this->line('      '.$line);
                        }
                    }
                }
            }

            return self::SUCCESS;
        });
    }

    /**
     * Where a reminder stands, in a few words.
     */
    private function status(Reminder $reminder, ?ReminderPost $record, CarbonImmutable $now, ReminderSender $sender): string
    {
        $zone = $now->getTimezone();
        $until = $reminder->slot->until->format('H:i') === '00:00' ? 'midnight' : $reminder->slot->until->format('g:i a');

        if ($record?->isPosted()) {
            return 'sent at '.$record->posted_at->setTimezone($zone)->format('g:i a');
        }

        if ($record?->claimed_at !== null) {
            return $sender->isAwaitingResend($reminder->kind(), $reminder->day())
                ? 'started, and Slack never confirmed it; after looking in the channel: '
                    .$sender->resendCommand($reminder->kind(), $reminder->day())
                : 'being sent now';
        }

        if ($reminder->isSkipped()) {
            return 'not sent: '.$reminder->skipped;
        }

        if ($reminder->slot->until->lessThanOrEqualTo($now)) {
            return 'not sent, and its time has gone by';
        }

        return $reminder->slot->isDueAt($now)
            ? 'due now, until '.$until
            : 'goes out then, or late until '.$until.' if the machine is off';
    }
}
