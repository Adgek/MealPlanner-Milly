<?php

namespace App\Photos;

/**
 * The arithmetic of the two sizes (MM-35): plain numbers in, plain numbers out,
 * so each rule is unit-tested on its own.
 */
final class PhotoGeometry
{
    /**
     * The size that fits inside an $edge × $edge box, keeping the shape. Never
     * bigger than the original: enlarging only adds blur.
     *
     * @return array{0: int, 1: int} width, height
     */
    public static function fit(int $width, int $height, int $edge): array
    {
        $longest = max($width, $height);

        if ($longest <= $edge) {
            return [$width, $height];
        }

        $scale = $edge / $longest;

        return [
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * The middle square of a picture, for the round thumbnail: where it starts and
     * how big it is. A dish is usually in the middle of its photo.
     *
     * @return array{x: int, y: int, side: int}
     */
    public static function middleSquare(int $width, int $height): array
    {
        $side = min($width, $height);

        return [
            'x' => intdiv($width - $side, 2),
            'y' => intdiv($height - $side, 2),
            'side' => $side,
        ];
    }

    /**
     * Whether a photo's EXIF orientation turns it on its side, so its width and
     * height swap when it is shown the right way up (orientations 5 to 8).
     */
    public static function turnsOnItsSide(int $orientation): bool
    {
        return $orientation >= 5 && $orientation <= 8;
    }
}
