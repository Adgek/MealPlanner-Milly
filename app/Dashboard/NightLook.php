<?php

namespace App\Dashboard;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\View\Meaning;

/**
 * How one night looks on the kitchen dashboard (MM-36), beside the words its
 * NightCard says: the picture in the dish's place, the cook's colour, and the
 * time's icon.
 *
 * Kept apart from NightCard, which `/plan` and the Slack post share and which is
 * words only. A plain value, built from the row's own facts, so the rules are
 * unit-tested with no database (tests/Unit/Dashboard):
 *
 *   - **a recipe shows its photo** (MM-35), or with none, the dinner icon in its place
 *     (`x-recipe-photo` draws both);
 *   - **a freezer meal** shows the freezer: thaw cyan with the snowflake, as the stash
 *     is everywhere (no photos for stash meals yet, docs/design.md "Photos");
 *   - **a night off** a quiet grey plate, **"Nothing fits"** warn red with the alert,
 *     and a night not planned yet a grey blank calendar;
 *   - **the cook is their role's colour** (Meaning::forCook), whatever Settings calls them;
 *   - **the time** is the timer, the bolt for 15-min chaos, and in dinner's colour for
 *     a 60-min+ project (docs/design.md, "Icons").
 */
final class NightLook
{
    public function __construct(
        /** The meaning in the dish's place when there is no photo. */
        public readonly Meaning $tone,
        public readonly string $icon,
        /** Is the dish a recipe, which `x-recipe-photo` draws, photo or not? */
        public readonly bool $isRecipe,
        /** The recipe's photo for tonight's card, null when it has none. */
        public readonly ?string $photo = null,
        /** The recipe's photo for a circle, null when it has none. */
        public readonly ?string $thumbnail = null,
        public readonly Meaning $cook = Meaning::Plain,
        public readonly ?string $timeIcon = null,
        public readonly Meaning $timeTone = Meaning::Plain,
    ) {}

    public static function of(
        ?NightSelection $selection,
        CookAssignment $cook,
        ?EffortTier $time,
        ?string $photo = null,
        ?string $thumbnail = null,
    ): self {
        [$tone, $icon] = match ($selection) {
            NightSelection::Recipe => [Meaning::Dinner, Meaning::Dinner->icon()],
            NightSelection::FreezerItem => [Meaning::Thaw, 'snowflake'],
            NightSelection::NightOff => [Meaning::Plain, 'silverware-clean'],
            NightSelection::NothingFits => [Meaning::Warn, Meaning::Warn->icon()],
            null => self::unplanned(),
        };

        $isRecipe = $selection === NightSelection::Recipe;

        return new self(
            tone: $tone,
            icon: $icon,
            isRecipe: $isRecipe,
            photo: $isRecipe ? $photo : null,
            thumbnail: $isRecipe ? $thumbnail : null,
            cook: Meaning::forCook($cook),
            timeIcon: match ($time) {
                null => null,
                EffortTier::Chaos15 => 'lightning-bolt',
                default => 'timer-outline',
            },
            timeTone: $time === EffortTier::Project60 ? Meaning::Dinner : Meaning::Plain,
        );
    }

    /** A date with no row at all: nothing planned for it yet. */
    public static function notPlanned(): self
    {
        [$tone, $icon] = self::unplanned();

        return new self(tone: $tone, icon: $icon, isRecipe: false);
    }

    /** @return array{0: Meaning, 1: string} */
    private static function unplanned(): array
    {
        return [Meaning::Plain, 'calendar-blank-outline'];
    }
}
