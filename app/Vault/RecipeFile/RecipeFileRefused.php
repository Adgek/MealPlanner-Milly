<?php

namespace App\Vault\RecipeFile;

use RuntimeException;

/**
 * A recipe file that cannot be saved, with every reason at once (MM-29).
 *
 * Each problem starts with the field as the file spells it —
 * `ingredients[3].unit (Garlic): "handful" is not a unit. …` — so the household,
 * or the agent they paste it back to, can find it and fix the whole file in one
 * go. Nothing was written: the reader writes nothing, and the import refuses
 * before its transaction or inside it.
 */
final class RecipeFileRefused extends RuntimeException
{
    /**
     * @param  array<int, string>  $problems
     */
    public function __construct(
        public readonly array $problems,
        public readonly ?string $recipeName = null,
    ) {
        parent::__construct($this->headline().' '.implode(' ', $problems));
    }

    /**
     * The line above the list: which recipe was not saved, and how many problems.
     */
    public function headline(): string
    {
        $count = count($this->problems);

        return sprintf(
            '%s The file has %d %s:',
            $this->recipeName === null ? 'Nothing was saved.' : $this->recipeName.' was not saved.',
            $count,
            $count === 1 ? 'problem' : 'problems',
        );
    }
}
