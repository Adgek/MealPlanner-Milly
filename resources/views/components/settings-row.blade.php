{{--
    A settings row (MM-38): an icon circle, a label, and the value's control, inside
    an x-row-group, as in Home Assistant's settings. The hint and the field's error
    go under the label, across the row, so a narrow control never squeezes them.

        <x-settings-row field="dinnerTime" label="Dinner" icon="silverware-fork-knife" tone="dinner" hint="When dinner lands on the table.">
            <x-form.input bare field="dinnerTime" type="time" :value="$dinnerTime" />
        </x-settings-row>

    - `field` is the control's property: the label points at it (`for`), and its
      error is shown here. Pass the control `bare`, so it brings neither a label nor
      an error of its own.
    - `stacked` puts the control under the label, full width: a time zone, a channel
      name, a long list. Otherwise it sits at the end of the row, `width` wide
      (`w-36` by default, room for a time).
    - No `label`: the slot is the whole row beside the icon (a checkbox, which
      labels itself).
--}}
@props([
    'label' => null,
    'field' => null,
    'icon' => null,
    'tone' => 'plain',
    'hint' => null,
    'stacked' => false,
    'width' => 'w-36',
])

@php
    $id = $field === null ? null : str_replace(['.', '*'], '-', $field);
@endphp

<div {{ $attributes->class(['flex min-h-14 items-start gap-3 px-3 py-2.5']) }} data-settings-row>
    @if ($icon)
        <x-icon-dot :tone="$tone" :icon="$icon" size="36" class="mt-1" />
    @endif

    <div class="min-w-0 flex-1">
        @if ($label !== null)
            <div @class(['flex gap-3', 'flex-col' => $stacked, 'items-center' => ! $stacked])>
                <label
                    @if ($id) for="{{ $id }}" @endif
                    @class(['font-semibold leading-snug text-ink dark:text-night-ink', 'min-w-0 flex-1' => ! $stacked, 'pt-2' => $stacked])
                >{{ $label }}</label>

                <div @class(['w-full' => $stacked, 'shrink-0 '.$width => ! $stacked])>
                    {{ $slot }}
                </div>
            </div>
        @else
            <div class="pt-0.5">{{ $slot }}</div>
        @endif

        @if (filled($hint))
            <p class="mt-1.5 text-sm text-ink-soft dark:text-night-soft">{{ $hint }}</p>
        @endif

        @if ($field !== null)
            <x-form.error :field="$field" :id="$id.'-error'" />
        @endif
    </div>
</div>
