<?php

namespace App\Slack\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Nothing of the post reached the channel, so it may be sent again (MM-9).
 * SlackBot throws it for every post, MM-13's reminders included; the name is MM-9's.
 *
 * Thrown when Slack answered that it did not post, or when the connection to Slack
 * was never made. The claim on the shop is given back, so the next run sends it.
 *
 * $slackError is Slack's own code when Slack gave one (`not_in_channel`,
 * `msg_too_long`), so a caller can tell the one a retry cannot fix.
 */
final class PlanNotPosted extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $slackError = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
