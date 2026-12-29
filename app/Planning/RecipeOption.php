<?php

namespace App\Planning;

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One recipe from the vault, as the picker sees it.
 */
final class RecipeOption implements MealOption
{
    public readonly ?CarbonImmutable $lastCookedOn;

    /**
     * @param  array<int, BulkPack>  $bulkPacks  the packs it can split with another
     *                                           dinner (MM-11)
     * @param  Healthiness|null  $healthiness  null when nobody has rated it (MM-46)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly CookableBy $cookableBy,
        public readonly EffortTier $effortTier,
        ?DateTimeInterface $lastCookedOn = null,
        public readonly array $bulkPacks = [],
        public readonly ?Healthiness $healthiness = null,
    ) {
        $this->lastCookedOn = $lastCookedOn === null ? null : CalendarDate::of($lastCookedOn);
    }

    /**
     * The recipe as the picker sees it.
     *
     * Its bulk packs come with it only when the `bulkIngredients` relation is
     * already loaded (MealPool::fromVault() and the planner's window reads load
     * it), so asking "does this still fit the night" never costs a query for packs
     * it does not need. Pass the setting's fridge life in when building many.
     */
    public static function fromModel(Recipe $recipe, ?DateTimeInterface $lastCookedOn = null, ?int $defaultFridgeLifeDays = null): self
    {
        return new self(
            id: $recipe->id,
            name: $recipe->name,
            cookableBy: $recipe->cookable_by,
            effortTier: $recipe->effort_tier,
            lastCookedOn: $lastCookedOn,
            bulkPacks: $recipe->relationLoaded('bulkIngredients')
                ? $recipe->bulkIngredients
                    ->sortBy('id')
                    ->map(fn (BulkIngredient $pack) => BulkPack::fromModel($pack, $defaultFridgeLifeDays))
                    ->values()
                    ->all()
                : [],
            healthiness: $recipe->healthiness,
        );
    }

    public function key(): string
    {
        return 'recipe:'.$this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The last time it was cooked. Meal history only holds nights that have already
     * gone by, and nothing still open for a re-roll is before today, so the stored
     * date is always before any night the picker draws for: the night is not
     * consulted.
     */
    public function lastCookedBefore(CarbonImmutable $night): ?CarbonImmutable
    {
        return $this->lastCookedOn;
    }

    public function lastCookedOn(): ?CarbonImmutable
    {
        return $this->lastCookedOn;
    }

    /**
     * Does it count towards unhealthy dinners in a row (MM-48)? A recipe nobody has
     * rated counts as medium, so it doesn't.
     */
    public function isUnhealthy(): bool
    {
        return $this->healthiness === Healthiness::Unhealthy;
    }

    /**
     * Would whoever is cooking this night make it?
     *
     * My nights take recipes tagged me or both, my partner's take partner or
     * both, and on a night we cook together any recipe can be used (AppPlan.md,
     * "Who is cooking that night"). Nobody nights never get here: they get no
     * recipe at all.
     */
    public function cookableOn(CookAssignment $cook): bool
    {
        return match ($cook) {
            CookAssignment::Me => $this->cookableBy !== CookableBy::Partner,
            CookAssignment::Partner => $this->cookableBy !== CookableBy::Me,
            CookAssignment::Together => true,
            CookAssignment::Nobody => false,
        };
    }

    /**
     * Does it fit the time there is?
     *
     * "Fits" is at most, not exactly: a 15-minute meal is fine on a night with an
     * hour. The other direction is what the rule is for — a 60-minute project
     * cannot be squeezed into a chaos night.
     */
    public function fitsIn(EffortTier $timeAvailable): bool
    {
        return $this->effortTier->minutes() <= $timeAvailable->minutes();
    }
}
