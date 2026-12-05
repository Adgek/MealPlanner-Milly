<?php

namespace App\Backup\Exceptions;

use RuntimeException;

/**
 * A backup, a copy of one, or the folder for them, that did not work. The message is
 * a sentence for a person; no half-written file is left looking like a backup.
 */
final class BackupFailed extends RuntimeException {}
