<?php

namespace App\Backup;

/**
 * Checks on a gzip file before it is trusted as a backup (MM-10 review).
 */
final class GzipFile
{
    /**
     * Does this gzip read back, to its end, as exactly this many bytes?
     *
     * A gzip cut short (the disk filled up, the process was killed) either fails to
     * read or reads back shorter than what was written into it. PHP's reader forgives
     * a missing trailer, so the trailer is checked here too: its last eight bytes are
     * the CRC-32 and the length of what went in, and both must match what came out.
     */
    public static function readsBackAs(string $path, int $bytes): bool
    {
        $trailer = self::trailer($path);

        if ($trailer === null) {
            return false;
        }

        $handle = @gzopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $read = 0;
        $crc = hash_init('crc32b');

        try {
            while (! gzeof($handle)) {
                $chunk = @gzread($handle, 1024 * 1024);

                if ($chunk === false) {
                    return false;
                }

                if ($chunk === '') {
                    break;
                }

                $read += strlen($chunk);
                hash_update($crc, $chunk);
            }
        } finally {
            gzclose($handle);
        }

        return $read === $bytes
            && $trailer['size'] === $bytes % 4294967296
            && $trailer['crc'] === hash_final($crc);
    }

    /**
     * The CRC-32 (as hex, the way hash('crc32b') writes it) and the length a gzip's
     * trailer records, or null for a file too short to have one.
     *
     * @return array{crc: string, size: int}|null
     */
    private static function trailer(string $path): ?array
    {
        $size = @filesize($path);

        if ($size === false || $size < 18) {
            return null;
        }

        $handle = fopen($path, 'rb');
        fseek($handle, $size - 8);
        $bytes = (string) fread($handle, 8);
        fclose($handle);

        if (strlen($bytes) !== 8) {
            return null;
        }

        ['crc' => $crc, 'size' => $length] = unpack('Vcrc/Vsize', $bytes);

        return ['crc' => sprintf('%08x', $crc), 'size' => $length];
    }

    /**
     * Ask the operating system to put the file on the disk now, so a power cut just
     * after the rename does not leave a backup that is only a name.
     */
    public static function flushToDisk(string $path): void
    {
        $handle = @fopen($path, 'r+b');

        if ($handle !== false) {
            fsync($handle);
            fclose($handle);
        }
    }
}
