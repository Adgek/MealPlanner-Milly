<?php

namespace App\Http\Controllers;

use App\Photos\PhotoStore;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A recipe photo, from the machine at home (MM-35).
 *
 * Only names shaped like a photo file are served, so no path from the request
 * reaches the disk. A file is never rewritten under the same name (a new photo
 * gets a new key), so a browser may keep it for good.
 */
class PhotoFiles extends Controller
{
    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(PhotoStore::isPhotoFile($file), 404);

        $disk = Storage::disk(PhotoStore::DISK);

        // Only a plain file: never a link, whatever a restored archive held.
        abort_unless($disk->exists($file) && ! is_link($disk->path($file)), 404);

        return response()->file($disk->path($file), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
