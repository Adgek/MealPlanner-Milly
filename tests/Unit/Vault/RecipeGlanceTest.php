<?php

use App\Grocery\GrocerySectionOrder;
use App\Vault\IngredientCard;
use App\Vault\RecipeGlance;

/*
 * What the recipe card says (MM-41): the words for a prep step's lead time, whether
 * the source is a link, and the two ingredient cards, "To buy" and "Check you have".
 * And the initials that stand in for a photo on the rows of /recipes (MM-42).
 */

/**
 * @return array{name: string, quantity: float|null, unit: string|null, store_section: string|null, pantry_basic: bool, quantity_guessed: bool}
 */
function anIngredientRow(string $name, ?float $quantity = 1, ?string $unit = 'lb', ?string $section = 'Produce', bool $basic = false, bool $guessed = false): array
{
    return ['name' => $name, 'quantity' => $quantity, 'unit' => $unit, 'store_section' => $section, 'pantry_basic' => $basic, 'quantity_guessed' => $guessed];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ingredientRows(int $count, bool $basic = false): array
{
    return array_map(fn (int $n): array => anIngredientRow("Thing {$n}", section: $n % 2 ? 'Produce' : 'Meat', basic: $basic), range(1, $count));
}

it('says how far ahead a prep step starts', function (int $hours, string $words) {
    expect(RecipeGlance::lead($hours))->toBe($words);
})->with([
    'part of cooking' => [0, 'While you cook'],
    'below zero, which only SQL can store' => [-3, 'While you cook'],
    'one hour' => [1, '1 hour before dinner'],
    'the afternoon' => [4, '4 hours before dinner'],
    'just under a day' => [23, '23 hours before dinner'],
    'a day' => [24, 'The night before, 24 hours ahead'],
    'just over a day' => [25, '25 hours before dinner'],
    'two days' => [48, '2 days before dinner'],
    'a week' => [168, '7 days before dinner'],
]);

it('links a source only when it is a web address', function (?string $source, ?string $site) {
    expect(RecipeGlance::site($source))->toBe($site);
})->with([
    'a page' => ['https://www.example.com/recipes/chili', 'example.com'],
    'plain http' => ['http://cooking.example.com', 'cooking.example.com'],
    'capitals' => ['HTTPS://Example.com/a', 'example.com'],
    'a cookbook' => ['Salt Fat Acid Heat, page 12', null],
    'a video by name' => ['YouTube: Mama Phat', null],
    'a script' => ['javascript:alert(1)', null],
    'a script dressed as an address' => ['javascript://example.com/%0aalert(1)', null],
    'half an address' => ['https://', null],
    'nothing' => [null, null],
    'blank' => ['', null],
]);

it('stands a dish’s initials in for its photo', function (string $name, string $initials) {
    expect(RecipeGlance::initials($name))->toBe($initials);
})->with([
    'two words' => ['Quick Pasta', 'QP'],
    'one word' => ['Pupusas', 'P'],
    'more words than fit' => ['White Boy Tacos', 'WB'],
    'lower case' => ['quick pasta', 'QP'],
    'a small word between' => ['Mac and Cheese', 'MC'],
    'a sign between' => ['Mac & Cheese', 'MC'],
    'only small words' => ['The', 'T'],
    'an accent' => ['crème brûlée', 'CB'],
    'an accent first' => ['Éclairs', 'É'],
    'brackets and quotes' => ['(Mom’s) “best” chili', 'MB'],
    'a number' => ['15-minute pasta', '1P'],
    'a letter that has no single capital' => ['ßa', 'ß'],
    'another alphabet' => ['麻婆豆腐', '麻'],
    'extra spaces' => ["  Quick \t\n Pasta ", 'QP'],
    'nothing to take a letter from' => ['🍕 !!', ''],
    'blank' => ['', ''],
]);

it('keeps what to buy apart from what to check for', function () {
    $cards = IngredientCard::pair([
        anIngredientRow('Ground beef', section: 'Meat'),
        anIngredientRow('Cumin', 1, 'tbsp', 'Pantry', basic: true),
        anIngredientRow('Onion', 2, 'count'),
    ], [], new GrocerySectionOrder);

    expect($cards)->toHaveCount(2)
        ->and($cards[0]->toBuy)->toBeTrue()
        ->and($cards[0]->title())->toBe('To buy')
        ->and($cards[0]->names())->toBe('Ground beef, Onion')
        ->and($cards[1]->toBuy)->toBeFalse()
        ->and($cards[1]->title())->toBe('Check you have')
        ->and($cards[1]->names())->toBe('Cumin');
});

it('leaves out a card with nothing on it', function () {
    $order = new GrocerySectionOrder;

    expect(IngredientCard::pair([], [], $order))->toBe([])
        ->and(IngredientCard::pair([anIngredientRow('Onion')], [], $order))->toHaveCount(1)
        ->and(IngredientCard::pair([anIngredientRow('Salt', basic: true)], [], $order)[0]->title())->toBe('Check you have');
});

it('opens a short list to buy, and folds a long one and everything to check for', function () {
    $order = new GrocerySectionOrder;

    expect(IngredientCard::pair(ingredientRows(IngredientCard::LONG), [], $order)[0]->opensUnfolded())->toBeTrue()
        ->and(IngredientCard::pair(ingredientRows(IngredientCard::LONG + 1), [], $order)[0]->opensUnfolded())->toBeFalse()
        ->and(IngredientCard::pair(ingredientRows(1, basic: true), [], $order)[0]->opensUnfolded())->toBeFalse();
});

it('splits only a long list by store section, in the order the household walks the store', function () {
    $short = IngredientCard::pair(ingredientRows(IngredientCard::LONG), [], new GrocerySectionOrder)[0];
    $long = IngredientCard::pair([...ingredientRows(IngredientCard::LONG), anIngredientRow('Ice', section: null), anIngredientRow('Lime', section: ' produce ')], [], new GrocerySectionOrder(['Produce', 'Meat']))[0];

    expect($short->sections)->toHaveCount(1)
        ->and($short->sections[0]['name'])->toBeNull()
        ->and(array_column($long->sections, 'name'))->toBe(['Produce', 'Meat', 'Other'])
        ->and(array_column($long->sections[0]['rows'], 'name'))->toContain('Thing 1', 'Lime')
        ->and($long->count())->toBe(IngredientCard::LONG + 2)
        // Read in the order it is shown.
        ->and($long->names())->toStartWith('Thing 1, Thing 3');
});

it('writes an amount the way the household reads it', function (?float $quantity, ?string $unit, ?string $amount) {
    $card = IngredientCard::pair([anIngredientRow('Thing', $quantity, $unit)], [], new GrocerySectionOrder)[0];

    expect($card->sections[0]['rows'][0]['amount'])->toBe($amount);
})->with([
    'a unit' => [1.5, 'lb', '1.5 lb'],
    'a count needs no unit' => [2.0, 'count', '2'],
    'no unit' => [3.0, null, '3'],
    'nobody said' => [null, null, null],
    'a unit with no number is not an amount' => [null, 'lb', null],
]);

it('marks an ingredient that splits a bulk pack, and an amount a file guessed', function () {
    $rows = IngredientCard::pair(
        [anIngredientRow('ground beef'), anIngredientRow('Lime', guessed: true)],
        ['Ground beef' => 2],
        new GrocerySectionOrder,
    )[0]->sections[0]['rows'];

    expect($rows[0]['pack_days'])->toBe(2)
        ->and($rows[0]['guessed'])->toBeFalse()
        ->and($rows[1]['pack_days'])->toBeNull()
        ->and($rows[1]['guessed'])->toBeTrue();
});

it('names the packs no ingredient is called after', function () {
    expect(IngredientCard::otherPacks(['Lean ground beef', 'TORTILLAS'], ['Ground beef' => 2, 'Tortillas' => 3]))->toBe(['Ground beef' => 2])
        ->and(IngredientCard::otherPacks([], []))->toBe([]);
});
