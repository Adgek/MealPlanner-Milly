<?php

namespace App\Slack;

use App\Enums\ReminderKind;
use App\Models\ReminderPost;
use App\Reminders\DailyReminders;
use App\Reminders\Reminder;
use App\Reminders\ReminderMessage;
use App\Settings\HouseholdSettings;
use App\Slack\Exceptions\PlanAlreadyPosted;
use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Send a reminder to the household channel, once (MM-13).
 *
 * MM-9's rules for the shopping-day post, applied to every reminder rather than
 * copied: the same bot (SlackBot: escaping, the mention guard, the length guard,
 * connect-phase failures counted as not sent) and the same claim (PostClaim, here
 * on `reminder_posts`, keyed by kind and kitchen day):
 *
 *   - Slack not set up is refused before anything is claimed;
 *   - the claim is taken before Slack is called, so a second run is refused;
 *   - it is given back only when nothing can have reached Slack (PlanNotPosted), and
 *     kept when the reminder may be in the channel (PlanPostUnconfirmed), when only
 *     a person re-arms it, with `--resend`, after looking;
 *   - a confirmed reminder is never sent again, and never re-armed.
 */
final class ReminderSender
{
    public function __construct(
        private readonly DailyReminders $reminders,
    ) {}

    /**
     * Send this reminder, once, and return Slack's timestamp for it.
     *
     * @throws SlackNotConfigured before anything is claimed
     * @throws PlanAlreadyPosted when it was already sent, or a send is under way or unconfirmed
     * @throws PlanNotPosted when nothing reached Slack (the claim is given back)
     * @throws PlanPostUnconfirmed when it may be in the channel (the claim is kept)
     */
    public function send(Reminder $reminder): string
    {
        if ($reminder->text === null) {
            throw new InvalidArgumentException(sprintf(
                'There is nothing to send for %s: %s.',
                $reminder->describe(),
                $reminder->skipped,
            ));
        }

        SlackBot::assertConfigured();

        $claim = ReminderPost::claimOn($reminder->kind(), $reminder->day());

        if (! $claim->take()) {
            throw $this->alreadySent($reminder->kind(), $reminder->day());
        }

        // What a prep reminder covers is written with the claim, so a send that is never
        // confirmed still counts as said: the next one starts where it stopped.
        $covers = $reminder->coversUntil === null ? [] : ['covers_until' => $reminder->coversUntil->utc()];

        if ($covers !== []) {
            $claim->note($covers);
        }

        try {
            $ts = (new SlackBot)->post($reminder->text, $reminder->describe());
        } catch (PlanNotPosted $refused) {
            if ($refused->slackError !== 'msg_too_long') {
                $claim->release();

                throw $refused;
            }

            // The same text would be refused every minute, so the first line and the way
            // to the plan go out instead, once, as MM-9's post does.
            $ts = $this->postOnce($claim, $reminder, ReminderMessage::short($reminder->text, $this->reminders->planUrl()));
        } catch (PlanPostUnconfirmed $unknown) {
            throw $this->withRecovery($unknown, $reminder);
        }

        $claim->markPosted($ts, $covers);

        return $ts;
    }

    /**
     * The short form, once: given back if Slack refuses it too, kept if Slack goes quiet.
     */
    private function postOnce(PostClaim $claim, Reminder $reminder, string $text): string
    {
        try {
            return (new SlackBot)->post($text, $reminder->describe());
        } catch (PlanNotPosted $refused) {
            $claim->release();

            throw $refused;
        } catch (PlanPostUnconfirmed $unknown) {
            throw $this->withRecovery($unknown, $reminder);
        }
    }

    private function withRecovery(PlanPostUnconfirmed $unknown, Reminder $reminder): PlanPostUnconfirmed
    {
        return new PlanPostUnconfirmed(
            // The command is never last: the console ends a sentence with a full stop.
            $unknown->getMessage().' If it is not there, run: '
            .$this->resendCommand($reminder->kind(), $reminder->day()).' (it asks before it sends)',
            previous: $unknown,
        );
    }

    /**
     * Send again a reminder Slack never confirmed, once a person has looked in the
     * channel and found it missing. Never a confirmed one, never one still on its way;
     * anything else goes through send(), claim and all.
     */
    public function resend(ReminderKind $kind, CarbonImmutable $day): string
    {
        $record = ReminderPost::for($kind, $day);

        if ($record !== null && $record->isPosted()) {
            throw new PlanAlreadyPosted(sprintf(
                '%s was sent at %s, and Slack confirmed it, so it is not sent again. '
                .'--resend only sends a reminder Slack never confirmed.',
                ucfirst(Reminder::describeOf($kind, $day)),
                $this->kitchenTime($record->posted_at),
            ));
        }

        if ($record !== null && $record->claimed_at !== null) {
            if ($this->isInFlight($record)) {
                throw $this->alreadySent($kind, $day);
            }

            ReminderPost::claimOn($kind, $day)->releaseStale($this->inFlightSince());
        }

        return $this->send($this->reminderOrRefuse($kind, $day));
    }

    /**
     * The reminder of a kind on a day, or a sentence saying why there is none.
     */
    public function reminderOrRefuse(ReminderKind $kind, CarbonImmutable $day): Reminder
    {
        $reminder = $this->reminders->one($kind, $day);

        if ($reminder === null) {
            throw new InvalidArgumentException(sprintf(
                'There is no %s on %s: %s.',
                lcfirst($kind->label()),
                $day->format('D j M'),
                $kind === ReminderKind::Shop ? 'it is not a shopping day' : 'it is not the prep block\'s day',
            ));
        }

        return $reminder;
    }

    /**
     * Claimed, never confirmed, and old enough that nobody is still sending it: the
     * one state `--resend` re-arms.
     */
    public function isAwaitingResend(ReminderKind $kind, CarbonImmutable $day): bool
    {
        $record = ReminderPost::for($kind, $day);

        return $record !== null
            && ! $record->isPosted()
            && $record->claimed_at !== null
            && ! $this->isInFlight($record);
    }

    /**
     * The command that re-sends this reminder, as the household types it.
     */
    public function resendCommand(ReminderKind $kind, CarbonImmutable $day): string
    {
        return sprintf(
            'docker compose exec app php artisan milly:remind --kind=%s --date=%s --resend',
            $kind->value,
            $day->toDateString(),
        );
    }

    /**
     * Why a run that lost the claim was refused, and what to do about it.
     */
    private function alreadySent(ReminderKind $kind, CarbonImmutable $day): PlanAlreadyPosted
    {
        $record = ReminderPost::for($kind, $day);
        $what = ucfirst(Reminder::describeOf($kind, $day));

        if ($record !== null && $record->isPosted()) {
            return new PlanAlreadyPosted(sprintf(
                '%s was already sent at %s, so it was not sent again.',
                $what,
                $this->kitchenTime($record->posted_at),
            ));
        }

        if ($record === null || $record->claimed_at === null || $this->isInFlight($record)) {
            return new PlanAlreadyPosted(sprintf(
                '%s is already under way%s and may still be on its way to Slack. Wait two minutes, then look in the channel.',
                $what,
                $record?->claimed_at === null ? '' : ': it started at '.$this->kitchenTime($record->claimed_at).',',
            ));
        }

        return new PlanAlreadyPosted(sprintf(
            '%s was started at %s, and Slack never confirmed it. Look in the channel. '
            .'If it is not there, run: %s (it asks before it sends)',
            $what,
            $this->kitchenTime($record->claimed_at),
            $this->resendCommand($kind, $day),
        ));
    }

    private function isInFlight(ReminderPost $record): bool
    {
        return $record->claimed_at !== null && $record->claimed_at->greaterThan($this->inFlightSince());
    }

    /**
     * MM-9's window for a send that may still be on its way (the Slack call times out
     * at 15 seconds), so the two kinds of post re-arm alike.
     */
    private function inFlightSince(): CarbonImmutable
    {
        return CarbonImmutable::now()->subMinutes(PlanPost::IN_FLIGHT_MINUTES);
    }

    private function kitchenTime(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(HouseholdSettings::timeZone())->format('g:i a \o\n D j M');
    }
}
