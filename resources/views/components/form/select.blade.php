{{--
    A labelled <select> bound to a Livewire property.

    `options` is value => label, or group => [value => label] for a grouped
    picker (the time-zone list). `selected` is the value the form currently
    holds: it has to be rendered server-side, because the first paint of a
    Livewire page is plain HTML and an unmarked option would quietly show the
    household the wrong setting.
--}}
@props([
    'field',
    'label',
    'options' => [],
    'selected' => null,
    'hint' => null,
    'labelClass' => '',
])

@php
    $id = str_replace(['.', '*'], '-', $field);
    $invalid = $errors->has($field);
    $isSelected = fn ($value) => (string) $value === (string) $selected;
@endphp

<div>
    <label for="{{ $id }}" class="block text-sm font-semibold text-ink dark:text-night-ink {{ $labelClass }}">
        {{ $label }}
    </label>

    <select
        id="{{ $id }}"
        @if ($invalid)
            aria-invalid="true"
            aria-describedby="{{ $id }}-error"
        @endif
        {{ $attributes->merge([
            'wire:model' => $field,
            'class' => 'mt-1 block min-h-11 w-full rounded-xl border bg-card px-3 py-2 text-base text-ink transition focus:outline-none focus:ring-2 '
                .'dark:bg-night-page dark:text-night-ink '
                .($invalid
                    ? 'border-warn focus:border-warn focus:ring-warn/25'
                    : 'border-line focus:border-primary focus:ring-primary/25 dark:border-night-line dark:focus:border-primary'),
        ]) }}
    >
        @foreach ($options as $key => $option)
            @if (is_array($option))
                <optgroup label="{{ $key }}">
                    @foreach ($option as $value => $optionLabel)
                        <option value="{{ $value }}" @selected($isSelected($value))>{{ $optionLabel }}</option>
                    @endforeach
                </optgroup>
            @else
                <option value="{{ $key }}" @selected($isSelected($key))>{{ $option }}</option>
            @endif
        @endforeach
    </select>

    @if ($hint)
        <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">{{ $hint }}</p>
    @endif

    <x-form.error :field="$field" :id="$id.'-error'" />
</div>
