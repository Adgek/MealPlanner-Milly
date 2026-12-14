<?php

namespace App\Photos;

/**
 * The limits on a recipe photo and the sizes it is kept at (MM-35).
 *
 * Not household values in AGENTS.md's sense: they are what this machine can
 * read and resize and what the design (docs/design.md, "Photos") shows, like
 * AmountLimits. Nobody in the kitchen should have to think about megapixels.
 */
final class PhotoRules
{
    /**
     * The biggest file taken, upload or link: 20 MB. A phone photo is 2–8 MB, and
     * a 48-megapixel one shared at full size can reach the teens. php.ini allows a
     * little more (24M), so the refusal is this sentence rather than PHP's.
     */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * The most pixels resized: 50 megapixels. GD holds the whole picture in
     * memory at about four bytes a pixel, so this keeps one resize near 200 MB,
     * under php.ini's 512M.
     */
    public const MAX_PIXELS = 50_000_000;

    /**
     * The smallest side accepted. Anything smaller would be a blur on tonight's
     * card, and is usually a site's logo or icon rather than the dish.
     */
    public const MIN_EDGE = 200;

    /**
     * The large size, for the dashboard's tonight card: the longer side, at most.
     * The card is about 720 px wide at 1280×800; this is sharp on a tablet that
     * draws two pixels for one.
     */
    public const LARGE_EDGE = 1600;

    /**
     * The small size, a square, for the round thumbnails in every list: 48 px
     * circles, sharp at three pixels for one, with room for a bigger tile.
     */
    public const SMALL_EDGE = 320;

    public const JPEG_QUALITY = 82;

    /** How long a link may take to answer, in seconds. */
    public const DOWNLOAD_TIMEOUT = 20;

    /** The longest link kept (the column is 2048). */
    public const LINK_MAX = 2048;

    /**
     * The file types read, as getimagesize() names them, with the word a person
     * knows them by.
     */
    public const TYPES = [
        IMAGETYPE_JPEG => 'JPEG',
        IMAGETYPE_PNG => 'PNG',
        IMAGETYPE_WEBP => 'WebP',
        IMAGETYPE_GIF => 'GIF',
    ];

    public static function maxMegabytes(): int
    {
        return intdiv(self::MAX_BYTES, 1024 * 1024);
    }
}
