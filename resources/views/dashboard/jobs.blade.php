{{--
    One column of the kitchen dashboard's jobs (MM-36): "Today" or "Tomorrow".

    @include('dashboard.jobs', ['jobs' => $board->todayJobs, 'limit' => 4, 'scale' => 'xl', 'roomy' => true, 'quiet' => KitchenBoard::quietDay('today')])

    A tile per App\Dashboard\Job, in the time order the board put them in. The strong
    one (today's shop, before its time) has the solid circle. A start gone by is in the
    soft ink and says "Overdue" (MM-27); a project that is done says so in done's words.
    One line for the title and one for the state, unless the column is `roomy`: then
    two each ("Move Frozen minestrone from the freezer to the fridge"). So the
    column's height is known and Tomorrow is never pushed off the screen. Past the limit,
    Job::fitting() chooses (what is behind us gives up its place first), then
    "and N more". Nothing at all: one calm tile, not empty boxes
    (docs/design.md, principle 6).
--}}
@php($shown = \App\Dashboard\Job::fitting($jobs, $limit))

<ul class="space-y-2">
    @forelse ($shown as $job)
        <li @if ($job->overdue) data-overdue @endif @if ($job->strong) data-strong @endif>
            <x-tile :scale="$scale" :tone="$job->tone" :icon="$job->icon" :strong="$job->strong" size="48">
                @if ($job->strong)
                    <x-slot:media>
                        <x-icon-dot :tone="$job->tone" :icon="$job->icon" size="48" solid />
                    </x-slot:media>
                @endif

                <x-slot:title>
                    <span @class([$roomy ? 'line-clamp-2' : 'line-clamp-1', 'text-ink-soft dark:text-night-soft' => $job->overdue])>{{ $job->title }}</span>
                </x-slot:title>

                @if ($job->state !== null)
                    <x-slot:state>
                        @if ($job->done)
                            <span class="font-semibold text-done-deep dark:text-night-done"><x-icon name="check" /> {{ $job->state }}</span>
                        @else
                            <span @class([$roomy ? 'line-clamp-2' : 'line-clamp-1'])>{{ $job->state }}</span>
                        @endif
                    </x-slot:state>
                @endif
            </x-tile>
        </li>
    @empty
        <li>
            <x-tile :scale="$scale" icon="coffee-outline" size="48" :title="$quiet[0]" :state="$quiet[1]" data-quiet />
        </li>
    @endforelse
</ul>

@if (count($jobs) > count($shown))
    <p class="mt-1.5 text-lg text-ink-soft dark:text-night-soft">and {{ count($jobs) - count($shown) }} more</p>
@endif
