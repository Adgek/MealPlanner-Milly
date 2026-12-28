<?php

namespace App\View;

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;

/**
 * What a colour means, and the icon that goes with it (docs/design.md, "Theme
 * tokens" and "Icons", MM-34).
 *
 * The redesign's first rule is that colour means something or it isn't there:
 * shopping is always blue, prep always orange, the freezer always cyan, on a tile's
 * icon circle, a badge, a chip and a dot alike. This is the one place that table
 * lives, so the shared components (x-tile, x-icon-dot, x-badge, x-chip) take a
 * `tone="prep"` rather than a colour, and a page cannot drift into its own green.
 *
 * Every class below is written out in full, never assembled, because Tailwind only
 * builds the classes it can find as text in the source.
 */
enum Meaning: string
{
    case Dinner = 'dinner';
    case Shop = 'shop';
    case Prep = 'prep';
    case Thaw = 'thaw';
    case Kids = 'kids';
    case Done = 'done';
    case Warn = 'warn';
    case Me = 'me';
    case Partner = 'partner';
    case Together = 'together';

    /** The brand: the logo, links, the primary button, the current tab. */
    case Primary = 'primary';

    /** Nothing in particular: the time, a lock that is open, a quiet fact. */
    case Plain = 'plain';

    /**
     * A meaning from a component's `tone` prop. Anything unknown is plain rather than
     * an error, so a typo shows as grey on the page instead of a crash.
     */
    public static function of(self|string|null $tone): self
    {
        return $tone instanceof self ? $tone : (self::tryFrom((string) $tone) ?? self::Plain);
    }

    /**
     * The cooks' colours follow the role, whatever names Settings gives them: "me" is
     * always indigo. A night off has no cook, so no colour.
     */
    public static function forCook(CookAssignment $cook): self
    {
        return match ($cook) {
            CookAssignment::Me => self::Me,
            CookAssignment::Partner => self::Partner,
            CookAssignment::Together => self::Together,
            CookAssignment::Nobody => self::Plain,
        };
    }

    /**
     * Who may cook a recipe, in the same colours as the night's cook (MM-38): a
     * recipe either of them can cook is "together" teal, the colour of both.
     */
    public static function forCookableBy(CookableBy $cookableBy): self
    {
        return match ($cookableBy) {
            CookableBy::Me => self::Me,
            CookableBy::Partner => self::Partner,
            CookableBy::Both => self::Together,
        };
    }

    /**
     * The time is quiet grey, except a project, which is the dinner colour
     * (docs/design.md, "Icons").
     */
    public static function forEffort(?EffortTier $effort): self
    {
        return $effort === EffortTier::Project60 ? self::Dinner : self::Plain;
    }

    /**
     * A lightning bolt for the 15-minute chaos, a timer for the rest.
     */
    public static function effortIcon(?EffortTier $effort): string
    {
        return $effort === EffortTier::Chaos15 ? 'lightning-bolt' : 'timer-outline';
    }

    /**
     * The health rating's icon (MM-46). Always quiet ink with the word beside it, as
     * the household picked in MM-41: a rating is a fact, not a telling-off.
     */
    public static function healthIcon(?Healthiness $rating): string
    {
        return match ($rating) {
            Healthiness::Healthy => 'leaf',
            Healthiness::Medium => 'scale-balance',
            Healthiness::Unhealthy => 'hamburger',
            null => 'help-circle-outline',
        };
    }

    /**
     * The Material Design Icons name for this meaning, without the `mdi-` prefix.
     * A component can be given another icon from the same row of the table
     * (`format-list-checks` for the list, `snowflake` for the freezer).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Dinner => 'silverware-fork-knife',
            self::Shop => 'cart',
            self::Prep => 'knife',
            self::Thaw => 'snowflake-melt',
            self::Kids => 'human-child',
            self::Done => 'check',
            self::Warn => 'alert-circle-outline',
            self::Me, self::Partner => 'account',
            self::Together => 'account-multiple',
            self::Primary => 'pot-steam',
            self::Plain => 'information-outline',
        };
    }

    /** The colour at full strength, for an icon, a dot or a big glyph. Never for words: see words(). */
    public function text(): string
    {
        return match ($this) {
            self::Dinner => 'text-dinner',
            self::Shop => 'text-shop',
            self::Prep => 'text-prep',
            self::Thaw => 'text-thaw',
            self::Kids => 'text-kids',
            self::Done => 'text-done',
            self::Warn => 'text-warn',
            self::Me => 'text-me',
            self::Partner => 'text-partner',
            self::Together => 'text-together',
            self::Primary => 'text-primary',
            self::Plain => 'text-ink-soft dark:text-night-soft',
        };
    }

    /** The colour at 15%: an icon circle, a chip, a soft tile. The same by day and evening. */
    public function tint(): string
    {
        return match ($this) {
            self::Dinner => 'bg-dinner/15',
            self::Shop => 'bg-shop/15',
            self::Prep => 'bg-prep/15',
            self::Thaw => 'bg-thaw/15',
            self::Kids => 'bg-kids/15',
            self::Done => 'bg-done/15',
            self::Warn => 'bg-warn/15',
            self::Me => 'bg-me/15',
            self::Partner => 'bg-partner/15',
            self::Together => 'bg-together/15',
            self::Primary => 'bg-primary/15',
            self::Plain => 'bg-ink/5 dark:bg-night-ink/10',
        };
    }

    /** The colour itself as a fill: a cook's dot, the logo tile. */
    public function solid(): string
    {
        return match ($this) {
            self::Dinner => 'bg-dinner',
            self::Shop => 'bg-shop',
            self::Prep => 'bg-prep',
            self::Thaw => 'bg-thaw',
            self::Kids => 'bg-kids',
            self::Done => 'bg-done',
            self::Warn => 'bg-warn',
            self::Me => 'bg-me',
            self::Partner => 'bg-partner',
            self::Together => 'bg-together',
            self::Primary => 'bg-primary',
            self::Plain => 'bg-ink-soft dark:bg-night-soft',
        };
    }

    /** A border in the colour, for the "do this next" tile and a notice. */
    public function border(): string
    {
        return match ($this) {
            self::Dinner => 'border-dinner/40',
            self::Shop => 'border-shop/40',
            self::Prep => 'border-prep/40',
            self::Thaw => 'border-thaw/40',
            self::Kids => 'border-kids/40',
            self::Done => 'border-done/40',
            self::Warn => 'border-warn/40',
            self::Me => 'border-me/40',
            self::Partner => 'border-partner/40',
            self::Together => 'border-together/40',
            self::Primary => 'border-primary/40',
            self::Plain => 'border-line dark:border-night-line',
        };
    }

    /**
     * Words sitting on the tint, as in a chip or a notice: always ink. None of the
     * meaning colours reaches 4.5:1 as text on its own 15% tint, so the icon carries
     * the colour and the words stay readable (docs/design.md, "Words in colour").
     */
    public function onTint(): string
    {
        return 'text-ink dark:text-night-ink';
    }

    /**
     * Words in the meaning's colour, on a card or the page: a link, a field's error,
     * "Done". Only primary, warn and done are ever written in colour, through their
     * deep (day) and night (evening) tokens, each at least 4.5:1; every other meaning
     * writes in ink and lets its icon carry the colour.
     */
    public function words(): string
    {
        return match ($this) {
            self::Primary => 'text-primary-deep dark:text-night-primary',
            self::Warn => 'text-warn-deep dark:text-night-warn',
            self::Done => 'text-done-deep dark:text-night-done',
            self::Plain => 'text-ink-soft dark:text-night-soft',
            default => 'text-ink dark:text-night-ink',
        };
    }
}
