<?php

use App\Models\Setting;
use App\Settings\HouseholdSettings;
use Database\Seeders\HouseholdDefaultsSeeder;

/*
 * The rename of freezer_meals_on_chaos_nights_only (MM-18), run both ways.
 *
 * The household's stored choice is the thing that must survive. The seeder only
 * ever adds a missing key, and it writes the default `true` under the new key, so
 * a seed that runs before the migration leaves a new row that says "on" next to the
 * old row that says "off". The migration has to let the old row win in that case.
 */

const OLD_FREEZER_KEY = 'freezer_meals_on_chaos_nights_only';
const NEW_FREEZER_KEY = 'freezer_meals_on_solo_or_chaos_nights_only';

function renameMigration(): object
{
    return require database_path('migrations/2026_12_04_000001_rename_freezer_setting_for_solo_nights.php');
}

function storedFreezerChoice(string $key): mixed
{
    return Setting::query()->where('key', $key)->value('value');
}

it('keeps a switched-off freezer rule when the seeder ran before the migration', function () {
    // db:seed before migrate: the old row says off, the seeder has written the new
    // key as on. The household's choice is the old row's, so off it stays.
    Setting::query()->create(['key' => OLD_FREEZER_KEY, 'value' => false]);
    (new HouseholdDefaultsSeeder)->run();
    expect(storedFreezerChoice(NEW_FREEZER_KEY))->toBeTrue();

    renameMigration()->up();

    expect(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeFalse()
        ->and(Setting::query()->where('key', OLD_FREEZER_KEY)->exists())->toBeFalse();
});

it('moves a stored choice to the new key when the new key is not there yet', function () {
    Setting::query()->create(['key' => OLD_FREEZER_KEY, 'value' => false]);

    renameMigration()->up();

    expect(storedFreezerChoice(NEW_FREEZER_KEY))->toBeFalse()
        ->and(Setting::query()->where('key', OLD_FREEZER_KEY)->exists())->toBeFalse();
});

it('leaves the new key alone when there is no old row to move', function () {
    Setting::query()->create(['key' => NEW_FREEZER_KEY, 'value' => false]);

    renameMigration()->up();

    expect(storedFreezerChoice(NEW_FREEZER_KEY))->toBeFalse();
});

it('does nothing the second time it runs', function () {
    Setting::query()->create(['key' => OLD_FREEZER_KEY, 'value' => false]);

    renameMigration()->up();
    renameMigration()->up();

    expect(storedFreezerChoice(NEW_FREEZER_KEY))->toBeFalse()
        ->and(Setting::query()->where('key', OLD_FREEZER_KEY)->exists())->toBeFalse()
        ->and(Setting::query()->whereIn('key', [OLD_FREEZER_KEY, NEW_FREEZER_KEY])->count())->toBe(1);
});

it('hands the choice back under the old key when rolled back', function () {
    // Rolling the code back must not reset the household's choice: the code that
    // ran before MM-18 reads the old key, so the old key has to say what they chose.
    Setting::query()->create(['key' => OLD_FREEZER_KEY, 'value' => false]);
    renameMigration()->up();

    renameMigration()->down();

    expect(storedFreezerChoice(OLD_FREEZER_KEY))->toBeFalse()
        ->and(Setting::query()->where('key', NEW_FREEZER_KEY)->exists())->toBeFalse();
});
