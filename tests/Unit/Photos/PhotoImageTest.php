<?php

use App\Photos\PhotoImage;
use App\Photos\PhotoRefused;
use App\Photos\PhotoRules;

/*
 * Reading a photo and making the two sizes (MM-35). The pictures are drawn here
 * with GD (aPhoto() in tests/Pest.php), never taken from the web.
 */

it('makes a large JPEG that fits the card and a small square for the circles', function () {
    $sizes = PhotoImage::resize(aPhoto(4000, 3000));

    expect(getimagesizefromstring($sizes->large))->toMatchArray([0 => 1600, 1 => 1200, 2 => IMAGETYPE_JPEG])
        ->and(getimagesizefromstring($sizes->small))->toMatchArray([0 => 320, 1 => 320, 2 => IMAGETYPE_JPEG]);
});

it('reads PNG, WebP and GIF as well as JPEG, and always writes JPEG', function (string $format) {
    $sizes = PhotoImage::resize(aPhoto(640, 480, $format));

    expect(getimagesizefromstring($sizes->large))->toMatchArray([0 => 640, 1 => 480, 2 => IMAGETYPE_JPEG])
        ->and(cornerColourOf($sizes->large))->toBe('red');
})->with(['png', 'webp', 'gif']);

it('keeps a small photo at its own size rather than blowing it up', function () {
    $sizes = PhotoImage::resize(aPhoto(300, 240));

    expect(getimagesizefromstring($sizes->large))->toMatchArray([0 => 300, 1 => 240])
        ->and(getimagesizefromstring($sizes->small))->toMatchArray([0 => 240, 1 => 240]);
});

it('turns a photo the right way up when the phone was held sideways', function () {
    // As stored: 800 × 600, red top-left. Orientation 6 says "turn it a quarter clockwise".
    $sizes = PhotoImage::resize(aPhoto(800, 600, orientation: 6));

    expect(getimagesizefromstring($sizes->large))->toMatchArray([0 => 600, 1 => 800])
        ->and(cornerColourOf($sizes->large, 'top-right'))->toBe('red')
        ->and(cornerColourOf($sizes->large, 'top-left'))->toBe('green');
});

it('handles every EXIF orientation', function (int $orientation, string $redCorner, bool $onItsSide) {
    $sizes = PhotoImage::resize(aPhoto(800, 600, orientation: $orientation));

    expect(PhotoImage::orientation(aPhoto(800, 600, orientation: $orientation)))->toBe($orientation)
        ->and(getimagesizefromstring($sizes->large))->toMatchArray($onItsSide ? [0 => 600, 1 => 800] : [0 => 800, 1 => 600])
        ->and(cornerColourOf($sizes->large, $redCorner))->toBe('red');
})->with([
    'as stored' => [1, 'top-left', false],
    'mirrored' => [2, 'top-right', false],
    'upside down' => [3, 'bottom-right', false],
    'mirrored upside down' => [4, 'bottom-left', false],
    'transposed' => [5, 'top-left', true],
    'a quarter clockwise' => [6, 'top-right', true],
    'transverse' => [7, 'bottom-right', true],
    'a quarter anticlockwise' => [8, 'bottom-left', true],
]);

it('leaves the phone\'s EXIF behind, the location included', function () {
    $sizes = PhotoImage::resize(aPhoto(800, 600, orientation: 6));

    expect(PhotoImage::orientation($sizes->large))->toBe(1)
        ->and($sizes->large)->not->toContain('Exif');
});

it('refuses what it cannot use, saying why in a sentence', function (string $bytes, string $says) {
    expect(fn () => PhotoImage::inspect($bytes))->toThrow(PhotoRefused::class, $says);
})->with([
    'nothing' => ['', 'That file is empty.'],
    'a HEIC photo' => [str_pad("\0\0\0\x18ftypheic", 64, "\0"), 'That is a HEIC photo, which Milly cannot read.'],
    'a web page' => ['<!DOCTYPE html><html><head></head></html>', 'That is a web page, not a picture.'],
    'a PDF' => ['%PDF-1.7 ...', 'That is a PDF, not a picture.'],
    'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'That is an SVG drawing, not a photo.'],
    'some text' => ['grocery list', 'That is not a picture Milly can read. Milly takes JPEG, PNG, WebP or GIF pictures.'],
    'an icon' => [fn () => aPhoto(64, 64, 'png'), 'That picture is only 64 × 64 pixels, too small to show the dish.'],
]);

it('refuses a file over the size limit before reading it', function () {
    $tooBig = aPhoto(400, 300).str_repeat("\0", PhotoRules::MAX_BYTES);

    expect(fn () => PhotoImage::inspect($tooBig))->toThrow(PhotoRefused::class, 'and Milly takes up to 20 MB.');
});

it('refuses a picture with more pixels than it can resize', function () {
    // A real header, read without drawing 60 million pixels: a PNG that claims 10000 × 6000.
    $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 10000, 6000)."\x08\x02\0\0\0".pack('N', 0);

    expect(fn () => PhotoImage::inspect($png))->toThrow(PhotoRefused::class, 'That photo is 60 megapixels, more than Milly can resize (up to 50).');
});

it('says a cut-short photo is damaged rather than failing', function () {
    $whole = aPhoto(800, 600);
    $cut = substr($whole, 0, 200);

    expect(fn () => PhotoImage::resize($cut))->toThrow(PhotoRefused::class);
});
