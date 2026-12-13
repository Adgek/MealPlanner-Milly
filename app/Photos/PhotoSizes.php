<?php

namespace App\Photos;

/**
 * One photo at the two sizes kept (MM-35), as JPEG bytes.
 */
final readonly class PhotoSizes
{
    public function __construct(
        public string $large,
        public string $small,
    ) {}
}
