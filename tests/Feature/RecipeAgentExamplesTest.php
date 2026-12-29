<?php

use App\Livewire\RecipeUpload;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use Database\Seeders\ExampleDataSeeder;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
 * The recipe agent's samples (MM-32), uploaded on /recipes one after another,
 * as the household would: into the seeded vault, through the upload's own
 * component. The unit contract (RecipeAgentContractTest) proves each file
 * reads; this proves the whole set lands — every one saved, each opening in
 * the editor with the household's fields marked, and the only pack the agent
 * tags being one the vault already has.
 */

it('saves every sample the agent wrote, each waiting for the household', function () {
    $this->seed([HouseholdDefaultsSeeder::class, ExampleDataSeeder::class]);
    $packs = BulkIngredient::query()->count();

    $files = glob(base_path('tools/recipe-agent/examples/*.json')) ?: [];
    expect($files)->not->toBeEmpty();

    foreach ($files as $path) {
        $file = json_decode((string) file_get_contents($path), true);

        $component = Livewire::test(RecipeUpload::class)
            ->set('file', UploadedFile::fake()->createWithContent(basename($path), (string) file_get_contents($path)))
            ->call('uploadRecipe')
            ->assertHasNoErrors()
            ->assertSet('problems', [])
            ->assertSet('pending', null);

        $recipe = Recipe::query()->where('name', $file['name'])->firstOrFail();
        $component->assertRedirect(route('recipes.edit', $recipe));

        expect($recipe->to_check)->toContain('cookable_by', 'kid_off_ramp')
            ->and($recipe->source)->toBe($file['source'])
            ->and($recipe->cook_steps)->toBe($file['cook_steps'])
            // The rating arrives with it, and is not one more thing to check (MM-47).
            ->and($recipe->healthiness?->value)->toBe($file['healthiness'])
            ->and($recipe->to_check)->not->toContain('healthiness')
            ->and($recipe->ingredients()->count())->toBe(count($file['ingredients']))
            ->and($recipe->bulkIngredients->pluck('name')->all())->toBe(array_values(array_merge(
                array_column(array_filter($file['ingredients'], fn (array $row): bool => ($row['bulk_pack'] ?? false) === true), 'name'),
                $file['bulk_packs'],
            )));
    }

    // The agent only tags packs the household keeps, so none was started.
    expect(BulkIngredient::query()->count())->toBe($packs);
});
