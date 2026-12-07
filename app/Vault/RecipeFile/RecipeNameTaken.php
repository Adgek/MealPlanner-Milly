<?php

namespace App\Vault\RecipeFile;

use App\Models\Recipe;
use RuntimeException;

/**
 * The file's recipe name is already in the vault (MM-29). Nothing was written;
 * the page asks whether to replace that recipe or save under another name.
 */
final class RecipeNameTaken extends RuntimeException
{
    public function __construct(public readonly Recipe $recipe)
    {
        parent::__construct($recipe->name.' is already in the vault.');
    }
}
