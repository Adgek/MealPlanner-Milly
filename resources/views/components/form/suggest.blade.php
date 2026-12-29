{{--
    A labelled text box with a list to pick from (MM-50): the store section of an
    ingredient. Any word may be typed; the list only saves the typing and the typo.

        <x-form.suggest field="ingredients.0.store_section" label="Store section"
            :value="$section" :options="$sections" placeholder="Produce, Meat, Dairy…" />

    Instead of a <datalist>, which only offers what matches the words already in the
    box: a filled box offered nothing. Tapping the box or its arrow shows the whole
    list, with the current one ticked; typing narrows it. Arrow keys, Enter and Escape
    work. The rest is in resources/js/app.js. The same contract as x-form.input.
--}}
@props([
    'field',
    'label',
    'options' => [],
    'value' => '',
])

@php($id = str_replace(['.', '*'], '-', $field))

<div
    x-data="suggest(@js(array_values($options)))"
    x-on:click.outside="hide()"
    x-on:focusout="if ($event.relatedTarget && ! $el.contains($event.relatedTarget)) hide()"
>
    <label for="{{ $id }}" class="block text-sm font-semibold text-ink dark:text-night-ink">{{ $label }}</label>

    <div class="relative mt-1">
        <x-form.input
            bare
            :field="$field"
            :value="$value"
            autocomplete="off"
            role="combobox"
            aria-autocomplete="list"
            aria-expanded="false"
            aria-controls="{{ $id }}-list"
            x-ref="box"
            x-bind:aria-expanded="open.toString()"
            x-bind:aria-activedescendant="open && active >= 0 ? '{{ $id }}-option-' + active : null"
            x-on:click="show()"
            x-on:input="type()"
            x-on:keydown.arrow-down.prevent="move(1)"
            x-on:keydown.arrow-up.prevent="move(-1)"
            x-on:keydown.enter="enter($event)"
            x-on:keydown.escape="hide()"
            {{ $attributes->class(['pr-12']) }}
        />

        <button
            type="button"
            tabindex="-1"
            x-on:click="toggle()"
            class="absolute inset-y-0 right-0 grid min-h-11 w-11 place-items-center rounded-r-xl text-2xl text-ink-soft focus:outline-none dark:text-night-soft"
        >
            <x-icon name="chevron-down" />
            <span class="sr-only">Show the list: {{ $label }}</span>
        </button>

        {{-- Clear of the save bar and the tab bar when it scrolls into view. --}}
        <ul
            id="{{ $id }}-list"
            x-ref="list"
            x-show="open"
            style="display: none"
            role="listbox"
            aria-label="{{ $label }}"
            class="absolute inset-x-0 top-full z-[5] mt-1 max-h-64 scroll-mb-56 overflow-y-auto rounded-xl border border-line bg-card py-1 shadow-lg dark:border-night-line dark:bg-night-card"
        >
            <template x-for="(option, index) in shown" x-bind:key="option">
                <li
                    role="option"
                    x-bind:id="'{{ $id }}-option-' + index"
                    x-bind:aria-selected="chosen(option).toString()"
                    x-bind:data-active="active === index ? '' : null"
                    x-bind:class="active === index && 'bg-ink/5 dark:bg-night-ink/10'"
                    x-on:mousedown.prevent
                    x-on:click="pick(option)"
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-3 py-2 text-base hover:bg-ink/5 dark:hover:bg-night-ink/10"
                >
                    <span class="min-w-0 break-words" x-text="option"></span>
                    <span x-show="chosen(option)"><x-icon name="check" class="text-xl text-primary" /></span>
                </li>
            </template>
        </ul>
    </div>

    <x-form.error :field="$field" :id="$id.'-error'" />
</div>
