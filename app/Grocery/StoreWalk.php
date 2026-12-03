<?php

namespace App\Grocery;

/**
 * The household's walk round the store, as typed on the Settings page (MM-22).
 *
 * `store_section_order` is a list of free-text section names (MM-7), and a form
 * that edits it has three things to settle before anything is stored: what a
 * typed name is, that a blank row is nothing, and that an aisle cannot be walked
 * twice. Each is answered with the list's own normalising (MergeKey), so the page
 * cannot accept a walk that GrocerySectionOrder would read differently: to the
 * list, "Produce" and "produce " are one aisle.
 *
 * Plain values in, plain values out, so the rules are unit-tested on their own
 * (AGENTS.md).
 */
final class StoreWalk
{
    /**
     * Each name tidied the way the list reads it, blank rows dropped.
     *
     * The household's own capitalisation is kept: it is what they read back.
     *
     * @param  array<int, mixed>  $typed
     * @return array<int, string>
     */
    public static function tidy(array $typed): array
    {
        $names = array_map(
            fn (mixed $name): string => MergeKey::tidy(is_string($name) ? $name : ''),
            $typed,
        );

        return array_values(array_filter($names, fn (string $name) => $name !== ''));
    }

    /**
     * Every name that repeats an aisle already on the walk, keyed by its position.
     *
     * Only the later copies: the first stays where the household put it, and the
     * page points at the one to take out.
     *
     * @param  array<int, string>  $walk
     * @return array<int, string>
     */
    public static function repeats(array $walk): array
    {
        $seen = [];
        $repeats = [];

        foreach ($walk as $index => $name) {
            $aisle = MergeKey::normalise($name);

            if (isset($seen[$aisle])) {
                $repeats[$index] = $name;

                continue;
            }

            $seen[$aisle] = true;
        }

        return $repeats;
    }

    /**
     * Is this aisle on the walk already, however it was capitalised?
     *
     * @param  array<int, string>  $walk
     */
    public static function contains(array $walk, string $name): bool
    {
        $aisle = MergeKey::normalise($name);

        foreach ($walk as $named) {
            if (MergeKey::normalise($named) === $aisle) {
                return true;
            }
        }

        return false;
    }
}
