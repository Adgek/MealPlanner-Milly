{{--
    "Are you sure?", inline rather than in a dialog.

    Removing anything the plan can point at opens one of these under the row it
    belongs to: what the removal touches, in sentences, and then the buttons. In
    the flow of the page rather than over it, so it needs no focus trapping and
    works on a phone with the keyboard up.

    `warnings` is a list of plain sentences (App\Vault\MealUsage::warnings()).
    `tone` is warn (red) for a removal, which is what it is mostly for; a question
    that only records something, like "is this project done?", passes `done`
    (docs/design.md: red is kept for something actually wrong or a remove).
--}}
@props([
    'title',
    'warnings' => [],
    'tone' => 'warn',
])

@php($meaning = \App\View\Meaning::of($tone))

<div
    role="group"
    aria-label="{{ $title }}"
    {{ $attributes->class(['mt-3 rounded-tile border p-3 text-ink dark:text-night-ink', $meaning->tint(), $meaning->border()]) }}
>
    <p class="flex items-start gap-2 text-sm font-semibold">
        <x-icon :name="$meaning === \App\View\Meaning::Warn ? 'alert-circle-outline' : 'help-circle-outline'" class="text-lg {{ $meaning->text() }}" />
        <span>{{ $title }}</span>
    </p>

    @if (count($warnings) > 0)
        <ul class="mt-2 space-y-1 text-sm">
            @foreach ($warnings as $warning)
                <li class="flex gap-2">
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ $warning }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
        {{ $slot }}
    </div>
</div>
