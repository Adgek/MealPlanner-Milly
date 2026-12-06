<?php

namespace App\Support;

use Normalizer;

/**
 * One name, one row, on a list the household edits as one form (MM-15, MM-25):
 * the bulk ingredients, the freezer stash and the kid backup foods.
 *
 * Each of those tables has a unique index on `name`. `Rule::unique` asks the
 * database, so it catches a name already saved, but not two rows added in the
 * same form, neither of which is in the database yet: both pass, and the second
 * insert breaks the save on the index. This is the check for that case.
 *
 * It has to call two names the same exactly when the column does, or the form
 * passes a pair the index then refuses. The tables are `utf8mb4_unicode_ci`, so:
 *
 *   - **case does not count:** "Bread" is "bread";
 *   - **accents do not count:** "Crème fraîche" is "Creme fraiche" (MM-25: the
 *     three copies this replaced compared only the case, and that pair broke the
 *     save);
 *   - **trailing spaces do not count** (the collation pads), and the editors trim
 *     what is typed anyway, so a name is compared trimmed;
 *   - **a space in the middle does count:** "Groundbeef" is a different name.
 *
 * The accent folding is Unicode decomposition with the marks dropped, plus "ß"
 * as "ss", which covers the names a kitchen uses. It is a close copy of the
 * collation, not the collation itself; if a pair ever slipped past it, the save's
 * transaction would still write nothing.
 *
 * Both rows of a pair are marked, so each says why. Blank rows never count: an
 * empty name is the `required` rule's business.
 *
 * Plain values in and out, so it is a unit test (AGENTS.md).
 */
final class ListedOnce
{
    public const MESSAGE = 'That name is on the list twice.';

    /**
     * The form two names are compared in. "" for no name at all, including a
     * value posted as a list or an object by a hand-built request.
     */
    public static function key(mixed $name): string
    {
        if (! is_scalar($name)) {
            return '';
        }

        $name = trim((string) $name);

        if ($name === '') {
            return '';
        }

        $decomposed = Normalizer::normalize($name, Normalizer::FORM_D);
        $folded = preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $name : $decomposed) ?? $name;

        return str_replace('ß', 'ss', mb_strtolower($folded));
    }

    /**
     * The rows whose name another row also has, by the form's own row numbers,
     * in order.
     *
     * @param  array<int|string, mixed>  $names
     * @return array<int, int|string>
     */
    public static function repeated(array $names): array
    {
        $keys = array_map(self::key(...), $names);
        $counts = array_count_values(array_filter($keys, fn (string $key): bool => $key !== ''));

        $repeated = [];

        foreach ($keys as $row => $key) {
            if ($key !== '' && $counts[$key] > 1) {
                $repeated[] = $row;
            }
        }

        return $repeated;
    }

    /**
     * Does another row have this row's name?
     *
     * @param  array<int|string, mixed>  $names
     */
    public static function isRepeated(array $names, int|string $row): bool
    {
        return in_array($row, self::repeated($names), true);
    }
}
