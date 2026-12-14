<?php

namespace App\Livewire\Concerns;

use App\Support\ListedOnce;
use Closure;

/**
 * The shape the short lists are edited in (MM-15): the bulk ingredients, the
 * freezer stash, the kid backup foods.
 *
 * Each of those is a handful of fields per row, so they are edited as one form
 * and saved in one go — bump three portion counts, press save once — rather than
 * a page per row. That is MM-4's settings page applied to a list.
 *
 * Removing is the exception, and is deliberately not part of the save. A row
 * that has never been saved is simply dropped; a row that exists is a record
 * something else may point at, so it goes through a confirmation and is removed
 * on its own, immediately, leaving whatever else the household has typed
 * untouched.
 *
 * On the phone each row is a list row (MM-38): its name and a meta line, which
 * opens to the row's fields and its Remove. A row nobody has saved yet is always
 * open, and so is one with a problem to fix after a save, so the message is never
 * folded away. Open or not, every row's fields are on the page, and the save
 * takes them all.
 */
trait EditsRows
{
    /**
     * The rows on screen. Each carries its `id`, which is null until it is saved.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    public bool $saved = false;

    /**
     * The saved row the household is being asked about, by id.
     */
    public ?int $removing = null;

    /**
     * What the last removal did, in a sentence.
     */
    public ?string $status = null;

    /**
     * The saved rows the household has opened, by id.
     *
     * @var array<int, int>
     */
    public array $open = [];

    /**
     * Any edit retires the "Saved" banner, so it always refers to what is in the
     * database rather than to what is on screen (MM-4).
     */
    public function updated(string $property): void
    {
        $this->saved = false;
    }

    /**
     * Open a saved row to its fields, or fold it back to its line.
     */
    public function toggleRow(int $id): void
    {
        $this->open = in_array($id, $this->open, true)
            ? array_values(array_diff($this->open, [$id]))
            : [...$this->open, $id];

        if (! in_array($id, $this->open, true) && $this->removing === $id) {
            $this->removing = null;
        }
    }

    /**
     * Whether a row shows its fields: opened, never saved, being asked about, or
     * holding a problem from the last save.
     *
     * @param  array<string, mixed>  $row
     */
    public function isOpen(int $index, array $row): bool
    {
        $id = $row['id'] ?? null;

        if ($id === null || in_array((int) $id, $this->open, true) || $this->removing === (int) $id) {
            return true;
        }

        foreach ($this->getErrorBag()->keys() as $key) {
            if (str_starts_with($key, "rows.{$index}.")) {
                return true;
            }
        }

        return false;
    }

    public function addRow(): void
    {
        $this->rows[] = $this->blankRow();
        $this->saved = false;
        $this->status = null;
    }

    /**
     * Drop a row that was never saved. There is nothing to warn about, because
     * nothing can point at a record that does not exist yet.
     */
    public function dropRow(int $index): void
    {
        if (($this->rows[$index]['id'] ?? null) !== null) {
            return;
        }

        unset($this->rows[$index]);

        $this->rows = array_values($this->rows);
        $this->saved = false;

        $this->resetValidation();
    }

    public function confirmRemove(int $id): void
    {
        $this->removing = $id;
        $this->status = null;
        $this->saved = false;
    }

    public function cancelRemove(): void
    {
        $this->removing = null;
    }

    /**
     * Take a removed row off the form, keeping every other row exactly as the
     * household has it — including the edits they have not saved yet.
     */
    protected function forgetRow(int $id): void
    {
        $this->rows = array_values(array_filter(
            $this->rows,
            fn (array $row): bool => ($row['id'] ?? null) !== $id,
        ));

        $this->removing = null;
        $this->open = array_values(array_diff($this->open, [$id]));

        // Errors are keyed by row index, and the rows below this one have just moved
        // up one: an old error would open, and show under, the wrong row.
        $this->resetValidation();
    }

    /**
     * The validation rule for a row's name: no other row on the form has it.
     *
     * Two new rows of the same name would both pass the `unique` rule — neither
     * is in the database yet — and then collide on the index halfway through
     * saving. The comparison is ListedOnce's, which reads names the way the
     * column does (MM-25: one rule, where the three editors each had a copy).
     */
    protected function notListedTwice(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $row = (int) explode('.', $attribute)[1];

            $names = array_map(
                fn (mixed $row): mixed => is_array($row) ? ($row['name'] ?? null) : null,
                $this->rows,
            );

            if (ListedOnce::isRepeated($names, $row)) {
                $fail(ListedOnce::MESSAGE);
            }
        };
    }

    /**
     * An empty row, ready to be typed into.
     *
     * @return array<string, mixed>
     */
    abstract protected function blankRow(): array;
}
