<?php

use App\Models\BulkIngredient;
use App\Planning\BulkPack;
use App\Settings\HouseholdSettings;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * Bulk ingredients, and the fridge-life fallback: "if it is not set, the Settings
 * default applies".
 */

it('creates a bulk ingredient and reads it back', function () {
    BulkIngredient::create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    $ingredient = BulkIngredient::firstWhere('name', 'Ground beef');

    expect($ingredient->fridge_life_days)->toBe(2)
        ->and($ingredient->fridgeLifeDays())->toBe(2);
});

it('falls back to the Settings default when it has no fridge life of its own', function () {
    $ingredient = BulkIngredient::factory()->withoutFridgeLife()->create();

    expect($ingredient->fridge_life_days)->toBeNull()
        // The starting default from docs/decisions.md.
        ->and($ingredient->fridgeLifeDays())->toBe(2);
});

it('follows the Settings default when the household changes it', function () {
    $ingredient = BulkIngredient::factory()->withoutFridgeLife()->create();

    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 4);

    expect($ingredient->fridgeLifeDays())->toBe(4);
});

it('prefers its own fridge life over the Settings default', function () {
    $ingredient = BulkIngredient::factory()->fridgeLifeDays(1)->create();

    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 7);

    // Chicken does not keep as long as the household's general rule.
    expect($ingredient->fridgeLifeDays())->toBe(1);
});

it('refuses two bulk ingredients with the same name', function () {
    BulkIngredient::factory()->create(['name' => 'Ground beef']);

    expect(fn () => BulkIngredient::factory()->create(['name' => 'Ground beef']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('is paired within the editors’ fridge-life range whatever was stored (MM-25)', function () {
    // An import or a hand edit can store what the pages refuse. MM-11 reads the
    // pack through BulkPack, which holds the same range the pages validate with.
    $month = BulkIngredient::factory()->fridgeLifeDays(30)->create(['name' => 'Ground beef']);
    $none = BulkIngredient::factory()->fridgeLifeDays(0)->create(['name' => 'Chicken thighs']);

    expect(BulkPack::fromModel($month)->fridgeLifeDays)->toBe(BulkPack::LONGEST_FRIDGE_LIFE_DAYS)
        ->and(BulkPack::fromModel($none)->fridgeLifeDays)->toBe(BulkPack::SHORTEST_FRIDGE_LIFE_DAYS)
        ->and($month->fridgeLifeDays())->toBe(14);

    // And the Settings fallback, if a row was ever written past the range.
    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 21);
    $plain = BulkIngredient::factory()->withoutFridgeLife()->create(['name' => 'Tortillas']);

    expect(BulkPack::fromModel($plain, HouseholdSettings::rawSplitFridgeLifeDays())->fridgeLifeDays)->toBe(14)
        ->and($plain->fridgeLifeDays())->toBe(14);
});
