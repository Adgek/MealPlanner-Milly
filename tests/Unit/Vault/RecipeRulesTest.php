<?php

use App\Grocery\AmountLimits;
use App\Reminders\AheadOfDinner;
use App\Vault\RecipeRules;

/*
 * The bounds a recipe is held to by both doors in (MM-29): the editor and the
 * recipe file. The values are the editor's from MM-15; these pin that the
 * shared copy still names the grocery list's and the reminders' own limits
 * rather than a number written down twice.
 */

it('takes the row count, the amount ceiling and the lead time from the rules that own them', function () {
    expect(RecipeRules::INGREDIENT_ROWS_MAX)->toBe(AmountLimits::INGREDIENT_ROWS_MAX)
        ->and(RecipeRules::AMOUNT_MAX)->toBe(AmountLimits::ENTERED_MAX)
        ->and(RecipeRules::LEAD_TIME_HOURS_MAX)->toBe(AheadOfDinner::LONGEST_LEAD_HOURS);
});

it('keys an ingredient the way the grocery list merges it: name and unit, case and ends ignored', function () {
    expect(RecipeRules::ingredientKey(' Ground Beef ', 'LB'))->toBe(RecipeRules::ingredientKey('ground beef', 'lb'))
        ->and(RecipeRules::ingredientKey('Garlic', 'clove'))->not->toBe(RecipeRules::ingredientKey('Garlic', 'tbsp'))
        ->and(RecipeRules::ingredientKey('Salt', null))->toBe(RecipeRules::ingredientKey('salt', ''))
        ->and(RecipeRules::ingredientKey(['not', 'a', 'name'], 5))->toBe('|5');
});

it('collapses the spaces inside a name, as the grocery list does (MergeKey)', function () {
    expect(RecipeRules::ingredientKey('Ground  beef', 'lb'))->toBe(RecipeRules::ingredientKey('Ground beef', 'lb'));
});

it('trims invisible space a plain trim leaves behind', function () {
    expect(RecipeRules::tidyText("\u{00A0}\u{FEFF} Chili \u{3000}"))->toBe('Chili')
        ->and(RecipeRules::tidyText("\u{00A0}"))->toBe('')
        ->and(RecipeRules::tidyText('Pico  de gallo'))->toBe('Pico  de gallo');
});
