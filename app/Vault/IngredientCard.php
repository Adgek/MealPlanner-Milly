<?php

namespace App\Vault;

use App\Grocery\GroceryLine;
use App\Grocery\GrocerySection;
use App\Grocery\GrocerySectionOrder;
use App\Grocery\MergeKey;
use App\Support\ListedOnce;

/**
 * One of the two ingredient cards on a recipe's page (MM-41): "To buy", or "Check
 * you have" for the pantry basics. The household asked for the two to be plainly
 * apart, and for a curry with 30 ingredients to stay readable:
 *
 *   - each card folds. A list to buy opens unfolded unless it is long; what to check
 *     for opens folded, with its names showing;
 *   - a long list is split by store section, in the order the household walks the
 *     store, the order the grocery list uses. A short one is not: six ingredients
 *     under four headings are harder to read, not easier.
 *
 * Plain values in and out, no database (AGENTS.md).
 */
final readonly class IngredientCard
{
    /**
     * The most ingredients a card shows as one plain list. About as many as fit under
     * the photo on a phone. How the page is laid out, not a household value.
     */
    public const LONG = 8;

    /**
     * @param  array<int, array{name: string|null, rows: array<int, array{name: string, amount: string|null, guessed: bool, pack_days: int|null}>}>  $sections
     */
    private function __construct(
        public bool $toBuy,
        public array $sections,
    ) {}

    /**
     * The cards of one recipe, in reading order, without the ones that are empty.
     *
     * @param  array<int, array{name: string, quantity: float|null, unit: string|null, store_section: string|null, pantry_basic: bool, quantity_guessed: bool}>  $ingredients
     * @param  array<string, int>  $packs  the bulk packs the recipe splits: name => days it keeps
     * @return array<int, self>
     */
    public static function pair(array $ingredients, array $packs, GrocerySectionOrder $order): array
    {
        $cards = [];

        foreach ([true, false] as $toBuy) {
            $rows = array_values(array_filter($ingredients, fn (array $row): bool => $row['pantry_basic'] !== $toBuy));

            if ($rows !== []) {
                $cards[] = new self($toBuy, self::sections($rows, $packs, $order));
            }
        }

        return $cards;
    }

    /**
     * The packs no ingredient is named like ("Ground beef" for a recipe that lists
     * "Lean ground beef"), which have no row of their own to be marked on.
     *
     * @param  array<int, string>  $ingredientNames
     * @param  array<string, int>  $packs
     * @return array<string, int>
     */
    public static function otherPacks(array $ingredientNames, array $packs): array
    {
        $names = array_map(ListedOnce::key(...), $ingredientNames);

        return array_filter($packs, fn (string $pack): bool => ! in_array(ListedOnce::key($pack), $names, true), ARRAY_FILTER_USE_KEY);
    }

    public function title(): string
    {
        return $this->toBuy ? 'To buy' : GrocerySection::PANTRY_BASICS;
    }

    public function count(): int
    {
        return array_sum(array_map(fn (array $section): int => count($section['rows']), $this->sections));
    }

    public function isLong(): bool
    {
        return $this->count() > self::LONG;
    }

    public function opensUnfolded(): bool
    {
        return $this->toBuy && ! $this->isLong();
    }

    /**
     * Every name on the card, as it reads while folded.
     */
    public function names(): string
    {
        return implode(', ', array_merge(...array_map(fn (array $section): array => array_column($section['rows'], 'name'), $this->sections)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $packs
     * @return array<int, array{name: string|null, rows: array<int, array{name: string, amount: string|null, guessed: bool, pack_days: int|null}>}>
     */
    private static function sections(array $rows, array $packs, GrocerySectionOrder $order): array
    {
        $lines = array_map(fn (array $row): array => self::line($row, $packs), $rows);

        if (count($rows) <= self::LONG) {
            return [['name' => null, 'rows' => $lines]];
        }

        // Matched as the grocery list matches them: "Produce" and " produce " are one aisle.
        $names = array_map(fn (array $row): string => MergeKey::tidy($row['store_section']) ?: GrocerySection::UNSECTIONED, $rows);

        return array_map(fn (string $section): array => [
            'name' => $section,
            'rows' => array_values(array_filter(
                $lines,
                fn (int $row): bool => MergeKey::normalise($names[$row]) === MergeKey::normalise($section),
                ARRAY_FILTER_USE_KEY,
            )),
        ], $order->sort($names));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $packs
     * @return array{name: string, amount: string|null, guessed: bool, pack_days: int|null}
     */
    private static function line(array $row, array $packs): array
    {
        $packDays = null;

        foreach ($packs as $pack => $days) {
            if (BulkMarks::namedLike($row['name'], $pack)) {
                $packDays = $days;
            }
        }

        return [
            'name' => $row['name'],
            // The grocery list's own words for an amount. "Onion, 2" needs no "count".
            'amount' => (new GroceryLine($row['name'], $row['quantity'], $row['unit'] === 'count' ? null : $row['unit']))->amount(),
            'guessed' => $row['quantity_guessed'],
            'pack_days' => $packDays,
        ];
    }
}
