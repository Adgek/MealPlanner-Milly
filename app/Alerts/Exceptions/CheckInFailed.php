<?php

namespace App\Alerts\Exceptions;

use RuntimeException;

/**
 * A ping to an outside check that did not land. The message is a sentence for a
 * person; the thing the ping vouches for has already happened.
 */
final class CheckInFailed extends RuntimeException {}
