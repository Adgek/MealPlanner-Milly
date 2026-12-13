<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The recipe file format's files, downloadable from the app (MM-29): the JSON
 * Schema the recipe agent carries a copy of, and the two committed examples.
 *
 * A fixed list, never a path from the request.
 */
class RecipeFileDownloads extends Controller
{
    public const FILES = [
        'recipe-file.schema.json' => 'docs/recipe-file.schema.json',
        'recipe.json' => 'docs/examples/recipe.json',
        'recipe-from-a-video.json' => 'docs/examples/recipe-from-a-video.json',
    ];

    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(array_key_exists($file, self::FILES), 404);

        return response()->download(base_path(self::FILES[$file]), $file, ['Content-Type' => 'application/json']);
    }
}
