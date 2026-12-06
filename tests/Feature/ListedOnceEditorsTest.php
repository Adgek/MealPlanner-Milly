<?php

use App\Livewire\BulkIngredients;
use App\Livewire\KidFoods;
use App\Livewire\Kitchen;
use App\Models\BulkIngredient;
use App\Models\FreezerItem;
use App\Models\KidBackupFood;
use Livewire\Livewire;

/*
 * The three short-list editors share one "a name is on the list once" rule
 * (MM-25, App\Support\ListedOnce, unit-tested on its own). These check that each
 * page uses it: two new rows that the database would call the same name are
 * refused on the form, with nothing saved, instead of breaking the save on the
 * unique index halfway through.
 */

dataset('short lists', [
    'bulk ingredients' => [BulkIngredients::class, BulkIngredient::class],
    'freezer stash' => [Kitchen::class, FreezerItem::class],
    'kid backup foods' => [KidFoods::class, KidBackupFood::class],
]);

it('refuses the same new name twice, whatever its case', function (string $page, string $model) {
    Livewire::test($page)
        ->call('addRow')
        ->call('addRow')
        ->set('rows.0.name', 'Crème fraîche')
        ->set('rows.1.name', 'crème FRAÎCHE')
        ->call('save')
        ->assertHasErrors(['rows.0.name', 'rows.1.name'])
        ->assertSee('That name is on the list twice.');

    expect($model::query()->count())->toBe(0);
})->with('short lists');

it('refuses two new names the column calls the same, accents and all', function (string $page, string $model) {
    // utf8mb4_unicode_ci: 'Crème fraîche' = 'Creme fraiche'. Before MM-25 the
    // form let both through and the second insert hit the unique index.
    Livewire::test($page)
        ->call('addRow')
        ->call('addRow')
        ->set('rows.0.name', 'Crème fraîche')
        ->set('rows.1.name', 'Creme fraiche')
        ->call('save')
        ->assertHasErrors(['rows.0.name', 'rows.1.name'])
        ->assertSee('That name is on the list twice.');

    expect($model::query()->count())->toBe(0);
})->with('short lists');

it('still saves two different names', function (string $page, string $model) {
    Livewire::test($page)
        ->call('addRow')
        ->call('addRow')
        ->set('rows.0.name', 'Crème fraîche')
        ->set('rows.1.name', 'Cream cheese')
        ->call('save')
        ->assertHasNoErrors();

    expect($model::query()->orderBy('name')->pluck('name')->all())
        ->toBe(['Cream cheese', 'Crème fraîche']);
})->with('short lists');
