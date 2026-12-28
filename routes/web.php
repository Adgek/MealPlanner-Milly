<?php

use App\Http\Controllers\PhotoFiles;
use App\Http\Controllers\RecipeFileDownloads;
use App\Livewire\BulkIngredients;
use App\Livewire\KidFoods;
use App\Livewire\Kitchen;
use App\Livewire\KitchenDashboard;
use App\Livewire\Plan;
use App\Livewire\ProjectEditor;
use App\Livewire\RecipeCard;
use App\Livewire\RecipeEditor;
use App\Livewire\RecipeFileFormatPage;
use App\Livewire\Recipes;
use App\Livewire\Settings;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| There is no authentication: MM-1 chose no login because the app is only
| reachable on the home network. Do not expose these routes to the internet.
|
| Livewire components are routed directly, which renders them as full pages
| inside resources/views/layouts/app.blade.php.
|
| Pages that appear in the navigation are listed in
| resources/views/components/navigation.blade.php. The editor routes below are
| reached from their list page rather than the nav, so the nav stays short
| enough to read on a phone.
|
*/

Route::redirect('/', '/plan')->name('home');

Route::get('/plan', Plan::class)->name('plan');

/*
 * The vault, the stash and the lists the household edits (MM-15). Everything
 * the import in MM-5 can load can also be changed here.
 */
Route::get('/recipes', Recipes::class)->name('recipes');
Route::get('/recipes/new', RecipeEditor::class)->name('recipes.new');
Route::get('/recipes/bulk-ingredients', BulkIngredients::class)->name('recipes.bulk-ingredients');
Route::get('/recipes/{recipe}/edit', RecipeEditor::class)->name('recipes.edit');

/*
 * One recipe to read (MM-41). Numbers only, so a fixed page under /recipes always
 * wins, wherever in this file it is declared.
 */
Route::get('/recipes/{recipe}', RecipeCard::class)->whereNumber('recipe')->name('recipes.show');

/*
 * The recipe file format (MM-29): the spec, and the schema and examples the
 * household's recipe agent is given. Uploading is on /recipes itself.
 */
Route::get('/recipes/file-format', RecipeFileFormatPage::class)->name('recipes.file-format');
Route::get('/recipes/file-format/{file}', RecipeFileDownloads::class)
    ->whereIn('file', array_keys(RecipeFileDownloads::FILES))
    ->name('recipes.file-format.download');

/*
 * The recipe photos (MM-35), from the machine at home: `<key>-large.jpg` for
 * tonight's card, `<key>-small.jpg` for the round thumbnails.
 */
Route::get('/photos/{file}', PhotoFiles::class)
    ->where('file', '[0-9A-HJKMNP-TV-Z]{26}-(large|small)\.jpg')
    // A picture needs no session: without this every one would write a session row.
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('photos.show');

Route::get('/kitchen', Kitchen::class)->name('kitchen');
Route::get('/kitchen/projects/new', ProjectEditor::class)->name('kitchen.projects.new');
Route::get('/kitchen/projects/{project}/edit', ProjectEditor::class)->name('kitchen.projects.edit');

Route::get('/kid-foods', KidFoods::class)->name('kid-foods');

Route::get('/settings', Settings::class)->name('settings');

/*
 * The kitchen dashboard (MM-14): the tablet by the fridge keeps this one URL open,
 * full screen, with nothing to tap. Not under /kitchen, which is the projects and
 * stash editor, and named `dashboard` so the Kitchen tab's `kitchen*` match does
 * not light up for it.
 */
Route::get('/dashboard', KitchenDashboard::class)->name('dashboard');
