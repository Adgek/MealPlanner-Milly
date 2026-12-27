<?php

namespace App\Photos;

use GdImage;
use Illuminate\Support\Number;

/**
 * Reads a photo and makes the two sizes the design uses (MM-35): a large one for
 * tonight's card and a small square for the round thumbnails, both JPEG.
 *
 * Plain bytes in, plain bytes out, with GD and nothing from the framework, so it
 * is unit-tested directly. Every refusal is a PhotoRefused whose message is the
 * sentence the household reads.
 *
 * Re-encoding also drops everything a phone writes into a photo besides the
 * picture, the location it was taken at included, after reading which way up it
 * was held.
 */
final class PhotoImage
{
    /**
     * What the bytes are, refused with a plain sentence unless they are a photo
     * this can resize. Cheap: reads the header, not the picture.
     *
     * @return array{width: int, height: int, type: string}
     *
     * @throws PhotoRefused
     */
    public static function inspect(string $bytes): array
    {
        $size = strlen($bytes);

        if ($size === 0) {
            throw new PhotoRefused('That file is empty. Choose the photo again.');
        }

        if ($size > PhotoRules::MAX_BYTES) {
            throw new PhotoRefused(sprintf(
                'That picture is %s, and Milly takes up to %d MB. Choose a smaller one, or share it at a smaller size.',
                Number::fileSize($size, precision: 1),
                PhotoRules::maxMegabytes(),
            ));
        }

        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! array_key_exists($info[2], PhotoRules::TYPES)) {
            throw new PhotoRefused(self::notAPhoto($bytes));
        }

        [$width, $height] = $info;

        if ($width * $height > PhotoRules::MAX_PIXELS) {
            throw new PhotoRefused(sprintf(
                'That photo is %d megapixels, more than Milly can resize (up to %d). Take or share it at a smaller size.',
                (int) round($width * $height / 1_000_000),
                intdiv(PhotoRules::MAX_PIXELS, 1_000_000),
            ));
        }

        if (min($width, $height) < PhotoRules::MIN_EDGE) {
            throw new PhotoRefused(sprintf(
                'That picture is only %d × %d pixels, too small to show the dish. Choose one at least %d pixels on each side.',
                $width,
                $height,
                PhotoRules::MIN_EDGE,
            ));
        }

        return ['width' => $width, 'height' => $height, 'type' => PhotoRules::TYPES[$info[2]]];
    }

    /**
     * The two sizes, the right way up.
     *
     * @throws PhotoRefused
     */
    public static function resize(string $bytes): PhotoSizes
    {
        self::inspect($bytes);

        $source = @imagecreatefromstring($bytes);

        if (! $source instanceof GdImage) {
            throw new PhotoRefused('That picture could not be read: the file may be damaged or cut short. Try another, or take it again.');
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        $orientation = self::orientation($bytes);
        $width = imagesx($source);
        $height = imagesy($source);

        // Scale first, turn after: turning the small copy needs a fraction of the memory.
        [$largeWidth, $largeHeight] = PhotoGeometry::fit($width, $height, PhotoRules::LARGE_EDGE);
        $large = self::canvas($largeWidth, $largeHeight);
        imagecopyresampled($large, $source, 0, 0, 0, 0, $largeWidth, $largeHeight, $width, $height);

        $square = PhotoGeometry::middleSquare($width, $height);
        $smallEdge = min(PhotoRules::SMALL_EDGE, $square['side']);
        $small = self::canvas($smallEdge, $smallEdge);
        imagecopyresampled($small, $source, 0, 0, $square['x'], $square['y'], $smallEdge, $smallEdge, $square['side'], $square['side']);

        imagedestroy($source);

        return new PhotoSizes(
            large: self::jpeg(self::upright($large, $orientation)),
            small: self::jpeg(self::upright($small, $orientation)),
        );
    }

    /**
     * Which way up the camera was held, from the photo's EXIF, 1 (as stored) when
     * it does not say. Only JPEGs carry it in practice.
     */
    public static function orientation(string $bytes): int
    {
        if (! str_starts_with($bytes, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return 1;
        }

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            return 1;
        }

        fwrite($stream, $bytes);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * A white canvas, so a transparent PNG or GIF comes out on white rather than black.
     */
    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));

        return $canvas;
    }

    /**
     * Turn and mirror a picture the way its EXIF orientation says, so it is the
     * right way up with no EXIF to read.
     */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if (! $turned instanceof GdImage) {
            return $image;
        }

        match ($orientation) {
            2, 5, 7 => imageflip($turned, IMG_FLIP_HORIZONTAL),
            4 => imageflip($turned, IMG_FLIP_VERTICAL),
            default => null,
        };

        return $turned;
    }

    private static function jpeg(GdImage $image): string
    {
        imageinterlace($image, true);

        ob_start();
        imagejpeg($image, null, PhotoRules::JPEG_QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * Why bytes that are not a photo are refused, naming what they are when that
     * helps: the formats a phone or a website is likely to hand over.
     */
    private static function notAPhoto(string $bytes): string
    {
        $readable = 'Milly takes JPEG, PNG, WebP or GIF pictures.';
        $brand = substr($bytes, 4, 8);

        if (in_array($brand, ['ftypheic', 'ftypheix', 'ftyphevc', 'ftypheim', 'ftypheis', 'ftypmif1', 'ftypmsf1'], true)) {
            return 'That is a HEIC photo, which Milly cannot read. '.$readable
                .' On an iPhone, Settings → Camera → Formats → Most Compatible takes JPEGs.';
        }

        if ($brand === 'ftypavif') {
            return 'That is an AVIF picture, which Milly cannot read. '.$readable;
        }

        $start = strtolower(ltrim(substr($bytes, 0, 512)));

        if (str_contains($start, '<svg')) {
            return 'That is an SVG drawing, not a photo. '.$readable;
        }

        if (str_starts_with($start, '<!doctype html') || str_starts_with($start, '<html') || str_contains($start, '<head')) {
            return 'That is a web page, not a picture. '.$readable;
        }

        if (str_starts_with($bytes, '%PDF')) {
            return 'That is a PDF, not a picture. '.$readable;
        }

        return 'That is not a picture Milly can read. '.$readable;
    }
}
