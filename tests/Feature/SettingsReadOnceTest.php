<?php

use App\Settings\HouseholdSettings;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Support\Facades\DB;

/*
 * HouseholdSettings::readingOnce() (MM-14): every setting read in one query for
 * the length of a call, so a page drawn on a timer does not ask once per cook's
 * name. Outside the call, every read is fresh, as before.
 */

beforeEach(fn () => (new HouseholdDefaultsSeeder)->run());

it('reads every setting in one query for the length of the call', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $read = HouseholdSettings::readingOnce(fn () => [
        HouseholdSettings::cookNames(),
        HouseholdSettings::timeZone(),
        HouseholdSettings::shoppingTimes(),
        HouseholdSettings::dinnerTime(),
        HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly(),
    ]);

    expect(DB::getQueryLog())->toHaveCount(1)
        // The same values, decoded the same way, as one read at a time.
        ->and($read)->toBe([
            HouseholdSettings::cookNames(),
            HouseholdSettings::timeZone(),
            HouseholdSettings::shoppingTimes(),
            HouseholdSettings::dinnerTime(),
            HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly(),
        ])
        ->and($read[0]['partner'])->toBe('Milly');
});

it('falls back to the default for a setting with no row', function () {
    DB::table('settings')->where('key', HouseholdSettings::KEY_DINNER_TIME)->delete();

    expect(HouseholdSettings::readingOnce(fn () => HouseholdSettings::dinnerTime()))->toBe('18:00');
});

it('sees a change made inside the call, and reads fresh after it', function () {
    $inside = HouseholdSettings::readingOnce(function () {
        HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, '19:00');

        return HouseholdSettings::dinnerTime();
    });

    expect($inside)->toBe('19:00');

    DB::table('settings')->where('key', HouseholdSettings::KEY_DINNER_TIME)->update(['value' => json_encode('17:45')]);

    expect(HouseholdSettings::dinnerTime())->toBe('17:45');
});

it('lets go of the read when the call throws', function () {
    expect(fn () => HouseholdSettings::readingOnce(fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class);

    DB::table('settings')->where('key', HouseholdSettings::KEY_DINNER_TIME)->update(['value' => json_encode('17:15')]);

    expect(HouseholdSettings::dinnerTime())->toBe('17:15');
});
