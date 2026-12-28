<?php

use App\Livewire\RecipeEditor;
use App\Livewire\RecipeUpload;
use App\Models\Recipe;
use App\Photos\PhotoImage;
use App\Photos\PhotoStore;
use App\Vault\Retirement;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A photo of the dish on the recipe's edit page (MM-35): uploaded from a phone, or
 * a link downloaded once on save; replaced and removed; refused in a sentence when
 * it can't be used. The pictures are drawn in the test (aPhoto()), the photo disk
 * is a fake folder, and every link is faked: nothing leaves the machine.
 */

const BULGOGI_PICTURE = 'https://recipes.example.com/images/bulgogi.jpg';
const BULGOGI_PAGE = 'https://recipes.example.com/korean/beef-bulgogi';

beforeEach(function () {
    Storage::fake(PhotoStore::DISK);
    $this->recipe = Recipe::factory()->hasIngredients(1)->create(['name' => 'Beef Bulgogi']);
});

/**
 * @return array<int, string> the photo disk's files, sorted
 */
function photoFiles(): array
{
    $files = Storage::disk(PhotoStore::DISK)->files();
    sort($files);

    return $files;
}

function aPhotoUpload(string $bytes, string $name = 'IMG_2041.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes);
}

/**
 * A recipe that already has a photo, as an upload would have left it.
 */
function aRecipeWithAPhoto(string $name = 'White Boy Tacos'): Recipe
{
    $key = PhotoStore::put(PhotoImage::resize(aPhoto(1000, 800)));

    return Recipe::factory()->hasIngredients(1)->create(['name' => $name, 'photo' => $key]);
}

it('saves a photo uploaded from a phone, at the two sizes the design uses', function () {
    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoUpload', aPhotoUpload(aPhoto(4032, 3024)))
        ->assertHasNoErrors()
        ->assertSee('New photo picked.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('recipes.show', $this->recipe));

    $recipe = $this->recipe->fresh();
    $disk = Storage::disk(PhotoStore::DISK);

    expect($recipe->photo)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($recipe->photo_link)->toBeNull()
        ->and(photoFiles())->toBe(["{$recipe->photo}-large.jpg", "{$recipe->photo}-small.jpg"])
        ->and(getimagesizefromstring($disk->get("{$recipe->photo}-large.jpg")))->toMatchArray([0 => 1600, 1 => 1200])
        ->and(getimagesizefromstring($disk->get("{$recipe->photo}-small.jpg")))->toMatchArray([0 => 320, 1 => 320])
        ->and(session('status'))->toBe('Beef Bulgogi is saved, with its photo.');
});

it('gives a new recipe its photo in the same save', function () {
    Livewire::test(RecipeEditor::class)
        ->set([
            'name' => 'Sheet-pan gnocchi',
            'ingredients' => [['name' => 'Gnocchi', 'quantity' => '1', 'unit' => 'lb', 'store_section' => 'Pasta', 'pantry_basic' => false]],
        ])
        ->set('photoUpload', aPhotoUpload(aPhoto(900, 1200, 'png'), 'gnocchi.png'))
        ->call('save')
        ->assertHasNoErrors();

    expect(Recipe::query()->where('name', 'Sheet-pan gnocchi')->sole()->hasPhoto())->toBeTrue();
});

it('downloads a linked picture once, on save, and keeps it here', function () {
    Http::fake([BULGOGI_PICTURE => Http::response(aPhoto(1200, 900), 200, ['Content-Type' => 'image/jpeg'])]);

    $editor = Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoLink', BULGOGI_PICTURE)
        ->assertSee('is downloaded when you save the recipe');

    // Nothing is fetched while the link is only typed.
    Http::assertNothingSent();

    $editor->call('save')->assertHasNoErrors();

    $recipe = $this->recipe->fresh();

    Http::assertSentCount(1);
    expect($recipe->photo_link)->toBe(BULGOGI_PICTURE)
        ->and($recipe->hasPhoto())->toBeTrue()
        ->and(photoFiles())->toHaveCount(2);
});

it('finds the picture on a recipe page when the link is the page', function () {
    Http::fake([
        BULGOGI_PAGE => Http::response(
            '<!doctype html><html><head><meta property="og:image" content="/images/bulgogi.jpg"></head><body>Recipe</body></html>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8'],
        ),
        BULGOGI_PICTURE => Http::response(aPhoto(1200, 900, 'webp'), 200, ['Content-Type' => 'image/webp']),
    ]);

    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoLink', BULGOGI_PAGE)
        ->call('save')
        ->assertHasNoErrors();

    Http::assertSent(fn (Request $request) => $request->url() === BULGOGI_PICTURE);
    expect($this->recipe->fresh())
        ->photo_link->toBe(BULGOGI_PAGE)
        ->hasPhoto()->toBeTrue();
});

it('keeps the photo when the site it came from goes away', function () {
    Http::fake([BULGOGI_PICTURE => Http::sequence()
        ->push(aPhoto(1200, 900), 200, ['Content-Type' => 'image/jpeg'])
        ->whenEmpty(Http::response('Not Found', 404))]);

    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoLink', BULGOGI_PICTURE)
        ->call('save')
        ->assertHasNoErrors();

    $recipe = $this->recipe->fresh();

    // The site is gone now. The photo is served from this machine regardless,
    $this->get($recipe->photoUrl('large'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get($recipe->photoUrl('small'))->assertOk();

    // the editor shows it, and saving the recipe again asks the site for nothing.
    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSeeText('Downloaded from '.BULGOGI_PICTURE)
        ->assertSee($recipe->photoUrl('large'))
        ->call('save')
        ->assertHasNoErrors();

    Http::assertSentCount(1);
    expect($recipe->fresh()->photo)->toBe($recipe->photo);
});

it('replaces a photo, and the old files go', function () {
    $recipe = aRecipeWithAPhoto();
    $old = $recipe->photo;

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSee('Remove the photo')
        ->set('photoUpload', aPhotoUpload(aPhoto(800, 800)))
        ->call('save')
        ->assertHasNoErrors();

    $new = $recipe->fresh()->photo;

    expect($new)->not->toBe($old)
        ->and(photoFiles())->toBe(["{$new}-large.jpg", "{$new}-small.jpg"]);
});

it('removes a photo on save, back to the placeholder', function () {
    $recipe = aRecipeWithAPhoto();

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->call('removePhoto')
        ->assertSee('The photo comes off')
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh())
        ->photo->toBeNull()
        ->photo_link->toBeNull()
        ->and(photoFiles())->toBe([])
        ->and(session('status'))->toBe('White Boy Tacos is saved, without a photo.');

    $this->get(route('recipes.edit', $recipe))->assertOk()->assertSee('No photo yet');
});

it('keeps the photo as it was when the household changes its mind', function () {
    $recipe = aRecipeWithAPhoto();
    $key = $recipe->photo;

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->call('removePhoto')
        ->call('keepPhoto')
        ->set('photoUpload', aPhotoUpload(aPhoto()))
        ->call('keepPhoto')
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->photo)->toBe($key)
        ->and(photoFiles())->toBe(["{$key}-large.jpg", "{$key}-small.jpg"]);
});

it('lets the last choice win between a picked photo and a link', function () {
    Http::fake([BULGOGI_PICTURE => Http::response(aPhoto(), 200, ['Content-Type' => 'image/jpeg'])]);

    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoUpload', aPhotoUpload(aPhoto()))
        ->set('photoLink', BULGOGI_PICTURE)
        ->assertSet('photoUpload', null)
        ->call('save');

    expect($this->recipe->fresh()->photo_link)->toBe(BULGOGI_PICTURE);
});

it('refuses a picked file it cannot use as soon as it is picked, in a sentence', function (Closure $bytes, string $name, string $says) {
    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoUpload', aPhotoUpload($bytes(), $name))
        ->assertSee($says)
        ->assertSet('photoUpload', null)
        // Said in the photo section: nothing was saved or refused yet.
        ->assertDontSee('Nothing was saved')
        ->call('save');

    expect($this->recipe->fresh()->photo)->toBeNull()
        ->and(photoFiles())->toBe([]);
})->with([
    'a HEIC photo' => [fn () => str_pad("\0\0\0\x18ftypheic", 2048, "\0"), 'IMG_2041.HEIC', 'That is a HEIC photo, which Milly cannot read.'],
    'a PDF' => [fn () => '%PDF-1.7 a menu', 'menu.pdf', 'That is a PDF, not a picture.'],
    'a thumbnail-sized picture' => [fn () => aPhoto(120, 90), 'tiny.jpg', 'That picture is only 120 × 90 pixels'],
]);

it('refuses a photo over 20 MB with a sentence, not Livewire\'s kilobytes', function () {
    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('photoUpload', UploadedFile::fake()->create('huge.jpg', 21 * 1024, 'image/jpeg'))
        ->assertSet('photoUpload', null)
        ->assertSee('That photo did not upload. Milly takes photos up to 20 MB')
        ->assertDontSee('kilobytes');
});

it('refuses a link it cannot use, saves nothing at all, and says what to do', function (Closure $answers, string $link, string $says) {
    Http::fake($answers());

    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('kidOffRamp', 'Changed, but not saved')
        ->set('photoLink', $link)
        ->call('save')
        ->assertHasErrors('photoLink')
        ->assertSee($says)
        ->assertNoRedirect();

    expect($this->recipe->fresh())
        ->photo->toBeNull()
        ->kid_off_ramp->not->toBe('Changed, but not saved')
        ->and(photoFiles())->toBe([]);
})->with([
    'a page with no picture' => [
        fn () => [BULGOGI_PAGE => Http::response('<html><head><title>Bulgogi</title></head></html>', 200, ['Content-Type' => 'text/html'])],
        BULGOGI_PAGE,
        'That page names no picture Milly can find.',
    ],
    'a link that has gone' => [
        fn () => [BULGOGI_PICTURE => Http::response('Not Found', 404)],
        BULGOGI_PICTURE,
        'That link answered “404 Not Found” instead of a picture.',
    ],
    'a site that turns away anything but a browser' => [
        fn () => [BULGOGI_PAGE => Http::response('Payment Required', 402)],
        BULGOGI_PAGE,
        'That site turned Milly away (“402”), as some recipe sites do.',
    ],
    'a site that does not answer' => [
        fn () => [BULGOGI_PICTURE => Http::failedConnection()],
        BULGOGI_PICTURE,
        'That link did not answer',
    ],
    'something that is not a picture' => [
        fn () => [BULGOGI_PICTURE => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf'])],
        BULGOGI_PICTURE,
        'That is a PDF, not a picture.',
    ],
    'a picture over the limit' => [
        fn () => [BULGOGI_PICTURE => Http::response(str_repeat('x', 21 * 1024 * 1024), 200, ['Content-Type' => 'image/jpeg'])],
        BULGOGI_PICTURE,
        'Milly takes up to 20 MB',
    ],
    'not a web address' => [
        fn () => [],
        'www.example.com/bulgogi.jpg',
        'That is not a web address. Paste one that starts with https://.',
    ],
]);

it('downloads nothing while something else on the form is wrong', function () {
    Http::fake([BULGOGI_PICTURE => Http::response(aPhoto(), 200, ['Content-Type' => 'image/jpeg'])]);

    Livewire::test(RecipeEditor::class, ['recipe' => $this->recipe])
        ->set('name', '')
        ->set('photoLink', BULGOGI_PICTURE)
        ->call('save')
        ->assertHasErrors('name');

    Http::assertNothingSent();
    expect(photoFiles())->toBe([]);
});

it('shows the saved photo in the editor, and the placeholder when there is none', function () {
    $recipe = aRecipeWithAPhoto();

    $this->get(route('recipes.edit', $recipe))
        ->assertOk()
        ->assertSee('/photos/'.$recipe->photo.'-large.jpg')
        ->assertSee('/photos/'.$recipe->photo.'-small.jpg')
        ->assertSee('Uploaded from a phone or computer.');

    $this->get(route('recipes.edit', $this->recipe))
        ->assertOk()
        ->assertSee('Beef Bulgogi: no photo yet')
        ->assertSee('Take or choose a photo');
});

it('treats a photo whose files are missing as no photo, rather than a broken picture', function () {
    $recipe = aRecipeWithAPhoto();
    PhotoStore::delete($recipe->photo);

    expect($recipe->hasPhoto())->toBeFalse()
        ->and($recipe->photoUrl())->toBeNull();

    $this->get(route('recipes.edit', $recipe))->assertSee('No photo yet');
});

it('serves only photo files, for good, and nothing else from the disk', function () {
    $recipe = aRecipeWithAPhoto();
    Storage::disk(PhotoStore::DISK)->put('notes.txt', 'not a photo');

    $this->get($recipe->photoUrl('small'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    $this->get('/photos/notes.txt')->assertNotFound();
    $this->get('/photos/..%2F..%2F.env')->assertNotFound();
    $this->get('/photos/01ARZ3NDEKTSV4RRFFQ69G5FAV-large.jpg')->assertNotFound();
});

it('keeps the photo when a recipe file replaces the recipe', function () {
    $recipe = aRecipeWithAPhoto('Chicken Fajitas');
    $key = $recipe->photo;

    Livewire::test(RecipeUpload::class)
        ->set('file', UploadedFile::fake()->createWithContent('recipe.json', (string) file_get_contents(base_path('docs/examples/recipe.json'))))
        ->call('uploadRecipe')
        ->call('replace')
        ->assertRedirect(route('recipes'));

    expect($recipe->fresh()->photo)->toBe($key)
        ->and(PhotoStore::exists($key))->toBeTrue();
});

it('deletes the photo with a recipe deleted for good', function () {
    $recipe = aRecipeWithAPhoto();
    $key = $recipe->photo;

    expect((new Retirement)->deleteForGood($recipe))->toBeTrue()
        ->and(PhotoStore::exists($key))->toBeFalse()
        ->and(photoFiles())->toBe([]);
});

it('serves no link, even one named like a photo', function () {
    $recipe = aRecipeWithAPhoto();
    $disk = Storage::disk(PhotoStore::DISK);
    $link = '01ARZ3NDEKTSV4RRFFQ69G5FAV-large.jpg';
    symlink(base_path('composer.json'), $disk->path($link));

    $this->get('/photos/'.$link)->assertNotFound();
    $this->get($recipe->photoUrl('large'))->assertOk();
});
