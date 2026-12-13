<?php

use App\Livewire\BulkIngredients;
use App\Livewire\Settings;
use App\Models\BulkIngredient;
use App\Planning\BulkPack;
use App\Settings\HouseholdSettings;
use Livewire\Livewire;

/*
 * A raw split's fridge life is one range, kept in one place (MM-25): the
 * Settings default and a bulk ingredient's own value are the same quantity, so
 * both pages accept and refuse the same numbers, say the same thing, and put the
 * same bounds on the box — all read from BulkPack, which the pairing (MM-11)
 * reads too. Before MM-25 the two pages each wrote 14 down for themselves.
 */

it('lets both pages save the longest fridge life and no longer', function () {
    $longest = BulkPack::LONGEST_FRIDGE_LIFE_DAYS;
    BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    Livewire::test(BulkIngredients::class)
        ->set('rows.0.fridge_life_days', (string) $longest)
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(Settings::class)
        ->set('rawSplitFridgeLifeDays', (string) $longest)
        ->call('save')
        ->assertHasNoErrors();

    expect(BulkIngredient::query()->sole()->fridge_life_days)->toBe($longest)
        ->and(HouseholdSettings::rawSplitFridgeLifeDays())->toBe($longest);

    $tooLong = 'Two weeks in the fridge is not a raw split. Use '.$longest.' days or fewer.';

    Livewire::test(BulkIngredients::class)
        ->set('rows.0.fridge_life_days', (string) ($longest + 1))
        ->call('save')
        ->assertHasErrors('rows.0.fridge_life_days')
        ->assertSee($tooLong);

    Livewire::test(Settings::class)
        ->set('rawSplitFridgeLifeDays', (string) ($longest + 1))
        ->call('save')
        ->assertHasErrors('rawSplitFridgeLifeDays')
        ->assertSee($tooLong);
});

it('lets both pages save the shortest fridge life and nothing shorter', function () {
    $shortest = BulkPack::SHORTEST_FRIDGE_LIFE_DAYS;
    BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    Livewire::test(BulkIngredients::class)
        ->set('rows.0.fridge_life_days', (string) $shortest)
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(Settings::class)
        ->set('rawSplitFridgeLifeDays', (string) ($shortest - 1))
        ->call('save')
        ->assertHasErrors('rawSplitFridgeLifeDays')
        ->assertSee('A raw split has to keep for at least a day.');

    Livewire::test(BulkIngredients::class)
        ->set('rows.0.fridge_life_days', (string) ($shortest - 1))
        ->call('save')
        ->assertHasErrors('rows.0.fridge_life_days')
        ->assertSee('A raw split has to keep for at least a day.');
});

it('puts the same bounds on both boxes', function () {
    BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    $bounds = 'min="'.BulkPack::SHORTEST_FRIDGE_LIFE_DAYS.'" max="'.BulkPack::LONGEST_FRIDGE_LIFE_DAYS.'"';

    expect(preg_replace('/\s+/', ' ', $this->get('/recipes/bulk-ingredients')->assertOk()->getContent()))
        ->toContain($bounds)
        ->and(preg_replace('/\s+/', ' ', $this->get('/settings')->assertOk()->getContent()))
        ->toContain($bounds);
});
