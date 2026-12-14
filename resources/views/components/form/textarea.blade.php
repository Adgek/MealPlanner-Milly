{{--
    A labelled textarea bound to a Livewire property, for the notes the household
    writes in sentences: a kid off-ramp, a prep step's instructions.

    The same contract as x-form.input — `field` is the property name, the id and
    the validation key — so the two can be swapped without touching anything
    else. 16px text, because iOS Safari zooms the page for anything smaller.
--}}
@props([
    'field',
    'label',
    'hint' => null,
    'labelClass' => '',
    'rows' => 2,
])

@php
    $id = str_replace(['.', '*'], '-', $field);
    $invalid = $errors->has($field);
@endphp

<div>
    <label for="{{ $id }}" class="block text-sm font-semibold text-ink dark:text-night-ink {{ $labelClass }}">
        {{ $label }}
    </label>

    <textarea
        id="{{ $id }}"
        rows="{{ $rows }}"
        @if ($invalid)
            aria-invalid="true"
            aria-describedby="{{ $id }}-error"
        @endif
        {{ $attributes->merge([
            'wire:model' => $field,
            'class' => 'mt-1 block w-full rounded-xl border bg-card px-3 py-2 text-base text-ink transition focus:outline-none focus:ring-2 '
                .'dark:bg-night-page dark:text-night-ink '
                .($invalid
                    ? 'border-warn focus:border-warn focus:ring-warn/25'
                    : 'border-line focus:border-primary focus:ring-primary/25 dark:border-night-line dark:focus:border-primary'),
        ]) }}
    >{{ $slot }}</textarea>

    @if ($hint)
        <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">{{ $hint }}</p>
    @endif

    <x-form.error :field="$field" :id="$id.'-error'" />
</div>
