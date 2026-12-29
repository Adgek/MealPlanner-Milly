<?php

use App\Vault\CookingSteps;
use App\Vault\RecipeRules;

/*
 * How to cook it (MM-50): one line per step, as the editor's box and a recipe file
 * give them. Plain values, no database (AGENTS.md).
 */

it('reads a line per step, and drops the empty ones', function (string $text, array $steps) {
    expect(CookingSteps::fromText($text))->toBe($steps);
})->with([
    'nothing' => ['', []],
    'only space' => [" \n\t\n\u{00A0}\n", []],
    'a reminder' => ['Brown the beef, then the seasoning. Warm the tortillas last.', ['Brown the beef, then the seasoning. Warm the tortillas last.']],
    'steps, with gaps between them' => ["Brown the beef.\n\n  Add the beans.  \n", ['Brown the beef.', 'Add the beans.']],
    'the line ends of Windows and an old Mac' => ["One\r\nTwo\rThree", ['One', 'Two', 'Three']],
    'a tab inside a step' => ["Stir\tin the beans", ['Stir in the beans']],
]);

it('takes the numbers and bullets off a pasted recipe, because the card numbers it', function (string $line, array $steps) {
    expect(CookingSteps::fromText($line))->toBe($steps);
})->with([
    ['1. Brown the beef', ['Brown the beef']],
    ['12) Rest it', ['Rest it']],
    ['- Brown the beef', ['Brown the beef']],
    ['• Brown the beef', ['Brown the beef']],
    'a number on a line of its own' => ["1.\nBrown the beef", ['Brown the beef']],
    'an amount is not a number' => ['1.5 cups of stock go in', ['1.5 cups of stock go in']],
    'nor is a time' => ['10 minutes on low', ['10 minutes on low']],
]);

it('gives back the text it read', function () {
    expect(CookingSteps::toText(['Brown the beef.', 'Add the beans.']))->toBe("Brown the beef.\nAdd the beans.")
        ->and(CookingSteps::toText([]))->toBe('')
        ->and(CookingSteps::toText(null))->toBe('');
});

it('says what is wrong, and which step', function () {
    $long = str_repeat('a', RecipeRules::COOK_STEP_MAX);

    expect(CookingSteps::problem([]))->toBeNull()
        ->and(CookingSteps::problem(array_fill(0, RecipeRules::COOK_STEPS_MAX, $long)))->toBeNull()
        ->and(CookingSteps::problem(['Fine', $long.'a']))->toBe('Step 2 is longer than 500 characters. Split it over two lines.')
        ->and(CookingSteps::problem(array_fill(0, RecipeRules::COOK_STEPS_MAX + 1, 'Stir')))->toBe('That is 41 steps, and a recipe holds 40. Put some of them on one line.');
});
