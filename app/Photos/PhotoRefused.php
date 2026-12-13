<?php

namespace App\Photos;

use RuntimeException;

/**
 * A photo that cannot be used, with one sentence saying why and what to do
 * instead (MM-35). The message is shown to the household as it is.
 */
final class PhotoRefused extends RuntimeException {}
