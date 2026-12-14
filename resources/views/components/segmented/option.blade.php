{{--
    One option of an x-segmented (MM-37): a round button, basil with white words when
    it is the current one, soft words otherwise. An optional `detail` slot is a
    second, smaller line ("Mon 12 Jan to Wed 14 Jan"); the name and the detail are
    read as one ("Next shop: Mon 12 Jan to Wed 14 Jan").

    White on basil is 4.54:1, so the name stays bold `text-sm` (docs/design.md,
    "Words in colour"). The detail is the one exception to "never smaller": 12px
    semibold, still 4.54:1, because two windows' dates do not fit side by side on a
    390px phone at 14px. Narrower than that, it wraps in balanced halves.

    Inside `as="nav"` the current option is `aria-current="true"` (it is the view on
    screen); inside the default group each option says `aria-pressed`, true or false.
--}}
@aware(['as' => 'div'])

@props([
    'current' => false,
    'detail' => null,
])

@php
    $hasDetail = $detail instanceof \Illuminate\View\ComponentSlot ? $detail->hasActualContent() : filled($detail);
@endphp

<button
    type="button"
    @if ($as === 'nav')
        @if ($current) aria-current="true" @endif
    @else
        aria-pressed="{{ $current ? 'true' : 'false' }}"
    @endif
    {{ $attributes->class([
        'flex min-h-11 flex-col items-center justify-center rounded-full px-2 py-1 text-center text-sm leading-tight transition',
        'focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40',
        $current
            ? 'bg-primary font-bold text-white'
            : 'font-semibold text-ink-soft hover:bg-ink/5 active:bg-ink/10 dark:text-night-soft dark:hover:bg-night-ink/10 dark:active:bg-night-ink/15',
    ]) }}
>
    <span>{{ $slot }}@if ($hasDetail)<span class="sr-only">:</span>@endif</span>

    @if ($hasDetail)
        <span class="text-xs font-semibold text-balance">{{ $detail }}</span>
    @endif
</button>
