{{--
    A labelled <select> bound to a Livewire property.

    `options` is value => label, or group => [value => label] for a grouped
    picker (the time-zone list). `selected` is the value the form currently
    holds: it has to be rendered server-side, because the first paint of a
    Livewire page is plain HTML and an unmarked option would quietly show the
    household the wrong setting.

    `bare` (MM-38) renders the <select> alone, for an x-settings-row that shows the
    label, the hint and the error itself. `chip` (a tone, MM-38) draws it as a
    round tinted chip at 16px with room for an icon at its start (the week on
    /settings: the cook in their colour, the time); its words stay ink.
--}}
@props([
    'field',
    'label' => null,
    'options' => [],
    'selected' => null,
    'hint' => null,
    'labelClass' => '',
    'bare' => false,
    'chip' => null,
])

@php
    $id = str_replace(['.', '*'], '-', $field);
    $invalid = $errors->has($field);
    $isSelected = fn ($value) => (string) $value === (string) $selected;
    $chipMeaning = $chip === null ? null : \App\View\Meaning::of($chip);
    $look = $chipMeaning !== null
        ? 'block min-h-11 w-full appearance-none rounded-full border py-2 pr-8 pl-9 text-base font-semibold transition focus:outline-none focus:ring-2 '
            .$chipMeaning->tint().' '.$chipMeaning->onTint().' '
            .($invalid ? 'border-warn focus:ring-warn/25' : 'border-transparent focus:ring-primary/40')
        : ($bare ? '' : 'mt-1 ').'block min-h-11 w-full rounded-xl border bg-card px-3 py-2 text-base text-ink transition focus:outline-none focus:ring-2 '
            .'dark:bg-night-page dark:text-night-ink '
            .($invalid
                ? 'border-warn focus:border-warn focus:ring-warn/25'
                : 'border-line focus:border-primary focus:ring-primary/25 dark:border-night-line dark:focus:border-primary');
@endphp

@unless ($bare)
<div>
    @if ($label !== null)
        <label for="{{ $id }}" class="block text-sm font-semibold text-ink dark:text-night-ink {{ $labelClass }}">
            {{ $label }}
        </label>
    @endif
@endunless

    <select
        id="{{ $id }}"
        @if ($invalid)
            aria-invalid="true"
            aria-describedby="{{ $id }}-error"
        @endif
        {{ $attributes->merge([
            'wire:model' => $field,
            'class' => $look,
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

@unless ($bare)
    @if ($hint)
        <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">{{ $hint }}</p>
    @endif

    <x-form.error :field="$field" :id="$id.'-error'" />
</div>
@endunless
