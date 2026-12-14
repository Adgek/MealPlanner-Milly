<?php

namespace App\Vault;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use Illuminate\Support\Str;

/**
 * The search field and the filter chips on /recipes (MM-38): which recipes in the
 * vault the page shows.
 *
 * Only the page's view: the picker never reads it, and nothing is stored. Plain
 * values in, a yes or no out, so each rule is pinned in tests/Unit/Vault rather
 * than living in a Blade loop.
 *
 *   - **Search:** every word typed is in the recipe's name or in the name of a bulk
 *     pack it splits, in any case and with or without accents ("jalapeno" finds
 *     "Jalapeño poppers", "beef" finds the bulgogi that splits ground beef).
 *   - **Who can cook it:** "Me can cook" keeps a recipe tagged for me *or* for
 *     both of us, because both means either; the same for the partner. One cook at
 *     a time: choosing the other one replaces it.
 *   - **15 min:** the 15-minute chaos tier only, the recipes for a night with no
 *     time.
 *   - **Splits a bulk pack:** tagged with at least one bulk ingredient.
 *
 * The chips narrow together: "Partner can cook" and "15 min" is what she can make
 * on a chaos night.
 */
final class VaultFilter
{
    /** The cooks a chip can choose: the roles, so a renamed cook keeps their chip. */
    public const COOKS = [CookableBy::Me, CookableBy::Partner];

    /**
     * @param  CookableBy|null  $cook  Me or Partner; Both is not a chip, and is read as none
     */
    public function __construct(
        public readonly string $search = '',
        public readonly ?CookableBy $cook = null,
        public readonly bool $quick = false,
        public readonly bool $splits = false,
    ) {}

    /**
     * From what the page holds, which a hand-edited address can fill with anything:
     * an unknown cook is no cook, rather than an error.
     */
    public static function from(?string $search, ?string $cook, bool $quick, bool $splits): self
    {
        $cook = CookableBy::tryFrom((string) $cook);

        return new self(
            search: (string) $search,
            cook: $cook === CookableBy::Both ? null : $cook,
            quick: $quick,
            splits: $splits,
        );
    }

    /**
     * Whether anything narrows the list at all.
     */
    public function isActive(): bool
    {
        return $this->words() !== [] || $this->cook !== null || $this->quick || $this->splits;
    }

    /**
     * Whether a recipe shows.
     *
     * @param  array<int, string>  $bulkPacks  the names of the bulk packs it splits
     */
    public function matches(string $name, CookableBy $cookableBy, EffortTier $effort, array $bulkPacks = []): bool
    {
        if ($this->cook !== null && $cookableBy !== $this->cook && $cookableBy !== CookableBy::Both) {
            return false;
        }

        if ($this->quick && $effort !== EffortTier::Chaos15) {
            return false;
        }

        if ($this->splits && $bulkPacks === []) {
            return false;
        }

        $haystack = self::fold(implode(' ', [$name, ...$bulkPacks]));

        foreach ($this->words() as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words typed, folded the way the names are compared.
     *
     * @return array<int, string>
     */
    public function words(): array
    {
        $folded = self::fold($this->search);

        return $folded === '' ? [] : array_values(array_filter(
            preg_split('/\s+/u', $folded) ?: [],
            fn (string $word): bool => $word !== '',
        ));
    }

    /**
     * Lower case, without accents, with every run of space made one.
     */
    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::lower(Str::ascii($text))));
    }
}
