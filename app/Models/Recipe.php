<?php

namespace App\Models;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Models\Concerns\Retirable;
use App\Photos\PhotoStore;
use Carbon\CarbonImmutable;
use Database\Factories\RecipeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A recipe in the vault (AppPlan.md, section 1).
 *
 * A retired recipe is still a recipe: the picker stops choosing it, and every
 * night and history row that points at it stays true (MM-15).
 *
 * @property string $name
 * @property CookableBy $cookable_by
 * @property EffortTier $effort_tier
 * @property Healthiness|null $healthiness
 * @property string|null $kid_off_ramp
 * @property array<int, string>|null $cook_steps
 * @property string|null $source
 * @property array<int, string>|null $to_check
 * @property string|null $photo
 * @property string|null $photo_link
 * @property CarbonImmutable|null $retired_at
 *
 * @method static RecipeFactory factory($count = null, $state = [])
 */
class Recipe extends Model
{
    /** @use HasFactory<RecipeFactory> */
    use HasFactory;

    use Retirable;

    protected $fillable = [
        'name',
        'cookable_by',
        'effort_tier',
        'healthiness',
        'kid_off_ramp',
        'cook_steps',
        'source',
        'to_check',
        'photo',
        'photo_link',
    ];

    protected function casts(): array
    {
        return [
            'cookable_by' => CookableBy::class,
            'effort_tier' => EffortTier::class,
            // Null until the household rates it (MM-46).
            'healthiness' => Healthiness::class,
            // How to cook it, a line each; one line is a reminder, null is none (MM-50).
            'cook_steps' => 'array',
            // An instant: when somebody pressed "remove". Stored UTC.
            'retired_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        /*
         * Prep steps and the bulk-ingredient pivot have real foreign keys, so
         * MySQL clears those itself. Ingredients are polymorphic, which cannot
         * carry a foreign key, so nothing in the database cleans them up: without
         * this, deleting a recipe leaves its ingredients behind forever.
         *
         * This is a model event, so it covers $recipe->delete() but not a mass
         * delete like Recipe::query()->delete(), which bypasses events.
         *
         * It returns nothing on purpose (MM-25). `deleting` is a halting event:
         * Eloquent stops at the first listener that returns anything but null,
         * so an arrow function handing back the delete count — 0 included —
         * silently kept every listener registered after this one from running.
         */
        static::deleting(function (self $recipe): void {
            $recipe->ingredients()->delete();
        });
    }

    /**
     * Whether a recipe file left something for the household to look at, so the
     * picker leaves it alone until they have saved it in the editor (MM-29).
     */
    public function isWaitingToBeChecked(): bool
    {
        return $this->to_check !== null;
    }

    /**
     * What the household still has to look at after a recipe file (MM-29):
     * field names, and "amounts" for a guessed amount.
     *
     * Nothing to check is always null, written and read: an empty list is stored
     * as null and a stored "[]" reads as null, so the picker's query (checked())
     * and the page (isWaitingToBeChecked()) can never disagree about it.
     *
     * @return Attribute<array<int, string>|null, array<int, string>|null>
     */
    protected function toCheck(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?array {
                $fields = $value === null ? [] : json_decode($value, true);

                return is_array($fields) && $fields !== [] ? array_values($fields) : null;
            },
            set: fn (?array $fields): ?string => $fields === null || $fields === []
                ? null
                : json_encode(array_values($fields), JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Recipes with nothing left to check: the ones the picker may draw (MM-29).
     *
     * @param  Builder<static>  $query
     */
    public function scopeChecked(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('to_check')
            ->orWhereJsonLength('to_check', 0));
    }

    /**
     * What to buy for it.
     *
     * @return MorphMany<Ingredient, $this>
     */
    public function ingredients(): MorphMany
    {
        return $this->morphMany(Ingredient::class, 'ingredientable');
    }

    /**
     * What has to happen before the night of, in order.
     *
     * @return HasMany<RecipePrepStep, $this>
     */
    public function prepSteps(): HasMany
    {
        return $this->hasMany(RecipePrepStep::class)->orderBy('position');
    }

    /**
     * The bulk packs this recipe can split with another (MM-11).
     *
     * @return BelongsToMany<BulkIngredient, $this>
     */
    public function bulkIngredients(): BelongsToMany
    {
        return $this->belongsToMany(BulkIngredient::class);
    }

    /**
     * Every time we have cooked it.
     *
     * @return HasMany<MealHistoryEntry, $this>
     */
    public function mealHistory(): HasMany
    {
        return $this->hasMany(MealHistoryEntry::class);
    }

    /**
     * @return HasMany<PlanNight, $this>
     */
    public function planNights(): HasMany
    {
        return $this->hasMany(PlanNight::class);
    }

    /**
     * Whether the dish has a photo whose files are on this machine (MM-35). A key
     * whose files are missing (a restore without its photos) counts as none, so a
     * page shows the placeholder rather than a broken picture.
     */
    public function hasPhoto(): bool
    {
        return PhotoStore::exists($this->photo);
    }

    /**
     * The photo's address: `large` for tonight's card, `small` (a square) for the
     * round thumbnails. Null when there is no photo. Relative, so it works on
     * whichever address the page was opened on.
     */
    public function photoUrl(string $size = 'small'): ?string
    {
        if (! in_array($size, PhotoStore::SIZES, true) || ! $this->hasPhoto()) {
            return null;
        }

        return route('photos.show', PhotoStore::fileName((string) $this->photo, $size), absolute: false);
    }
}
