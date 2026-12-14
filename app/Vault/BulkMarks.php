<?php

namespace App\Vault;

use App\Support\ListedOnce;

/**
 * The bulk mark on an ingredient row (MM-28): "this row is a bulk pack, named
 * like the row".
 *
 * **The mark is not stored.** What is stored is the recipe's packs, the
 * `bulk_ingredient_recipe` tags that the picker, the pairing, the split notes
 * and the grocery list already read (MM-11). A row is marked when the recipe
 * splits a pack named like it, and saving a marked row tags the recipe with
 * that pack (made if new). So there is one truth, and the row and the tag
 * cannot disagree (docs/decisions.md, "What MM-28 added").
 *
 * Both doors use it: the recipe editor's rows, and a recipe file's
 * `"bulk_pack": true` (MM-29's format), so a row marks a pack the same way
 * wherever it was written.
 *
 * Two names are one pack exactly when the `bulk_ingredients` column would call
 * them one (ListedOnce, MM-25): case, accents and the spaces at the ends do not
 * count, a space in the middle does. A blank name is never a pack.
 *
 * Plain values in and out, no database (AGENTS.md): tests/Unit/Vault/BulkMarksTest.
 */
final class BulkMarks
{
    /**
     * Is this row named like this pack?
     */
    public static function namedLike(mixed $rowName, mixed $packName): bool
    {
        $key = ListedOnce::key($rowName);

        return $key !== '' && $key === ListedOnce::key($packName);
    }

    /**
     * Opening a recipe: a row is marked when the recipe splits a pack named like
     * it. The packs no row is named like are the recipe's other packs, kept as
     * they are ("Lean ground beef" drawing on the "Ground beef" pack).
     *
     * @param  array<int, string>  $rowNames
     * @param  array<int, string>  $packs  the recipe's packs, id => name
     * @return array{0: array<int, bool>, 1: array<int, int>} the marks by row, and the other packs' ids
     */
    public static function open(array $rowNames, array $packs): array
    {
        $packKeys = [];

        foreach ($packs as $id => $name) {
            $packKeys[ListedOnce::key($name)] = $id;
        }

        $marks = [];
        $named = [];

        foreach ($rowNames as $row => $name) {
            $key = ListedOnce::key($name);
            $marks[$row] = $key !== '' && isset($packKeys[$key]);

            if ($marks[$row]) {
                $named[$packKeys[$key]] = true;
            }
        }

        $others = array_values(array_filter(
            array_keys($packs),
            fn (int|string $id): bool => ! isset($named[$id]),
        ));

        return [$marks, array_map('intval', $others)];
    }

    /**
     * A mark changed by hand. Rows of one name are one pack, so they change
     * together: unmarking garlic in cloves unmarks garlic in a jar, or the pack
     * would still be on the recipe and the row would come back marked.
     *
     * @param  array<int, string>  $rowNames
     * @param  array<int, bool>  $marks
     * @return array<int, bool>
     */
    public static function set(array $rowNames, array $marks, int $row, bool $on): array
    {
        $key = ListedOnce::key($rowNames[$row] ?? '');

        foreach ($marks as $index => $mark) {
            if ($index === $row || ($key !== '' && ListedOnce::key($rowNames[$index] ?? '') === $key)) {
                $marks[$index] = $on;
            }
        }

        return $marks;
    }

    /**
     * After any change on the page: each pack has one control.
     *
     *   - a ticked pack that a row is now named like is marked on that row
     *     instead, and leaves the ticks;
     *   - a row named like a marked row is marked too (one name, one pack);
     *   - every other tick stays, a pack the page does not know included, so the
     *     save can say it no longer exists rather than drop it in silence.
     *
     * A mark on a row with no name is left as it is, for the save to refuse.
     *
     * @param  array<int, string>  $rowNames
     * @param  array<int, bool>  $marks
     * @param  array<int, int|string>  $ticked  the other packs ticked, as ids
     * @param  array<int, string>  $packNames  every pack, id => name
     * @return array{0: array<int, bool>, 1: array<int, int>}
     */
    public static function reconcile(array $rowNames, array $marks, array $ticked, array $packNames): array
    {
        $markedKeys = [];

        foreach ($rowNames as $row => $name) {
            if ($marks[$row] ?? false) {
                $markedKeys[ListedOnce::key($name)] = true;
            }
        }

        $rowKeys = array_flip(array_filter(array_map(ListedOnce::key(...), $rowNames), fn (string $key): bool => $key !== ''));
        $stillTicked = [];

        foreach ($ticked as $id) {
            $key = ListedOnce::key($packNames[(int) $id] ?? '');

            if ($key !== '' && isset($rowKeys[$key])) {
                $markedKeys[$key] = true;

                continue;
            }

            $stillTicked[] = (int) $id;
        }

        foreach ($rowNames as $row => $name) {
            $key = ListedOnce::key($name);
            $marks[$row] = ($marks[$row] ?? false) || ($key !== '' && isset($markedKeys[$key]));
        }

        return [$marks, array_values(array_unique($stillTicked))];
    }

    /**
     * The first marked row of each name leads its pack: it carries the pack's
     * fridge life, and it is the row the pack is named from.
     *
     * @param  array<int, string>  $rowNames
     * @param  array<int, bool>  $marks
     * @return array<int, int> marked row => the row that leads its pack
     */
    public static function leads(array $rowNames, array $marks): array
    {
        $leads = [];
        $first = [];

        foreach ($rowNames as $row => $name) {
            if (! ($marks[$row] ?? false)) {
                continue;
            }

            $key = ListedOnce::key($name);

            // A blank row leads only itself; the save refuses it.
            if ($key === '') {
                $leads[$row] = $row;

                continue;
            }

            $first[$key] ??= $row;
            $leads[$row] = $first[$key];
        }

        return $leads;
    }

    /**
     * The packs a recipe splits, from lists in order: each pack once, under its
     * first spelling and in its first place. Keys say where a name came from
     * (`bulk_packs[0]`, `ingredients[3]`), so a refusal can point at it.
     *
     * @param  array<int|string, string>  ...$lists
     * @return array<int|string, string>
     */
    public static function union(array ...$lists): array
    {
        $packs = [];
        $seen = [];

        foreach ($lists as $list) {
            foreach ($list as $where => $name) {
                $key = ListedOnce::key($name);

                if ($key === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $packs[$where] = $name;
            }
        }

        return $packs;
    }

    /**
     * Whether saving a marked row writes its pack's fridge life.
     *
     * The box is a pack's, shared by every recipe that splits it, so only what
     * the household typed is written, as the stash counts are (MM-15): a page
     * left open must not undo a change made on the bulk ingredients page.
     *
     *   - a new pack is written as typed, and blank means the Settings default;
     *   - a pack the box was filled from is written when the box changed;
     *   - a pack made by another save since the box was filled (it was new
     *     then: `$loaded` null) is written only when something was typed.
     */
    public static function writesFridgeLife(string $typed, ?string $loaded, bool $packExists): bool
    {
        if (! $packExists) {
            return true;
        }

        if ($loaded === null) {
            return $typed !== '';
        }

        return $typed !== $loaded;
    }
}
