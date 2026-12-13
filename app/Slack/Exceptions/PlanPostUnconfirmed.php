<?php

namespace App\Slack\Exceptions;

use RuntimeException;

/**
 * The request went out and no answer came back, so the post may or may not be in
 * the channel (MM-9). SlackBot throws it for every post, MM-13's reminders included.
 *
 * The claim on the shop is **kept** when this is thrown. Sending again could post
 * the plan twice, so a person checks the channel first (docs/decisions.md, MM-9).
 */
final class PlanPostUnconfirmed extends RuntimeException {}
