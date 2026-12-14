{{--
    A labelled text, time or number input bound to a Livewire property.

    `field` is the property name, and doubles as the wire:model target, the id
    and the validation key — one name per field, so a renamed property can't
    leave a label pointing at nothing.

    Sized for a phone: full width, a 44px tap target, and 16px text, which is
    what stops iOS Safari zooming the page when a field takes focus.

    `bare` (MM-38) renders the <input> alone, for an x-settings-row that shows the
    label, the hint and the error itself.
--}}
@props([
    'field',
    'label' => null,
    'hint' => null,
    'labelClass' => '',
    'bare' => false,
])

@php
    $id = str_replace(['.', '*'], '-', $field);
    $invalid = $errors->has($field);
@endphp

@unless ($bare)
<div>
    @if ($label !== null)
        <label for="{{ $id }}" class="block text-sm font-semibold text-ink dark:text-night-ink {{ $labelClass }}">
            {{ $label }}
        </label>
    @endif
@endunless

    <input
        id="{{ $id }}"
        @if ($invalid)
            aria-invalid="true"
            aria-describedby="{{ $id }}-error"
        @endif
        {{ $attributes->merge([
            'type' => 'text',
            'wire:model' => $field,
            'class' => ($bare ? '' : 'mt-1 ').'block min-h-11 w-full rounded-xl border bg-card px-3 py-2 text-base text-ink transition focus:outline-none focus:ring-2 '
                .'dark:bg-night-page dark:text-night-ink '
                .($invalid
                    ? 'border-warn focus:border-warn focus:ring-warn/25'
                    : 'border-line focus:border-primary focus:ring-primary/25 dark:border-night-line dark:focus:border-primary'),
        ]) }}
    >

@unless ($bare)
    @if ($hint)
        <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">{{ $hint }}</p>
    @endif

    <x-form.error :field="$field" :id="$id.'-error'" />
</div>
@endunless
