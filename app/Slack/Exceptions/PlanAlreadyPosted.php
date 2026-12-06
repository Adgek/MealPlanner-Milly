<?php

namespace App\Slack\Exceptions;

use RuntimeException;

/**
 * This shop's plan has already been posted, or a post for it is under way (MM-9).
 * MM-13's reminders throw it too, for a reminder already sent or under way.
 *
 * The record of the post is what makes "never twice" true, so a second attempt is
 * refused with a sentence, not sent.
 */
final class PlanAlreadyPosted extends RuntimeException {}
