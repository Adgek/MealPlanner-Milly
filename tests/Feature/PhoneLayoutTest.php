<?php

use App\Livewire\Plan;
use App\Models\BulkIngredient;
use App\Models\FreezerItem;
use App\Models\KidBackupFood;
use App\Models\KitchenProject;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Livewire\Livewire;

/*
 * Every screen has to work on a phone, one-handed (MM-15, MM-8).
 *
 * The layouts are mobile-first — the base classes are the phone, and `sm:`
 * widens them for the kitchen tablet and a laptop — so what has to hold on a
 * 390px screen is in the markup rather than behind a media query. These assert
 * it where it can rot silently: a control added later without the shared form
 * partials would still render, just too small to hit while holding a child.
 *
 * Two rules, both from MM-4's partials:
 *
 *   - every button is at least 44px tall (`min-h-11`), which is the smallest
 *     comfortable tap target;
 *   - every field is full width and 16px (`w-full`, `text-base`); anything
 *     smaller makes iOS Safari zoom the page when the field takes focus, and
 *     the household then has to pinch back out to reach the save button.
 */

/**
 * Every control on a page, as its opening tag.
 *
 * @return array<int, string>
 */
function controlsOn(string $html): array
{
    preg_match_all('/<(?:input|select|textarea|button)\b[^>]*>/i', $html, $matches);

    return $matches[0];
}

/**
 * The URL of a screen, filling in the editors' route model.
 */
function theScreenAt(string $name): string
{
    return match ($name) {
        'recipes.edit', 'recipes.show' => route($name, Recipe::query()->firstOrFail()),
        'kitchen.projects.edit' => route($name, KitchenProject::query()->firstOrFail()),
        default => route($name),
    };
}

beforeEach(function () {
    // Something in every list, so the rows themselves are rendered too.
    $recipe = Recipe::factory()->withIngredients(2)->withPrepStep()->create();
    $recipe->bulkIngredients()->attach(BulkIngredient::factory()->create());

    $soup = FreezerItem::factory()->portions(3)->create();
    KitchenProject::factory()->producing($soup)->withIngredients(2)->create();
    KidBackupFood::factory()->create();
});

it('gives every button a thumb-sized tap target', function (string $path) {
    $html = $this->get(theScreenAt($path))->assertOk()->getContent();

    $buttons = array_filter(controlsOn($html), fn (string $tag) => str_starts_with(strtolower($tag), '<button'));

    expect($buttons)->not->toBeEmpty();

    foreach ($buttons as $button) {
        expect($button)->toContain('min-h-11');
    }
})->with('edit screens');

it('makes every field full width and big enough not to zoom the page', function (string $path) {
    $html = $this->get(theScreenAt($path))->assertOk()->getContent();

    $fields = array_filter(
        controlsOn($html),
        fn (string $tag) => ! str_starts_with(strtolower($tag), '<button')
            // A checkbox is sized on its own (`size-5`) and sits inside a
            // 44px label, which is the tap target.
            && ! str_contains($tag, 'type="checkbox"')
            // A file input is hidden (`sr-only`) and opened by a 44px button: the
            // recipe photo (MM-35), checked below.
            && ! str_contains($tag, 'type="file"')
            && ! str_contains($tag, 'type="hidden"'),
    );

    // Guarded, like the buttons: a page that stopped rendering its fields would
    // otherwise pass this test by having nothing to check.
    expect($fields)->not->toBeEmpty();

    foreach ($fields as $field) {
        expect($field)->toContain('w-full')->toContain('text-base');
    }
})->with('screens with fields');

it('opens the hidden photo input from a thumb-sized button', function () {
    $html = $this->get(theScreenAt('recipes.edit'))->assertOk()->getContent();

    // The input itself is hidden; the button is what a thumb hits (MM-35).
    expect($html)->toMatch('/<input\s+id="photoUpload"\s+x-ref="photoInput"\s+type="file"[^>]*class="sr-only"/')
        ->and(array_values(array_filter(controlsOn($html), fn (string $tag) => str_contains($tag, '$refs.photoInput.click()'))))
        ->toHaveCount(1)
        ->each->toContain('min-h-11');
});

it('gives everything on the recipe card a thumb-sized tap target, and nothing to fill in', function () {
    // The card is links and folds, no buttons (MM-41), so the screens above don't cover it.
    $recipe = Recipe::query()->firstOrFail();
    $recipe->ingredients()->create(['name' => 'Salt', 'pantry_basic' => true]);
    $recipe->update(['source' => 'https://www.example.com/a', 'to_check' => ['kid_off_ramp'], 'cook_steps' => ['Brown it.', 'Eat it.']]);

    $html = $this->get(theScreenAt('recipes.show'))->assertOk()->getContent();
    $page = substr($html, (int) strpos($html, '<main'));

    preg_match_all('/<(?:a|summary)\b[^>]*>/', $page, $targets);

    // Edit and check it, the cooking steps (MM-50), the two folds, the source, the way back.
    expect($targets[0])->toHaveCount(6)
        ->each->toMatch('/\bmin-h-1[124]\b/')
        ->and(controlsOn($page))->toBeEmpty()
        ->and($html)->not->toContain('sticky bottom-tab-bar');

    // Edit itself is in the app bar.
    preg_match('/<a\b[^>]*\/recipes\/\d+\/edit"[^>]*>/', substr($html, 0, (int) strpos($html, '<main')), $edit);

    expect($edit[0] ?? '')->toContain('min-h-11');
});

it('makes the whole top of a night on the plan the way to its recipe', function () {
    preg_match('/<a\b[^>]*href="[^"]*\/recipes\/\d+\?plan=[^"]*"[^>]*>/', theFirstNightCardOn(thePlanPage(withANightOpen: false)), $link);

    expect($link[0] ?? '')->toContain('min-h-11')->toContain('wire:navigate');
});

it('keeps a checkbox’s label as the tap target', function () {
    $html = $this->get(theScreenAt('recipes.edit'))->assertOk()->getContent();

    expect($html)->toContain('class="flex min-h-11 items-center gap-3"');
});

it('keeps an ingredient\'s bulk mark and its fridge life thumb-sized', function () {
    // The mark and the fridge-life box only render on a row named like one of
    // the recipe's packs, which the generic screens above do not have (MM-28).
    $recipe = Recipe::factory()->create();
    $recipe->ingredients()->create(['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'pantry_basic' => false]);
    $recipe->bulkIngredients()->attach(BulkIngredient::factory()->create(['name' => 'Ground beef']));

    $html = $this->get(route('recipes.edit', $recipe))->assertOk()->getContent();
    $controls = controlsOn($html);

    $mark = array_values(array_filter($controls, fn (string $tag) => str_contains($tag, 'ingredients.0.bulk_pack')));
    $fridgeLife = array_values(array_filter($controls, fn (string $tag) => str_contains($tag, 'ingredients.0.fridge_life_days')));

    expect($mark)->toHaveCount(1)
        ->and($mark[0])->toContain('checked')
        ->and($fridgeLife)->toHaveCount(1)
        ->and($fridgeLife[0])->toContain('w-full')->toContain('text-base')->toContain('min-h-11')
        // The box's label wraps it, so the whole line is the tap target.
        ->and($html)->toContain('<label for="ingredients-0-bulk_pack" class="flex min-h-11 items-center gap-3">');
});

it('keeps the save button reachable from anywhere in a long form', function (string $path) {
    // Sticky at the bottom on a phone, so a long recipe never has to be
    // scrolled to the end to be saved: just above the tab bar (MM-34), which
    // would otherwise cover it.
    $html = $this->get(theScreenAt($path))->assertOk()->getContent();

    expect($html)->toContain('sticky bottom-tab-bar');
})->with([
    'recipes.new',
    'recipes.bulk-ingredients',
    'kitchen',
    'kitchen.projects.new',
    'kid-foods',
    'settings',
]);

it('keeps the walk round the store thumb-sized, rows and suggestions alike', function () {
    // The rows only render once a walk is written down, and the "Add" buttons
    // only while a section in use is left off it, so neither is on the page
    // the generic screen tests above open (MM-22).
    HouseholdSettings::set(HouseholdSettings::KEY_STORE_SECTION_ORDER, ['Produce', 'Meat']);

    $html = $this->get(route('settings'))->assertOk()->getContent();
    $controls = controlsOn($html);

    $walkFields = array_filter($controls, fn (string $tag) => str_contains($tag, 'storeSectionOrder.'));
    $walkButtons = array_filter(
        $controls,
        fn (string $tag) => str_starts_with(strtolower($tag), '<button')
            && (str_contains($tag, 'StoreSection') || str_contains($tag, 'UnplacedSection')),
    );

    // Two rows of a field and Up/Down/Remove, the "Add" for each section left
    // off, "Add them all" and "Add a section by name".
    expect($walkFields)->toHaveCount(2)
        ->and(count($walkButtons))->toBeGreaterThanOrEqual(8);

    foreach ($walkFields as $field) {
        expect($field)->toContain('w-full')->toContain('text-base');
    }

    foreach ($walkButtons as $button) {
        expect($button)->toContain('min-h-11');
    }
});

/*
|--------------------------------------------------------------------------
| The phone shell (MM-34)
|--------------------------------------------------------------------------
|
| On a phone the pages are a tab bar along the bottom, not a row of links
| that wraps onto two lines: five tabs, each an icon and a name, every one a
| thumb-sized target. The Dashboard is the kitchen tablet's page, so it is a
| link on a wide screen only.
|
*/

/**
 * The main navigation on a page, as HTML.
 */
function theMainNavOn(string $html): string
{
    preg_match('/<nav\s[^>]*aria-label="Main"[\s\S]*?<\/nav>/', $html, $matches);

    return $matches[0] ?? '';
}

it('puts the pages in a tab bar along the bottom of a phone', function (string $path) {
    $nav = theMainNavOn($this->get($path)->assertOk()->getContent());

    preg_match('/<nav\s[^>]*>/', $nav, $opening);

    // Fixed to the bottom on a phone, back in the app bar from `sm`.
    expect($opening[0])->toContain('fixed')->toContain('bottom-0')->toContain('grid-cols-5')->toContain('sm:static');

    preg_match_all('/<a\s[^>]*>/', $nav, $links);

    expect($links[0])->toHaveCount(6);

    foreach ($links[0] as $link) {
        expect($link)->toContain('min-h-11');
    }

    foreach (['calendar-week', 'book-open-variant', 'fridge-outline', 'human-child', 'cog-outline'] as $icon) {
        expect($nav)->toContain('mdi-'.$icon);
    }
})->with(['/plan', '/recipes', '/settings']);

it('keeps the dashboard out of the phone’s tab bar', function () {
    $nav = theMainNavOn($this->get('/plan')->getContent());

    preg_match('/<a\s[^>]*href="[^"]*\/dashboard"[^>]*>/', $nav, $dashboard);

    expect($dashboard[0])->toContain('hidden sm:flex')->not->toContain('wire:navigate');
});

it('makes the logo in the app bar a thumb-sized way home', function () {
    preg_match('/<header[\s\S]*?<a\b[\s\S]*?class="([^"]*)"/', $this->get('/recipes')->getContent(), $logo);

    expect($logo[1] ?? '')->toContain('min-h-11');
});

it('leaves room under every page for the tab bar', function () {
    expect($this->get('/kid-foods')->getContent())->toContain('pb-tab-bar sm:pb-0');
});

it('says the page’s own title in the app bar', function () {
    // The heading's title, not the #[Title]: an editor says what it is editing.
    $html = $this->get(route('recipes.edit', Recipe::query()->firstOrFail()))->getContent();

    preg_match('/<p[^>]*truncate text-2xl[^>]*>\s*([^<]+?)\s*<\/p>/', $html, $title);

    expect(html_entity_decode($title[1] ?? '', ENT_QUOTES))->toBe('Edit '.Recipe::query()->firstOrFail()->name);
});

/*
|--------------------------------------------------------------------------
| The plan page (MM-8)
|--------------------------------------------------------------------------
|
| The page the household holds at the fridge, which is the one that has to
| work one-handed most. It needs a window planned and a night's controls open
| before all of its controls are on screen, so these render it through
| Livewire rather than with a GET.
|
| None of this is a substitute for looking at it on a real phone: the viewport
| cannot be resized from here. It pins the rules that can rot silently.
|
*/

/**
 * The plan page with a window planned and one night's controls open.
 */
function thePlanPage(bool $withANightOpen = true): string
{
    theWeekIs();

    $plan = aPlannedWindowOf(Recipe::query()->firstOrFail());
    $page = Livewire::test(Plan::class);

    return $withANightOpen
        ? $page->call('change', $plan->refresh()->nights[0]->id)->html()
        : $page->html();
}

it('gives every control on the plan page a thumb-sized tap target', function () {
    $buttons = array_filter(
        controlsOn(thePlanPage()),
        fn (string $tag) => str_starts_with(strtolower($tag), '<button'),
    );

    expect($buttons)->not->toBeEmpty();

    // 44px, or 48px for a night's own row of buttons (MM-37).
    foreach ($buttons as $button) {
        expect($button)->toMatch('/\bmin-h-1[12]\b/');
    }
});

it('makes every field on the plan page full width and big enough not to zoom', function () {
    $fields = array_filter(
        controlsOn(thePlanPage()),
        fn (string $tag) => ! str_starts_with(strtolower($tag), '<button')
            && ! str_contains($tag, 'type="checkbox"')
            // A file input is hidden (`sr-only`) and opened by a 44px button: the
            // recipe photo (MM-35), checked below.
            && ! str_contains($tag, 'type="file"')
            && ! str_contains($tag, 'type="hidden"'),
    );

    expect($fields)->not->toBeEmpty();

    foreach ($fields as $field) {
        expect($field)->toContain('w-full')->toContain('text-base');
    }
});

it('makes the whole line the tap target for a grocery checkbox', function () {
    // At the fridge, one-handed: the box itself is 28px, and the row around it
    // is the 56px target (MM-37).
    $html = thePlanPage();

    $checkboxes = array_filter(
        controlsOn($html),
        fn (string $tag) => str_contains($tag, 'type="checkbox"'),
    );

    preg_match_all('/<label[^>]*min-h-14[^>]*>\s*<input[^>]*type="checkbox"/', $html, $wrapped);

    expect($checkboxes)->not->toBeEmpty()
        ->and(count($wrapped[0]))->toBe(count($checkboxes));
});

/**
 * The first night's card, which is where the per-night controls are.
 */
function theFirstNightCardOn(string $html): string
{
    preg_match('/<article[^>]*wire:key="night-[0-9]+"[\s\S]*?<\/article>/', $html, $matches);

    return $matches[0] ?? '';
}

it('gives a night one row of three labelled buttons, with the re-roll at the far end', function () {
    // MM-37, the household's choice in MM-30: Lock · Change · Re-roll side by side,
    // each a 48px cell of a three-column row, rather than three stacked pills.
    // Re-roll is the one control that changes what is for dinner with no undo, so
    // it is last, as far from Lock as the row allows.
    $card = theFirstNightCardOn(thePlanPage(withANightOpen: false));

    preg_match('/<div[^>]*data-testid="night-actions"[\s\S]*?<\/div>/', $card, $row);
    preg_match_all('/<button\b[^>]*>/', $row[0] ?? '', $buttons);

    expect($row[0] ?? '')->toContain('grid-cols-3')
        ->and($buttons[0])->toHaveCount(3)
        ->and(strpos($row[0], 'Re-roll'))
        ->toBeGreaterThan(strpos($row[0], 'Change'))
        ->toBeGreaterThan(strpos($row[0], 'Lock'));

    foreach ($buttons[0] as $button) {
        expect($button)->toContain('min-h-12');
    }

    foreach (['mdi-lock-open-variant-outline', 'mdi-swap-horizontal', 'mdi-dice-5-outline'] as $icon) {
        expect($row[0])->toContain($icon);
    }
});

it('greys out the re-roll on a locked night instead of offering it', function () {
    theWeekIs();

    $plan = aPlannedWindowOf(Recipe::query()->firstOrFail());
    $night = $plan->refresh()->nights[0];
    (new MealPlanner)->lockNight($night);

    $card = theFirstNightCardOn(Livewire::test(Plan::class)->html());

    // The button whose words are Re-roll, without running on into the next one.
    preg_match('/<button\b([^>]*)>(?:(?!<\/button>)[\s\S])*?Re-roll/', $card, $reroll);

    expect($reroll[1] ?? '')->toContain('disabled')->not->toContain('wire:click')
        ->and($card)->toContain('unlock('.$night->id.')')->toContain('Locked');
});

it('keeps the list a thumb away from anywhere on the plan page', function () {
    // There is no save button here — every change is applied as it is made — so
    // what the sticky bar carries is the way back to the list, and how much of it
    // is crossed off.
    expect(thePlanPage(withANightOpen: false))
        ->toContain('sticky bottom-tab-bar')
        ->toContain('href="#grocery-list"')
        ->toContain('crossed off');
});

dataset('edit screens', [
    'the vault' => ['recipes'],
    'a recipe' => ['recipes.edit'],
    'a new recipe' => ['recipes.new'],
    'the bulk packs' => ['recipes.bulk-ingredients'],
    'the kitchen' => ['kitchen'],
    'a project' => ['kitchen.projects.edit'],
    'a new project' => ['kitchen.projects.new'],
    'the kid foods' => ['kid-foods'],
    'the settings' => ['settings'],
]);

// Every screen above except the vault, which is a list of recipes with no
// fields of its own.
dataset('screens with fields', [
    'a recipe' => ['recipes.edit'],
    'a new recipe' => ['recipes.new'],
    'the bulk packs' => ['recipes.bulk-ingredients'],
    'the kitchen' => ['kitchen'],
    'a project' => ['kitchen.projects.edit'],
    'a new project' => ['kitchen.projects.new'],
    'the kid foods' => ['kid-foods'],
    'the settings' => ['settings'],
]);
