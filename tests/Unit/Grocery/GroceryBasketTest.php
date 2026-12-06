<?php

use App\Enums\CookAssignment;
use App\Grocery\GroceryBasket;
use App\Grocery\GroceryMerge;
use App\Grocery\IngredientNeed;
use App\Planning\Pick;
use App\Planning\RawSplit;
use App\Planning\RawSplitPairing;

/*
 * Which of a window's nights the shop actually has to cover.
 *
 * A freezer night and a night off add no ingredients, and a night nothing fitted
 * must not quietly add any either — all three are real states MM-6 stores, and
 * getting this wrong means buying for a dinner that isn't happening or not buying
 * for one that is.
 *
 * Unit tests: no framework, no database (AGENTS.md). The picks are plain values
 * and the ingredients are handed in as needs keyed by recipe id, which is exactly
 * what GroceryListBuilder loads from the database.
 */

/**
 * The ingredients of the three example recipes, keyed by recipe id.
 *
 * @return array<int, array<int, IngredientNeed>>
 */
function theVaultsNeeds(): array
{
    return [
        1 => [
            aNeed('Ground beef', 1, 'lb', 'Meat'),
            aNeed('Garlic', 3, 'clove', 'Produce'),
        ],
        2 => [
            aNeed('Ground beef', 1, 'lb', 'Meat'),
            aNeed('Tortillas', 8, 'count', 'Dry goods'),
        ],
        3 => [
            aNeed('Pasta', 500, 'g', 'Dry goods'),
        ],
    ];
}

function theBasketFor(array $picks, array $alwaysNeeded = []): array
{
    return GroceryBasket::needs($picks, theVaultsNeeds(), $alwaysNeeded);
}

it('combines the ingredients of every recipe the window planned', function () {
    $list = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
    ]));

    expect($list->lineFor('Ground beef', 'lb')->amount())->toBe('2 lb')
        ->and($list->lineFor('Ground beef', 'lb')->meals)->toBe(['Beef Bulgogi', 'White Boy Tacos'])
        ->and($list->lineFor('Tortillas', 'count')->amount())->toBe('8 count');
});

it('buys nothing for a freezer night', function () {
    // The food was cooked and frozen weeks ago; the portion it holds is the record
    // of that. A freezer night is a meal that needs no shopping.
    $needs = theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::freezerMeal(aNight('2026-01-13'), aFreezerMeal(9, name: 'Frozen minestrone')),
    ]);

    $list = (new GroceryMerge)->merge($needs);

    expect($list->lineFor('Ground beef', 'lb')->amount())->toBe('1 lb')
        ->and($list->lineFor('Ground beef', 'lb')->meals)->toBe(['Beef Bulgogi'])
        ->and($list->count())->toBe(2);
});

it('buys nothing for a night nobody is cooking', function () {
    $needs = theBasketFor([
        Pick::nightOff(aNight('2026-01-12', CookAssignment::Nobody, note: 'Eating out')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(3, name: 'Quick Pasta')),
    ]);

    expect((new GroceryMerge)->merge($needs)->count())->toBe(1);
});

it('buys nothing for a night nothing fitted', function () {
    // "Nothing fits" is a stored outcome, not an empty one (MM-6). The household
    // is being asked to add a recipe, not to shop for a dinner that doesn't exist.
    $needs = theBasketFor([
        Pick::nothingFits(aNight('2026-01-12'), aNothingFitsReason()),
        Pick::unplanned(aNight('2026-01-13')),
    ]);

    expect($needs)->toBe([])
        ->and((new GroceryMerge)->merge($needs)->isEmpty())->toBeTrue();
});

it('always adds the kid backup foods, whatever is for dinner', function () {
    $kidFoods = [
        new IngredientNeed(
            name: 'Chicken nuggets',
            quantity: 1,
            unit: 'bag',
            storeSection: IngredientNeed::KID_BACKUP,
            meal: IngredientNeed::KID_BACKUP,
        ),
    ];

    $list = (new GroceryMerge)->merge(theBasketFor([
        Pick::nightOff(aNight('2026-01-12', CookAssignment::Nobody)),
    ], $kidFoods));

    expect($list->count())->toBe(1)
        ->and($list->sectionNames())->toBe([IngredientNeed::KID_BACKUP])
        ->and($list->lineFor('Chicken nuggets', 'bag')->amount())->toBe('1 bag');
});

it('merges a kid backup food into a recipe line that measures it the same way', function () {
    // The kid foods go on last on purpose, so a recipe's store section and
    // spelling win and the line reads as one thing to buy. This only happens when
    // the two agree on the unit, which is the narrow case.
    $kidFoods = [
        new IngredientNeed(
            name: 'tortillas',
            quantity: 8,
            unit: 'count',
            storeSection: IngredientNeed::KID_BACKUP,
            meal: IngredientNeed::KID_BACKUP,
        ),
    ];

    $list = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(2, name: 'White Boy Tacos')),
    ], $kidFoods));

    $line = $list->lineFor('Tortillas', 'count');

    expect($line->amount())->toBe('16 count')
        ->and($line->section)->toBe('Dry goods')
        ->and($line->meals)->toBe(['White Boy Tacos', IngredientNeed::KID_BACKUP]);
});

it('makes a different list once a night has been re-rolled', function () {
    // "Make the list again whenever the plan changes": Tuesday was tacos, the
    // household re-rolled it, and the tortillas are no longer anybody's dinner.
    $before = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
    ]));

    $after = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(3, name: 'Quick Pasta')),
    ]));

    expect($before->lineFor('Tortillas', 'count'))->not->toBeNull()
        ->and($after->lineFor('Tortillas', 'count'))->toBeNull()
        ->and($after->lineFor('Pasta', 'g')->amount())->toBe('500 g')
        // Half of Tuesday's beef left with the tacos.
        ->and($before->lineFor('Ground beef', 'lb')->amount())->toBe('2 lb')
        ->and($after->lineFor('Ground beef', 'lb')->amount())->toBe('1 lb');
});

it('names the recipes whose ingredients the shop needs', function () {
    $ids = GroceryBasket::recipeIds([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1)),
        Pick::freezerMeal(aNight('2026-01-13'), aFreezerMeal(9)),
        Pick::recipe(aNight('2026-01-14'), aRecipe(1)),
        Pick::nightOff(aNight('2026-01-15', CookAssignment::Nobody)),
    ]);

    expect($ids)->toBe([1]);
});

it('keeps a kid backup food beside the recipe line it cannot merge with', function () {
    // The off-ramp is stocked in packs — a bag, a loaf, a box — and no recipe
    // measures tortillas in bags. Nothing here converts one into the other, so
    // there are two lines; what matters is that they are in the same section,
    // read together, instead of two lines in two places the household buys twice.
    $kidFoods = [
        new IngredientNeed(
            name: 'Tortillas',
            quantity: 1,
            unit: 'bag',
            storeSection: IngredientNeed::KID_BACKUP,
            meal: IngredientNeed::KID_BACKUP,
        ),
    ];

    $list = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(2, name: 'White Boy Tacos')),
    ], $kidFoods));

    expect($list->sectionNames())->toBe(['Dry goods', 'Meat'])
        ->and($list->lineFor('Tortillas', 'count')->amount())->toBe('8 count')
        ->and($list->lineFor('Tortillas', 'bag')->amount())->toBe('1 bag')
        ->and($list->lineFor('Tortillas', 'bag')->section)->toBe('Dry goods')
        ->and($list->lineFor('Tortillas', 'bag')->meals)->toBe([IngredientNeed::KID_BACKUP]);
});

it('keeps a kid backup food nobody measured beside the same line', function () {
    // kid_backup_foods.quantity and .unit are both nullable, so this is the other
    // shape the inventory really comes in.
    $kidFoods = [
        new IngredientNeed(
            name: 'Tortillas',
            storeSection: IngredientNeed::KID_BACKUP,
            meal: IngredientNeed::KID_BACKUP,
        ),
    ];

    $list = (new GroceryMerge)->merge(theBasketFor([
        Pick::recipe(aNight('2026-01-12'), aRecipe(2, name: 'White Boy Tacos')),
    ], $kidFoods));

    expect($list->sectionNames())->toBe(['Dry goods', 'Meat'])
        ->and($list->count())->toBe(3)
        ->and($list->lineFor('Tortillas')->section)->toBe('Dry goods')
        ->and($list->lineFor('Tortillas')->meals)->toBe([IngredientNeed::KID_BACKUP]);
});

it('keeps two measures of one ingredient together, wherever they came from', function () {
    // The same rule, with no kid food in sight: a pound of beef and 500 g of beef
    // are two lines because nothing converts, but they are one thing to buy and
    // belong under one heading.
    $list = (new GroceryMerge)->merge([
        aNeed('Ground beef', 1, 'lb', 'Meat', meal: 'Chili'),
        aNeed('Ground beef', 500, 'g', 'Butcher', meal: 'Beef Bulgogi'),
    ]);

    expect($list->sectionNames())->toBe(['Meat'])
        ->and($list->lineFor('Ground beef', 'g')->section)->toBe('Meat');
});

/*
 * The raw-split note on the list (MM-11): a bulk pack two dinners split names each
 * dinner with its night on the pack's line, so the shopper buys one pack and the
 * cook knows which half is whose.
 */

/**
 * @return array<int, RawSplit>
 */
function bulgogiAndTacosSplit(string $tacosNight = '2026-01-13'): array
{
    $beef = aPack(1, 'Ground beef');

    return RawSplitPairing::pairs([
        onNight('2026-01-12', aRecipe(1, name: 'Beef Bulgogi', packs: [$beef])),
        onNight($tacosNight, aRecipe(2, name: 'White Boy Tacos', packs: [$beef])),
    ], aDate('2026-01-11'));
}

it('names each half of a split pack with its night on the pack’s line', function () {
    $list = (new GroceryMerge)->merge(GroceryBasket::needs([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
    ], theVaultsNeeds(), [], bulgogiAndTacosSplit()));

    expect($list->lineFor('Ground beef', 'lb')->amount())->toBe('2 lb')
        ->and($list->lineFor('Ground beef', 'lb')->mealsLabel())->toBe('Beef Bulgogi Mon, White Boy Tacos Tue')
        // The rest of each dinner is not the pack, and reads as it always has.
        ->and($list->lineFor('Garlic', 'clove')->meals)->toBe(['Beef Bulgogi'])
        ->and($list->lineFor('Tortillas', 'count')->meals)->toBe(['White Boy Tacos']);
});

it('marks the half that has to be frozen on the list', function () {
    $list = (new GroceryMerge)->merge(GroceryBasket::needs([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-14'), aRecipe(2, name: 'White Boy Tacos')),
    ], theVaultsNeeds(), [], bulgogiAndTacosSplit('2026-01-14')));

    expect($list->lineFor('Ground beef', 'lb')->mealsLabel())->toBe('Beef Bulgogi Mon, White Boy Tacos Wed from frozen');
});

it('ties the two lines of a split pack together when its halves are in different units', function () {
    // MM-27, from the MM-11 review: units never convert (MM-7), so a pound for the
    // bulgogi and 500 g for the tacos are two lines. One pack is still what is bought,
    // and each line says whose the other half is, so nobody buys two.
    $needs = theVaultsNeeds();
    $needs[2][0] = aNeed('Ground beef', 500, 'g', 'Meat');

    $list = (new GroceryMerge)->merge(GroceryBasket::needs([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
    ], $needs, [], bulgogiAndTacosSplit()));

    expect($list->lineFor('Ground beef', 'lb')->mealsLabel())->toBe('Beef Bulgogi Mon, one pack with White Boy Tacos Tue')
        ->and($list->lineFor('Ground beef', 'g')->mealsLabel())->toBe('White Boy Tacos Tue, one pack with Beef Bulgogi Mon')
        // One unit, one line: nothing to tie.
        ->and((new GroceryMerge)->merge(GroceryBasket::needs([
            Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
            Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
        ], theVaultsNeeds(), [], bulgogiAndTacosSplit()))->lineFor('Ground beef', 'lb')->mealsLabel())
        ->toBe('Beef Bulgogi Mon, White Boy Tacos Tue');
});

it('ties a frozen half’s line to its partner when the units differ', function () {
    $needs = theVaultsNeeds();
    $needs[2][0] = aNeed('Ground beef', 500, 'g', 'Meat');

    $list = (new GroceryMerge)->merge(GroceryBasket::needs([
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-14'), aRecipe(2, name: 'White Boy Tacos')),
    ], $needs, [], bulgogiAndTacosSplit('2026-01-14')));

    expect($list->lineFor('Ground beef', 'g')->mealsLabel())->toBe('White Boy Tacos Wed from frozen, one pack with Beef Bulgogi Mon');
});

it('changes only the label of a split line, never its amount', function () {
    // AmountLimits::worstLine() bounds a line by the recipes' own amounts (MM-24).
    // A split adds no need and no quantity, so the bound holds as it was.
    $picks = [
        Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi')),
        Pick::recipe(aNight('2026-01-13'), aRecipe(2, name: 'White Boy Tacos')),
    ];

    $plain = (new GroceryMerge)->merge(GroceryBasket::needs($picks, theVaultsNeeds()));
    $split = (new GroceryMerge)->merge(GroceryBasket::needs($picks, theVaultsNeeds(), [], bulgogiAndTacosSplit()));

    $amounts = fn ($list) => array_map(fn ($line) => [$line->mergeKey(), $line->quantity], $list->lines());

    expect($amounts($split))->toBe($amounts($plain))
        ->and(count(GroceryBasket::needs($picks, theVaultsNeeds(), [], bulgogiAndTacosSplit())))
        ->toBe(count(GroceryBasket::needs($picks, theVaultsNeeds())));
});

// ---------------------------------------------------------------------
// Kitchen projects on the prep block (MM-12)
// ---------------------------------------------------------------------

it('adds a project on the window’s prep block to the list, after the dinners and before the kid backups', function () {
    $needs = GroceryBasket::needs(
        [Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi'))],
        theVaultsNeeds(),
        [aNeed('Chicken nuggets', 1, 'bag', meal: IngredientNeed::KID_BACKUP)],
        projectNeeds: [
            aNeed('Garlic', 2, 'clove', 'Produce', meal: 'Mon prep: Big batch minestrone'),
            aNeed('Carrots', 4, null, 'Produce', meal: 'Mon prep: Big batch minestrone'),
        ],
    );

    expect(array_map(fn (IngredientNeed $need) => [$need->name, $need->meal], $needs))->toBe([
        ['Ground beef', 'Beef Bulgogi'],
        ['Garlic', 'Beef Bulgogi'],
        ['Garlic', 'Mon prep: Big batch minestrone'],
        ['Carrots', 'Mon prep: Big batch minestrone'],
        ['Chicken nuggets', IngredientNeed::KID_BACKUP],
    ]);
});

it('merges a project’s ingredient into the dinners’ line by the same rule, adding the amounts', function () {
    $list = (new GroceryMerge)->merge(GroceryBasket::needs(
        [Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi'))],
        theVaultsNeeds(),
        projectNeeds: [aNeed('garlic', 2, 'clove', 'Produce', meal: 'Mon prep: Big batch minestrone')],
    ));

    expect($list->lineFor('Garlic', 'clove')->amount())->toBe('5 clove')
        ->and($list->lineFor('Garlic', 'clove')->meals)->toBe(['Beef Bulgogi', 'Mon prep: Big batch minestrone']);
});

it('buys for a project even in a window with no dinner to buy for', function () {
    $needs = GroceryBasket::needs(
        [Pick::nightOff(aNight('2026-01-12', cook: CookAssignment::Nobody))],
        theVaultsNeeds(),
        projectNeeds: [aNeed('Dried chickpeas', 500, 'g', 'Dry goods', meal: 'Mon prep: Hummus')],
    );

    expect($needs)->toHaveCount(1)
        ->and($needs[0]->name)->toBe('Dried chickpeas');
});

it('labels a project’s needs with the prep block it is on', function () {
    expect(GroceryBasket::projectLabel('Big batch minestrone', aDate('2026-01-12')))
        ->toBe('Mon prep: Big batch minestrone');
});
