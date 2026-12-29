<?php

namespace App\Vault\RecipeFile;

use App\Models\Recipe;

/**
 * What saving a recipe file did, for the sentence the page shows (MM-29).
 */
final readonly class RecipeFileSaved
{
    /**
     * @param  array<int, string>  $newPacks  bulk packs made because the file named them
     * @param  array<int, string>  $keptAnswers  fields where a replaced recipe's own answer stood
     */
    public function __construct(
        public Recipe $recipe,
        public bool $replaced,
        public array $newPacks = [],
        public array $keptAnswers = [],
    ) {}

    /**
     * What happened, in household words.
     */
    public function describe(): string
    {
        $name = $this->recipe->name;

        $sentences = [$this->replaced
            ? $name.' is replaced from the file. Its cooking history and the nights it is planned on are unchanged.'
            : $name.' is saved from the file.'];

        if ($this->replaced && $this->recipe->isRetired()) {
            $sentences[] = 'It is still out of the vault: bring it back from the list when you want it planned.';
        }

        if ($this->keptAnswers !== []) {
            $sentences[] = 'Kept your answer for '.self::fieldList($this->keptAnswers).'.';
        }

        if ($this->newPacks !== []) {
            $sentences[] = sprintf(
                'New bulk %s: %s, keeping as long as Settings says until you give %s its own fridge life.',
                count($this->newPacks) === 1 ? 'pack' : 'packs',
                implode(', ', $this->newPacks),
                count($this->newPacks) === 1 ? 'it' : 'each',
            );
        }

        if ($this->recipe->isWaitingToBeChecked()) {
            $sentences[] = 'Check what is marked below and save it: until then the picker leaves it out.';
        }

        return implode(' ', $sentences);
    }

    /**
     * "who can cook it and the kid off-ramp", from field names.
     *
     * @param  array<int, string>  $fields
     */
    public static function fieldList(array $fields): string
    {
        $words = array_map(fn (string $field): string => match ($field) {
            'cookable_by' => 'who can cook it',
            'effort_tier' => 'how much cooking it is',
            'kid_off_ramp' => 'the kid off-ramp',
            'cook_steps' => 'how to cook it',
            'healthiness' => 'how healthy it is',
            RecipeFileFormat::GUESSED_AMOUNTS => 'the guessed amounts',
            default => $field,
        }, $fields);

        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words).' and '.$last;
    }
}
