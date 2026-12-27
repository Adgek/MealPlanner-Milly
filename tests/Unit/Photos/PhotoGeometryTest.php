<?php

use App\Photos\PhotoGeometry;

/*
 * The arithmetic of the two photo sizes (MM-35): the large one fits a box and keeps
 * its shape, the small one is the middle square.
 */

it('shrinks a photo to fit the box, keeping its shape', function (int $width, int $height, array $expected) {
    expect(PhotoGeometry::fit($width, $height, 1600))->toBe($expected);
})->with([
    'a 12 MP phone photo, landscape' => [4032, 3024, [1600, 1200]],
    'the same, portrait' => [3024, 4032, [1200, 1600]],
    'a square' => [3000, 3000, [1600, 1600]],
    'a panorama' => [8000, 1000, [1600, 200]],
]);

it('never enlarges a photo that already fits', function () {
    expect(PhotoGeometry::fit(1200, 800, 1600))->toBe([1200, 800])
        ->and(PhotoGeometry::fit(1600, 900, 1600))->toBe([1600, 900]);
});

it('takes the middle square for the round thumbnail', function () {
    expect(PhotoGeometry::middleSquare(4032, 3024))->toBe(['x' => 504, 'y' => 0, 'side' => 3024])
        ->and(PhotoGeometry::middleSquare(3024, 4032))->toBe(['x' => 0, 'y' => 504, 'side' => 3024])
        ->and(PhotoGeometry::middleSquare(500, 500))->toBe(['x' => 0, 'y' => 0, 'side' => 500]);
});

it('knows which EXIF orientations turn a photo on its side', function () {
    expect(array_map(PhotoGeometry::turnsOnItsSide(...), range(1, 8)))
        ->toBe([false, false, false, false, true, true, true, true]);
});
