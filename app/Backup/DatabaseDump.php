<?php

namespace App\Backup;

use App\Backup\Exceptions\BackupFailed;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * One mysqldump of the household's database, gzipped, written whole or not at all
 * (MM-10).
 *
 * - **MySQL's own mysqldump**, the server's version, copied into the image from
 *   mysql:8.4 (Dockerfile), so MySQL's own client can restore it.
 * - **A consistent snapshot without stopping anything**: `--single-transaction`
 *   reads every InnoDB table as of one moment, so a grocery tick landing mid-dump
 *   is either in the backup or not, never half.
 * - **No database name in the dump** (no `--databases`), so it restores into any
 *   empty database: the household's own, or a scratch one to check it
 *   (`make restore-check`).
 * - **The password never on a command line**, where `ps` would show it. It goes in
 *   a defaults file only this process can read, deleted afterwards.
 * - **Whole or nothing**: the dump must end with mysqldump's "Dump completed" line,
 *   and the gzip is written under a temporary name, read back to the end, flushed
 *   to disk, and only then renamed into place. A dump
 *   that failed halfway never looks like a backup, so it is never counted, copied,
 *   or allowed to push a good backup out of retention.
 */
final class DatabaseDump
{
    /**
     * @param  array{host: string, port: int|string, database: string, username: string, password: string}  $connection
     */
    public function __construct(
        private readonly array $connection,
        private readonly string $binary = 'mysqldump',
        private readonly int $timeout = 600,
    ) {}

    /**
     * The app's own database connection, as Laravel is configured to use it.
     */
    public static function fromConfig(): self
    {
        $name = (string) config('database.default');
        $connection = (array) config("database.connections.{$name}");

        return new self(
            [
                'host' => (string) ($connection['host'] ?? 'db'),
                'port' => (string) ($connection['port'] ?? '3306'),
                'database' => (string) ($connection['database'] ?? ''),
                'username' => (string) ($connection['username'] ?? ''),
                'password' => (string) ($connection['password'] ?? ''),
            ],
            (string) config('backup.mysqldump', 'mysqldump'),
            (int) config('backup.timeout', 600),
        );
    }

    public function database(): string
    {
        return $this->connection['database'];
    }

    /**
     * Dump the database to this path, gzipped. Returns the size written, in bytes.
     *
     * @throws BackupFailed with a sentence, leaving nothing behind at $path
     */
    public function to(string $path): int
    {
        if (file_exists($path)) {
            throw new BackupFailed("A backup called {$path} is already there, so nothing was written. Wait a second and run it again.");
        }

        $credentials = $this->temporaryFile('milly-dump-credentials-');
        $sql = $this->temporaryFile('milly-dump-');
        // Its own name, so two runs in the same second never write one file.
        $partial = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.partial';

        try {
            chmod($credentials, 0600);
            file_put_contents($credentials, sprintf(
                "[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n",
                $this->option($this->connection['username']),
                $this->option($this->connection['password']),
                $this->option($this->connection['host']),
                $this->option((string) $this->connection['port']),
            ));

            $result = Process::timeout($this->timeout)->run([
                $this->binary,
                // Has to come first: mysqldump only reads it there.
                '--defaults-extra-file='.$credentials,
                '--single-transaction',
                '--quick',
                // The app's user has no PROCESS privilege, which tablespace
                // information needs since MySQL 8.0.21; the app has no tablespaces.
                '--no-tablespaces',
                '--set-gtid-purged=OFF',
                '--triggers',
                '--default-character-set=utf8mb4',
                '--result-file='.$sql,
                $this->connection['database'],
            ]);

            if (! $result->successful()) {
                throw new BackupFailed(sprintf(
                    'mysqldump could not back up the database "%s" (exit %s): %s',
                    $this->connection['database'],
                    (string) $result->exitCode(),
                    trim($result->errorOutput()) ?: trim($result->output()) ?: 'it gave no reason.',
                ));
            }

            if (! $this->finishedCleanly($sql)) {
                throw new BackupFailed('mysqldump stopped before the end of the database, so the dump is incomplete and was not kept.');
            }

            $this->gzip($sql, $partial);

            // Read the whole thing back before it is allowed to look like a backup: a
            // disk that filled up mid-write can leave a gzip that ends early.
            if (! GzipFile::readsBackAs($partial, (int) filesize($sql))) {
                throw new BackupFailed('The backup did not read back whole after it was written, so it was not kept. Is the disk full?');
            }

            GzipFile::flushToDisk($partial);

            if (! rename($partial, $path)) {
                throw new BackupFailed("The backup was written but could not be moved into place at {$path}.");
            }

            return (int) filesize($path);
        } catch (BackupFailed $failed) {
            throw $failed;
        } catch (Throwable $failure) {
            throw new BackupFailed('The backup could not be written: '.$failure->getMessage(), previous: $failure);
        } finally {
            @unlink($credentials);
            @unlink($sql);
            @unlink($partial);
        }
    }

    /**
     * Does the dump end with mysqldump's own "Dump completed" line? It is written last,
     * so a dump cut short by a crash or a full disk does not have it.
     */
    private function finishedCleanly(string $sql): bool
    {
        $size = @filesize($sql);

        if (! $size) {
            return false;
        }

        $handle = fopen($sql, 'rb');
        fseek($handle, max(0, $size - 512));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return str_contains($tail, '-- Dump completed');
    }

    private function gzip(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');

        if ($in === false || $out === false) {
            throw new BackupFailed("The backup folder could not be written to: {$to}");
        }

        $closed = false;

        try {
            while (! feof($in)) {
                $chunk = (string) fread($in, 1024 * 1024);

                if ($chunk !== '' && gzwrite($out, $chunk) === false) {
                    throw new BackupFailed('The backup could not be written in full. Is the disk full?');
                }
            }

            // Closing writes the last block and the checksum, so it can fail too.
            $closed = true;

            if (! gzclose($out)) {
                throw new BackupFailed('The backup could not be finished on disk. Is the disk full?');
            }
        } finally {
            fclose($in);

            if (! $closed) {
                gzclose($out);
            }
        }
    }

    /**
     * A value for the defaults file, quoted so a password with # or spaces in it is
     * read whole.
     */
    private function option(string $value): string
    {
        return '"'.addcslashes($value, '\\"').'"';
    }

    private function temporaryFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        if ($path === false) {
            throw new BackupFailed('No temporary file could be made for the dump.');
        }

        return $path;
    }
}
