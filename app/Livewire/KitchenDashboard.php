<?php

namespace App\Livewire;

use App\Dashboard\KitchenBoard;
use App\Settings\HouseholdSettings;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The kitchen dashboard (MM-14): the week at a glance on the tablet by the
 * fridge, which nobody touches.
 *
 * Tonight's dinner with its photo, who is cooking and how the kids get fed;
 * today's and tomorrow's jobs in time order (the shop, prep and thaws, the prep
 * block and its projects); the week as a strip; badges for the next shop, the
 * prep block and the freezer (MM-36, laid out as docs/design.md draws it).
 *
 * Read-only, with nothing to tap and nothing to sign in to (MM-1). It redraws
 * itself every 30 seconds with `wire:poll`, and it holds no state of its own —
 * no date, no window — so a redraw after midnight in the kitchen simply reads
 * the new day. Everything shown comes from KitchenBoard, drawn inside
 * HouseholdSettings::readingOnce() so each refresh is a fixed handful of queries.
 */
#[Title('Kitchen dashboard')]
#[Layout('layouts::kiosk')]
class KitchenDashboard extends Component
{
    public function render(): View
    {
        return view('livewire.kitchen-dashboard', [
            'board' => HouseholdSettings::readingOnce(fn () => KitchenBoard::read()),
        ]);
    }
}
