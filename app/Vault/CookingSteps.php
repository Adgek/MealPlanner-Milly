<?php

namespace App\Vault;

/**
 * How to cook a recipe, one line per step (MM-50). Two or more lines are steps; one
 * line is only a reminder ("Brown the beef, then the seasoning").
 *
 * These are read at the stove and nothing else reads them: they are never a prep step,
 * so they never make a reminder. That is `recipe_prep_steps`.
 *
 * Plain values in and out, so tests/Unit/Vault pins each rule (AGENTS.md).
 */
final class CookingSteps
{
    /**
     * The steps in what the household typed: a line each, empty lines dropped. The
     * numbers and bullets of a pasted recipe come off, because the card numbers them.
     *
     * @return array<int, string>
     */
    public static function fromText(string $text): array
    {
        $steps = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = RecipeRules::tidyText((string) preg_replace('/[\x{0000}-\x{001F}\x{007F}]+/u', ' ', $line));
            // "1. ", "2) ", "- ", "• ": a space has to follow, so "1.5 cups" stays whole.
            $line = RecipeRules::tidyText((string) preg_replace('/^(?:\d{1,2}[.)]|[-*•])(?:\s+|$)/u', '', $line));

            if ($line !== '') {
                $steps[] = $line;
            }
        }

        return $steps;
    }

    /**
     * The steps as the editor's box shows them.
     *
     * @param  array<int, string>|null  $steps
     */
    public static function toText(?array $steps): string
    {
        return implode("\n", $steps ?? []);
    }

    /**
     * What is wrong with the steps, in a sentence, or null when they can be saved.
     *
     * @param  array<int, string>  $steps
     */
    public static function problem(array $steps): ?string
    {
        if (count($steps) > RecipeRules::COOK_STEPS_MAX) {
            return sprintf(
                'That is %d steps, and a recipe holds %d. Put some of them on one line.',
                count($steps),
                RecipeRules::COOK_STEPS_MAX,
            );
        }

        foreach ($steps as $index => $step) {
            if (mb_strlen($step) > RecipeRules::COOK_STEP_MAX) {
                return sprintf(
                    'Step %d is longer than %d characters. Split it over two lines.',
                    $index + 1,
                    RecipeRules::COOK_STEP_MAX,
                );
            }
        }

        return null;
    }
}
