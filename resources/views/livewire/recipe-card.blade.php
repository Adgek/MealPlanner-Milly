{{--
    One recipe to read (MM-41): the household's pick in docs/design.md, "The recipe
    card" (mockups/recipe-card.html, round 2).

    The photo edge to edge on a phone with the name card over its bottom edge; "How it
    goes", a line of stops in the order they happen; then the ingredients as two cards
    that fold. No field and no Save here: Edit is in the app bar, and is the page's one
    primary button while a recipe file has left something to check.

    The health rating (MM-46) is last in the row of chips. How to cook it (MM-50) is
    under "Cook", after what is done while cooking: steps fold, shut when the card
    opens, and a single line is a reminder that always shows.
--}}
@php
    $hasNotice = filled($status) || $toCheck !== [] || $recipe->isRetired();
    $line = 'w-0.5 flex-1 bg-line dark:bg-night-line';
    $when = 'text-sm text-ink-soft dark:text-night-soft';
@endphp

<div class="mx-auto max-w-2xl space-y-5">
    {{-- The name is on the card, so the bar says what the page is and a long name is never cut. --}}
    @section('app-bar-title', 'Recipe')
    @section('app-bar-action')<x-button icon="pencil-outline" as="a" href="{{ $edit }}" wire:navigate :block="false">Edit<span class="sr-only"> {{ $recipe->name }}</span></x-button>@endsection

    @if (filled($status))
        <x-notice tone="done" role="status">{{ $status }}</x-notice>
    @endif

    @if ($toCheck !== [])
        <x-notice tone="prep">
            <p>
                <span class="font-semibold">Not planned until you check it.</span>
                The recipe file left you {{ \App\Vault\RecipeFile\RecipeFileSaved::fieldList($toCheck) }}.
            </p>
            <x-button tone="primary" icon="pencil-outline" as="a" href="{{ $edit }}" wire:navigate class="mt-3">Edit and check it</x-button>
        </x-notice>
    @endif

    @if ($recipe->isRetired())
        <x-notice icon="archive-outline">
            <span class="font-semibold">Out of the vault.</span>
            Milly doesn’t plan it. Bring it back from the recipe list.
        </x-notice>
    @endif

    <div>
        @if ($photo)
            {{-- Decorative: the dish is named right under it. --}}
            <div @class(['-mx-4 sm:mx-0', '-mt-4 sm:mt-0' => ! $hasNotice])>
                <x-recipe-photo size="card" :url="$photo" alt="" class="!rounded-none sm:!rounded-tile" />
            </div>
        @endif

        <x-card :padded="false" @class(['p-4', 'relative -mt-10 sm:mx-6' => $photo])>
            <div class="flex items-center gap-3">
                @unless ($photo)
                    <x-recipe-photo :alt="$recipe->name" size="56" />
                @endunless
                <h1 class="min-w-0 text-3xl font-extrabold leading-tight tracking-tight break-words">{{ $recipe->name }}</h1>
            </div>

            <p class="mt-2 flex flex-wrap gap-1.5">
                @if ($cook === null)
                    <x-chip tone="prep" icon="alert-outline" size="sm">Who cooks: to check</x-chip>
                @else
                    <x-chip :tone="\App\View\Meaning::forCookableBy($recipe->cookable_by)" size="sm">{{ $cook }} can cook</x-chip>
                @endif

                @if ($effort === null)
                    <x-chip tone="prep" icon="alert-outline" size="sm">Time: to check</x-chip>
                @else
                    <x-chip :tone="\App\View\Meaning::forEffort($effort)" :icon="\App\View\Meaning::effortIcon($effort)" size="sm">{{ $effort->shortLabel() }}</x-chip>
                @endif

                <x-chip :icon="\App\View\Meaning::healthIcon($recipe->healthiness)" size="sm"><span class="sr-only">Health rating:</span> {{ \App\Enums\Healthiness::labelFor($recipe->healthiness) }}</x-chip>
            </p>
        </x-card>
    </div>

    <section aria-labelledby="how-it-goes">
        <x-section-title icon="clock-outline" id="how-it-goes">How it goes</x-section-title>

        <x-card :padded="false" class="p-4">
            <ol>
                @foreach ($ahead as $step)
                    <li class="flex gap-3">
                        <span class="flex flex-col items-center">
                            <x-icon-dot tone="prep" icon="water" />
                            <span class="{{ $line }}" aria-hidden="true"></span>
                        </span>
                        <div class="min-w-0 flex-1 pb-5">
                            <p class="{{ $when }}">{{ \App\Vault\RecipeGlance::lead($step->lead_time_hours) }}</p>
                            <p class="text-lg font-bold leading-snug break-words">{{ $step->description }}</p>
                        </div>
                    </li>
                @endforeach

                <li class="flex gap-3">
                    <span class="flex flex-col items-center">
                        <x-icon-dot tone="dinner" />
                        <span class="{{ $line }}" aria-hidden="true"></span>
                    </span>
                    <div class="min-w-0 flex-1 pb-5">
                        <p class="{{ $when }}">{{ $effort?->duration() ?? 'On the night' }}</p>
                        <p class="text-lg font-bold leading-snug">Cook</p>
                        @foreach ($whileCooking as $step)
                            <p class="mt-1 flex items-start gap-1.5">
                                <x-icon name="knife" class="mt-1 text-prep" />
                                <span class="min-w-0 break-words">{{ $step->description }}</span>
                            </p>
                        @endforeach

                        @if (count($cookSteps) > 1)
                            {{-- x-fold's small sibling: inside a stop, so no border and no icon circle. --}}
                            <details class="group mt-2 rounded-xl bg-page dark:bg-night-page">
                                <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 rounded-xl px-3 py-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40 [&::-webkit-details-marker]:hidden">
                                    <span class="min-w-0 flex-1">
                                        <span class="font-semibold" data-fold-title>{{ count($cookSteps) }} steps</span>
                                        <span class="block truncate text-sm text-ink-soft group-open:hidden dark:text-night-soft">{{ $cookSteps[0] }}</span>
                                    </span>
                                    <x-icon name="chevron-down" class="text-2xl text-ink-soft transition group-open:rotate-180 dark:text-night-soft" />
                                </summary>
                                <ol class="space-y-2.5 px-3 pb-3 pt-1" data-cook-steps>
                                    @foreach ($cookSteps as $step)
                                        <li class="flex gap-2.5">
                                            <span class="w-5 shrink-0 text-right font-bold tabular-nums">{{ $loop->iteration }}</span>
                                            <span class="min-w-0 leading-snug break-words">{{ $step }}</span>
                                        </li>
                                    @endforeach
                                </ol>
                            </details>
                        @elseif ($cookSteps !== [])
                            <p class="mt-1 leading-snug break-words" data-cook-reminder>{{ $cookSteps[0] }}</p>
                        @endif
                    </div>
                </li>

                <li class="flex gap-3">
                    <x-icon-dot tone="kids" />
                    <div class="min-w-0 flex-1">
                        <p class="{{ $when }}">For the kids</p>
                        @if (filled($recipe->kid_off_ramp))
                            <p class="font-semibold leading-snug break-words whitespace-pre-line">{{ $recipe->kid_off_ramp }}</p>
                        @else
                            <p class="text-ink-soft dark:text-night-soft">No kid off-ramp yet</p>
                        @endif
                    </div>
                </li>
            </ol>
        </x-card>
    </section>

    <section aria-labelledby="ingredients">
        <x-section-title icon="food-variant" id="ingredients">Ingredients</x-section-title>

        <div class="space-y-3">
            @forelse ($cards as $card)
                <x-fold
                    :title="$card->title()"
                    :count="$card->count()"
                    :peek="$card->names()"
                    :tone="$card->toBuy ? 'shop' : 'plain'"
                    :icon="$card->toBuy ? 'cart' : 'eye-outline'"
                    :quiet="! $card->toBuy"
                    :open="$card->opensUnfolded()"
                >
                    @foreach ($card->sections as $section)
                        @if ($section['name'] !== null)
                            <h3 class="px-4 pb-0.5 pt-3 text-sm font-semibold uppercase tracking-wide text-ink-soft dark:text-night-soft">{{ $section['name'] }}</h3>
                        @endif

                        <ul class="divide-y divide-line px-4 py-1 dark:divide-night-line">
                            @foreach ($section['rows'] as $row)
                                <li class="flex items-baseline justify-between gap-3 {{ $card->isLong() ? 'py-1.5' : 'py-2.5' }}">
                                    <span class="min-w-0 break-words">
                                        {{ $row['name'] }}
                                        @if ($row['pack_days'] !== null)
                                            <span class="mt-0.5 flex items-start gap-1 text-sm text-ink-soft dark:text-night-soft">
                                                <x-icon name="call-split" class="mt-0.5 text-prep" />
                                                <span>Splits a bulk pack, keeps {{ $row['pack_days'] }} {{ Str::plural('day', $row['pack_days']) }}</span>
                                            </span>
                                        @endif
                                        @if ($row['guessed'])
                                            <span class="mt-0.5 flex items-start gap-1 text-sm text-ink-soft dark:text-night-soft">
                                                <x-icon name="alert-outline" class="mt-0.5 text-prep" />
                                                <span>Amount guessed</span>
                                            </span>
                                        @endif
                                    </span>
                                    @if ($row['amount'] !== null)
                                        <span class="shrink-0 font-semibold tabular-nums">{{ $row['amount'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endforeach
                </x-fold>
            @empty
                <x-empty-state icon="food-variant">No ingredients yet.</x-empty-state>
            @endforelse

            {{-- A pack with no row of its own: "Ground beef" for a recipe that lists "Lean ground beef" (MM-28). --}}
            @foreach ($otherPacks as $pack => $days)
                <p class="flex items-start gap-2 rounded-xl bg-prep/10 px-3 py-2 text-sm">
                    <x-icon name="call-split" class="mt-0.5 text-base text-prep" />
                    <span>Also splits a pack of {{ $pack }}, keeps {{ $days }} {{ Str::plural('day', $days) }}</span>
                </p>
            @endforeach
        </div>
    </section>

    @if ($site !== null)
        <a
            href="{{ $recipe->source }}"
            target="_blank"
            rel="noopener noreferrer"
            class="flex min-h-14 items-center gap-3 rounded-tile border border-line bg-card px-3 py-2.5 transition hover:border-primary/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 dark:border-night-line dark:bg-night-card"
        >
            <x-icon-dot tone="primary" icon="link-variant" />
            <span class="min-w-0 flex-1">
                <span class="block font-semibold leading-snug break-words">{{ $site }}</span>
                <span class="block {{ $when }}">Where it is from<span class="sr-only">, opens in a new tab</span></span>
            </span>
            <x-icon name="open-in-new" class="text-xl text-ink-soft dark:text-night-soft" />
        </a>
    @elseif (filled($recipe->source))
        <x-tile icon="book-open-page-variant-outline" state="Where it is from">
            <x-slot:title><span class="break-words">{{ $recipe->source }}</span></x-slot:title>
        </x-tile>
    @endif

    <x-button tone="plain" icon="arrow-left" as="a" href="{{ $back }}" wire:navigate data-back>{{ $fromPlan === null ? 'Back to the recipes' : 'Back to the plan' }}</x-button>
</div>
