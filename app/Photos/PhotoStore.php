<?php

namespace App\Photos;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The photo files on the machine at home (MM-35): the `photos` disk,
 * storage/app/photos, never a hot-link to someone else's site.
 *
 * A photo is a key (a ULID) and two files, `<key>-large.jpg` and
 * `<key>-small.jpg`. A new photo always gets a new key, so a file is never
 * rewritten: replacing a photo writes new files and then deletes the old ones,
 * and a backup holding a key holds exactly the picture the database meant by it.
 */
final class PhotoStore
{
    public const DISK = 'photos';

    public const SIZES = ['large', 'small'];

    /** A photo file's name, the only thing the photo route serves and the backup archives. */
    public const FILE_PATTERN = '/^[0-9A-HJKMNP-TV-Z]{26}-(large|small)\.jpg$/';

    /**
     * Keep the two sizes, and return the new photo's key.
     */
    public static function put(PhotoSizes $sizes): string
    {
        $key = (string) Str::ulid();

        // Small first: the large file's presence is what "the photo is there" checks.
        self::disk()->put(self::fileName($key, 'small'), $sizes->small);
        self::disk()->put(self::fileName($key, 'large'), $sizes->large);

        return $key;
    }

    /**
     * Delete a photo's files, if there are any. Nothing else is ever deleted.
     */
    public static function delete(?string $key): void
    {
        if (! self::isKey($key)) {
            return;
        }

        self::disk()->delete(array_map(fn (string $size): string => self::fileName($key, $size), self::SIZES));
    }

    public static function exists(?string $key): bool
    {
        return self::isKey($key) && self::disk()->exists(self::fileName($key, 'large'));
    }

    public static function fileName(string $key, string $size): string
    {
        return "{$key}-{$size}.jpg";
    }

    public static function isKey(?string $key): bool
    {
        return $key !== null && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $key) === 1;
    }

    public static function isPhotoFile(string $name): bool
    {
        return preg_match(self::FILE_PATTERN, $name) === 1;
    }

    /**
     * The folder the files are in, for the backup.
     */
    public static function path(): string
    {
        return rtrim(self::disk()->path(''), '/');
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
