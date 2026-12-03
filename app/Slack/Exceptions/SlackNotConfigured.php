<?php

namespace App\Slack\Exceptions;

use RuntimeException;

/**
 * The Slack token or channel is missing or still the placeholder (MM-9).
 *
 * Its message is a sentence a person can act on, so the command prints it as it is
 * rather than a stack trace.
 */
final class SlackNotConfigured extends RuntimeException {}
