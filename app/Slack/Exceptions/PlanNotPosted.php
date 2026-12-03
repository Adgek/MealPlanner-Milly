<?php

namespace App\Slack\Exceptions;

use RuntimeException;

/**
 * Slack did not take the post, so nothing reached the channel and the post may be
 * sent again (MM-9).
 *
 * The claim on the shop is given back when this is thrown, so the next run sends it.
 */
final class PlanNotPosted extends RuntimeException {}
