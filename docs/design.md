# Design: how Milly looks

The visual direction the household chose in MM-30, and the rules a page follows to fit
it. Read it before restyling anything or building a new page. It is linked from
[`docs/decisions.md`](decisions.md) ("What MM-30 decided"), and the demo note with the
before-and-after pictures is [`docs/demos/MM-30.md`](demos/MM-30.md).

**The direction is "Smart home tiles"**: the look of Home Assistant's dashboards, with
food in it. A neutral page, white tiles, a tinted circle around every icon, a row of
badges along the top, section headings with an icon, rounded type, and colour used only
where it means something. Basil green is the brand colour.

The mockups this was chosen from are static HTML in [`design/mockups/`](design/mockups/),
throwaways with made-up data, not pages of the app. Open one in a browser: they follow
the device's dark mode, and `?day` / `?evening` forces one. The pictures are in
[`design/screenshots/`](design/screenshots/).

| | Dashboard (tablet, 1280×800) | Phone (390 px) |
| --- | --- | --- |
| Day | ![](design/screenshots/c-dash-day.jpg) | ![](design/screenshots/c-plan-day.jpg) |
| Evening | ![](design/screenshots/c-dash-eve.jpg) | ![](design/screenshots/c-plan-eve.jpg) |

## What the household said

Asked in MM-30, answered by the household. These come first because everything below
follows from them.

| Question | Answer |
| --- | --- |
| How is the dashboard read? | **Both:** glanced at from across the room, then walked up to for the details. |
| What does the dashboard put first? | **Whatever is needed today:** tonight's dinner *and* what has to be started, thawed or bought today, equally big. |
| Personality? | **Food photos of each recipe.** No mascot, no character. |
| Light or dark? | **Light by day, dark in the evening, following the tablet's or phone's own dark mode.** |
| Where do photos come from? | **Both:** taken on a phone and uploaded, or pasted as a link. |
| Which direction? | **C, "Smart home tiles"** (over A, "Farmhouse kitchen", and B, "Market day"). |
| What do they like about Home Assistant? | The **tiles with coloured icon circles**, the **badge row**, and **everything clean, neutral and in its place**. Not the cyan; the website's **rounded type**, yes. |
| Brand colour? | **Basil.** |
| Do the kids look at the dashboard? | **No**, it is for the two cooks. The kid off-ramp stays one tile on tonight's card. |

## Principles

1. **Colour means something, or it isn't there.** Surfaces are neutral greys and white.
   Each kind of thing has one colour, everywhere: shopping is always blue, prep always
   orange, the freezer always cyan. A tile's icon circle, a badge, a chip and a dot on a
   phone row all use it. Learn it once on the dashboard and the phone reads the same.
2. **Today first.** The dashboard leads with tonight and with today's jobs, side by side.
   The rest of the week is a strip along the bottom.
3. **Everything is a tile:** an icon in a tinted circle (or a photo), a title, a state
   underneath. One shape for a job, a fact, a setting and a night.
4. **Glance, then read.** On the dashboard the title of everything is readable from
   across the room. The detail under it is for whoever walks up.
5. **Food is shown, not named.** Wherever a dish appears, its photo is next to it: big
   on tonight's card, a circle everywhere else. No photo yet means a tinted icon, never a
   grey box.
6. **Quiet days look calm, not broken.** Nothing due gets one calm line ("Nothing due
   today"), not a row of empty boxes.

## Theme tokens (Tailwind v4)

These go into `resources/css/app.css` as written; the mockups carry the same set in
[`design/mockups/c-theme.js`](design/mockups/c-theme.js). Use the names, never the hex
values, in a view.

```css
@theme {
    --font-sans: 'Figtree Variable', 'Figtree', ui-sans-serif, system-ui, sans-serif;

    /* Surfaces and text: neutral, so colour can mean something. */
    --color-page: #f2f4f7;
    --color-card: #ffffff;
    --color-line: #e3e6ea;
    --color-ink: #141a21;
    --color-ink-soft: #5d6773;

    /* The brand: the logo, links, the primary button, focus rings, the current tab. */
    --color-primary: #2f855a;       /* basil */
    --color-primary-deep: #276749;  /* basil text on white, pressed buttons */

    /* What each colour means. */
    --color-dinner: #f4511e;    /* tonight, a dish, effort tier "project" */
    --color-shop: #1e88e5;      /* shopping, the list */
    --color-prep: #fb8c00;      /* prep ahead, soaks, the prep block, a raw split */
    --color-thaw: #00acc1;      /* the freezer stash, thaws */
    --color-kids: #fbc02d;      /* kid off-ramps, kid foods */
    --color-done: #43a047;      /* done, locked, crossed off */
    --color-warn: #e53935;      /* nothing fits, a failure, remove */
    --color-me: #5c6bc0;        /* the cooks: the roles, not the names */
    --color-partner: #ec407a;
    --color-together: #26a69a;

    /* Evening surfaces. The colours above stay the same. */
    --color-night-page: #111418;
    --color-night-card: #1c2026;
    --color-night-line: #2b313a;
    --color-night-ink: #e8ecf1;
    --color-night-soft: #9aa5b1;

    --radius-tile: 0.875rem;
}
```

`app.css` carries more, added in MM-34: `--spacing-tab-bar`, the phone tab bar's
height plus the home-indicator strip, for `bottom-tab-bar` and `pb-tab-bar`; and the
five word colours below (`warn-deep`, `done-deep`, `night-primary`, `night-warn`,
`night-done`).

### Words in colour

The meaning colours are for icons, dots, fills and tints. **As words, most of them fail
WCAG AA (4.5:1)**: on white, warn is 4.2, shop 3.7, done 3.3, dinner, partner and
together 3.0–3.6, and orange, cyan and yellow far less; on their own 15% tint, worse.
So (MM-34 review):

- **Only three meanings are ever written in colour, each through a word token:**

  | Words for | Day | On card / page | Evening | On night-card / night-page |
  | --- | --- | --- | --- | --- |
  | Links, the current tab | `primary-deep` #276749 | 6.73 / 6.10 | `night-primary` #48bb78 | 6.74 / 7.61 |
  | An error, a remove | `warn-deep` #c62828 | 5.62 / 5.10 | `night-warn` #f47c7c | 6.25 / 7.05 |
  | Done | `done-deep` #2e7d32 | 5.13 / 4.65 | `night-done` #66bb6a | 6.92 / 7.81 |

  Written as pairs (`text-warn-deep dark:text-night-warn`), or through
  `Meaning::words()`. The current tab sits on a primary tint: 5.58 by day, 5.75 in the
  evening. The danger button's hover tint keeps warn-deep at 4.88.
- **Every other meaning writes in ink**, and its icon or dot carries the colour.
- **Words on a tint are always ink**, whatever the meaning (`Meaning::onTint()`):
  chips, notices, the confirm panel. Ink is 12–15:1 on any tint; done-deep on done's
  own tint would be 4.38.
- **The soft ink holds on a tint over white** (4.6–5.3 on every meaning's 15% tint), but
  not on the dinner tint over the grey page (4.38): anything on that tint is written in
  full ink. (Tonight's card on the dashboard was, until MM-36 made it a white card.)
- **No dimmed text below the soft ink.** An overdue prep step and a crossed-off line
  are `ink-soft` (5.75 on card), not a fainter shade; the line-through and the word
  "Overdue" say the rest.
- Basil buttons: white on `primary` is 4.54, so the button stays bold and never smaller
  than `text-sm`.

Ratios computed from the hex values (WCAG relative luminance), with tints blended at
their opacity over the surface they sit on.

- **Tints:** an icon circle or a soft tile is the meaning colour at 15% (`bg-prep/15`)
  with the icon at full strength (`text-prep`). The same in the evening.
- **"Low" is prep orange, not red.** Red (`warn`) is kept for something actually wrong:
  nothing fits, a post that failed, a remove.
- **The cooks' colours follow the role.** "Me" is always indigo, whatever name Settings
  gives them.

## Day and evening

- **Dark mode follows the device** (`prefers-color-scheme`), which is Tailwind's default
  `dark:` variant. No toggle, no setting: the household chose the device's own switch,
  so that is where the value lives. Set the tablet's dark mode to come on at sunset or
  at a time. Most tablets can schedule it (a person has to check theirs).
- Every surface class has its `dark:` partner (`bg-card dark:bg-night-card`). The shared
  components (below) carry the pairs, so a page rarely writes one.
- **This changes MM-14's dark-only kiosk.** The dashboard is light by day now. The
  household's reason for dark at night (no glare in the evening) is kept by the device
  switch.

## Type

- **Figtree**, one family, rounded and geometric, for everything. **Self-hosted** from npm
  (`@fontsource-variable/figtree`, bundled by Vite), so the tablet never asks Google for
  a font and works when the internet doesn't. It replaces "Instrument Sans", which
  `app.css` names but nothing ever loaded.
- Weights: 400 body, 600 labels and tile titles, 700 headings, 800 the dish on
  tonight's card.
- **Dashboard sizes (1280×800):** tonight's dish 48 px; clock 36 px; date 30 px; a Today
  tile's title 24 px; its detail and section headings 18–20 px; the week strip 18 px.
  **Nothing under 14 px.**
- **Phone sizes:** page title 24 px; a night's dish 20 px; body 16 px; chips and meta
  12–14 px.
- Numbers that change (the clock, counts) use `tabular-nums`.

## Icons

- **Material Design Icons**, the set Home Assistant uses, self-hosted from npm (`@mdi/font`,
  bundled by Vite), so the same rule as the font: nothing from the internet at home.
- One icon per meaning, used everywhere:

| Thing | Icon | Colour |
| --- | --- | --- |
| Tonight, a dish | `silverware-fork-knife` | dinner |
| Shopping, the list | `cart`, `format-list-checks` | shop |
| Soak / prep step | `water` | prep |
| Prep block, project | `knife` | prep |
| Raw split | `call-split` | prep |
| Thaw, freezer | `snowflake-melt`, `snowflake` | thaw |
| Kids | `human-child` | kids |
| Cook | `account` (one), `account-multiple` (together) | me / partner / together |
| Time | `timer-outline`; 15-min chaos `lightning-bolt` | ink-soft, or dinner for a project |
| Health rating (MM-46) | `leaf` healthy, `scale-balance` medium, `hamburger` unhealthy, `help-circle-outline` not rated yet; always with the word. A row on `/recipes` has the word alone (MM-42). On a night of `/plan`, `hamburger` leads the warning about unhealthy dinners in a row (MM-49) | ink-soft; prep on that warning, a caution |
| Lock / change / re-roll | `lock`, `swap-horizontal`, `dice-5-outline` | ink-soft; done when locked |
| Done | `check` | done |

## Shape and spacing

- **Radius:** tiles and cards `rounded-tile` (14 px); badges, chips, buttons and the
  segmented control fully round (`rounded-full`); photos in rows are circles.
- **Borders, not shadows:** a 1 px `line` border on every card and tile. The only
  shadow is on the phone's sticky action bar.
- **Dashboard:** `px-6 py-4` around the page, `gap-5` between columns, `gap-2` between
  tiles. One screen, never scrolls (unchanged from MM-14).
- **Phone:** `px-4` page edges, `gap-3` to `gap-4` between cards. **Every tap target
  at least 44 px** (the existing rule; the icon buttons on a night are 48 px).

## Components

Each is a Blade component in `resources/views/components/`, so pages compose them
rather than repeat classes. MM-34 built the shared ones and picked their names; the
table under this list is what exists and how to call it.

- **`x-card`:** white (night-card) with a line border and `rounded-tile`. The box
  everything sits in.
- **`x-tile`:** a card laid out as icon circle (or photo), title, state. Props: icon,
  meaning colour, title, state, optional `strong` (the tinted, bordered version used for
  "do this next": the shop tile on the dashboard).
- **`x-icon-dot`:** the tinted circle with an MDI icon. Sizes 36 / 40 / 48 px.
- **`x-badge`:** a white pill with a coloured icon and a short fact ("Shop in 19 min",
  "Freezer 5 · 1 low"). The dashboard's top row and the phone's scrolling row.
- **`x-chip`:** a small tinted pill for a fact about a night or recipe (the cook, the
  time, "Locked").
- **`x-section-title`:** icon plus a soft heading, above a group of tiles.
- **Buttons** (restyles today's `x-button`):
  - *primary:* basil, white text, round. One per screen at most ("Add", "Save", "Go to
    the list");
  - *secondary:* plain text and icon in `ink-soft`, inside a card's button row;
  - *danger:* `warn` text, only inside an editor and behind the existing confirm panel.
    **"Remove" leaves the list rows** and moves into each editor.
- **Segmented control:** two or three round options in a white pill ("Cooking now" /
  "Next shop" on `/plan`).
- **List row:** photo or icon circle, title, one meta line, chevron. The whole row is the
  link. Used by `/recipes`, `/kitchen`, `/kid-foods`.
- **Settings row:** icon circle, label, value or control, inside a grouped card (as in
  Home Assistant's settings).
- **Sticky action bar (phone):** a dark `ink` bar above the tab bar with one primary
  button ("0 of 28 crossed off · Go to the list", "Save").
- **App shell (phone pages):** a slim app bar (logo and page title, an optional primary
  action), and a **bottom tab bar**: Plan, Recipes, Kitchen, Kid foods, Settings, each
  with its icon, the current one in a basil pill. It replaces today's navigation, which
  wraps onto two lines on a phone. **The Dashboard link leaves the phone tab bar**; it
  stays in the top navigation on a wide screen.

### Components: what MM-34 built

A meaning is passed as `tone` (`dinner`, `shop`, `prep`, `thaw`, `kids`, `done`, `warn`,
`me`, `partner`, `together`, `primary`, `plain`), never as a colour. The classes and the
default icon for each come from **`App\View\Meaning`**; `Meaning::forCook($cook)` gives a
night's cook their role colour. An unknown tone shows as `plain` grey, not an error.

| Component | What it is | Call it like this |
| --- | --- | --- |
| `x-icon` | One MDI icon; decoration unless it has a `label` | `<x-icon name="cart" class="text-shop" />` |
| `x-icon-dot` | The tinted circle with an icon; `size` 36 / 40 / 48 / 56 | `<x-icon-dot tone="thaw" icon="snowflake" size="48" />` |
| `x-card` | The box: card surface, line border, `rounded-tile`; `as`, `:padded="false"` | `<x-card as="article">…</x-card>` |
| `x-tile` | Icon circle (or a `media` slot), title, state; `strong`; `href` makes it a link with a chevron (then no control in its slot) | `<x-tile tone="prep" title="Soak the beans" state="by 9:00 pm" />` |
| `x-badge` | A card-coloured pill, coloured icon (`:icon="false"` for none), short fact | `<x-badge tone="shop" icon="cart">Shop Sun 10:00 am</x-badge>` |
| `x-chip` | A small tinted pill; `dot` for the colour's dot, `:icon="false"` for none; `size` xs (default) / sm / lg | `<x-chip tone="done" icon="lock">Locked</x-chip>` |
| `x-section-title` | Icon plus a soft heading above a group | `<x-section-title icon="calendar-week">The nights</x-section-title>` |
| `x-notice` | A line the page says: tint, icon, words in ink; `compact` under a field | `<x-notice tone="warn" role="alert">Nothing was saved.</x-notice>` |
| `x-button` | `primary`, `secondary`, `plain`, `danger`; `icon`; `as="a"`; `:block="false"`; `shape="cell"` fills a cell of a card's own button row, 48 px (MM-37); `words="primary"`, `"done"` or `"warn"` writes a `plain` button's words in that word colour, anything else stays soft ink (MM-37) | `<x-button tone="primary" icon="plus">Add</x-button>`, `<x-button tone="plain" shape="cell" words="primary" icon="dice-5-outline">Re-roll</x-button>` |
| `x-action-bar` | The sticky dark bar above the tab bar; `icon`, `message` slot, buttons in the slot | the plan page's list bar |
| `x-save-bar` | A form's Save, in an `x-action-bar` | `<x-save-bar label="Save settings" />` |
| `x-confirm-panel` | The inline "are you sure?"; `tone` warn (default, a remove) or done | `<x-confirm-panel :title="…" tone="done">` |
| `x-empty-state` | One calm dashed line with an icon | `<x-empty-state>No recipes yet.</x-empty-state>` |
| `x-page-heading` | The page's title and what it is for; hands the title to the app bar | `<x-page-heading title="Plan" description="…" />` |
| `x-settings-section` | A grouped card with a title; optional `icon` and `tone` beside it | `<x-settings-section title="The week" icon="calendar-week">` |
| `x-folding-section` | The same card, opening and closing from its top (MM-50), for the recipe editor: `open`, a `peek` line while it is shut, and `errors-in`, the fields that open it when a save is refused | `<x-folding-section title="Upstream prep" icon="water" tone="prep" :peek="$peek" :errors-in="['prepSteps.*']">` |
| `x-form.suggest` | A text box with a list to pick from (MM-50): the store section of an ingredient. Tapped, it shows the whole list with the current one ticked; typing narrows it, and any word may be typed. Instead of a `<datalist>`, which offers nothing once the box is filled | `<x-form.suggest field="ingredients.0.store_section" label="Store section" :value="$section" :options="$sections" />` |
| `x-form.*` | `input`, `select`, `textarea`, `checkbox`, `error`, `notices`, restyled; contracts unchanged. `input` and `select` take `bare` (the control alone, for `x-settings-row`), `select` takes `chip="<tone>"` (a 16 px round tinted chip: the week on `/settings`) (MM-38) | as before (MM-4) |
| `x-recipe-photo` | A dish's photo (MM-35): a circle (`size` 36 / 40 / 48 / 56, the small square file) or `size="card"` (4:3, the large file). No photo: an `x-icon-dot` in dinner for a circle, a dinner-tinted 4:3 tile with the fork and knife for the card. `initials` puts the dish's letters in the circle instead of the icon, for a list where every row would have the same one (MM-42). `url` is `Recipe::photoUrl()` / `photoUrl('large')`, null when there is none | `<x-recipe-photo :url="$recipe->photoUrl()" :alt="$recipe->name" />`, `<x-recipe-photo size="card" :url="$recipe->photoUrl('large')" :alt="$recipe->name" />` |
| `x-navigation` | The tab bar on a phone, the row in the app bar from `sm` | in `layouts/app.blade.php` |
| `x-list-row` | A list row (MM-38): photo or icon circle, title, `meta` line, chevron; the whole row is one link (`href`) or one button. With `expanded` it opens in place to its editor (the default slot) under it; `trailing` sits beside it, outside the link ("Bring back"), or under it on a phone with `trailing-below`; `aside` is a column before the chevron; `dense` is 8 px less tall (these three MM-42); `wire:key`/`id` go on the row | `<x-list-row :href="route('recipes.show', $r)" wire:navigate :title="$r->name"><x-slot:media>…</x-slot:media><x-slot:meta>…</x-slot:meta></x-list-row>` |
| `x-recipe-row` | A recipe's row on `/recipes`, in the vault and out of it (MM-42, "The recipe card" below): an `x-list-row` with the photo or initials, the name, the rating with the prep and bulk pack icons, and the time over the cook. `cook` is the household's name for who can cook it | `<x-recipe-row :recipe="$recipe" :cook="$cookLabels[$recipe->cookable_by->value]" wire:key="recipe-{{ $recipe->id }}" />` |
| `x-row-group` | A section title with its icon, a line on what it is for, and one card of rows divided by lines (MM-38). Slots: `before` (a summary, an error), `empty` (no rows), `footer` (the group's "Add") | `<x-row-group title="In the vault" icon="book-open-variant" :description="…">…rows…</x-row-group>` |
| `x-settings-row` | A settings row (MM-38): icon circle, label, the control at the end (`width`, `w-36`) or under it (`stacked`); its hint and error across the row. Give the control `bare` | `<x-settings-row field="dinnerTime" label="Dinner" icon="silverware-fork-knife" tone="dinner"><x-form.input bare field="dinnerTime" type="time" :value="$dinnerTime" /></x-settings-row>` |
| `x-fold` | A card that folds (MM-41): icon circle, title, `count`, chevron, and one `peek` line of what is inside while it is shut. `open` is how the page opens. `tone="shop"` has the blue border and top; `quiet` is grey, on the page's own colour. The browser's own `<details>`, 56 px tall, no script. The cooking steps on the recipe card (MM-50) are a smaller one written in place: no border, no icon circle, at least 48 px | `<x-fold title="To buy" :count="16" tone="shop" :peek="$names" open>…rows…</x-fold>` |
| `x-segmented` | The segmented control (MM-37): two or three round options in a card-coloured pill, the current one basil. `label`; `as="nav"` when the options switch what the page shows (the current one gets `aria-current`), otherwise a labelled `role="group"` whose options each say `aria-pressed` true or false; `columns` 2 / 3. Options are `x-segmented.option`: `current`, a `detail` slot for a smaller second line, at least 44 px | `<x-segmented label="Shopping window" as="nav"><x-segmented.option :current="$open" wire:click="show('…')">Next shop<x-slot:detail>Mon 12 Jan to Wed 14 Jan</x-slot:detail></x-segmented.option>…</x-segmented>` |

Notes from building them:

- **Secondary is two tones.** The design's "secondary" (soft words and an icon, no
  border) is `tone="plain"`, for a card's own row of actions (Lock · Change · Re-roll,
  MM-37). Today's pages stack full-width buttons, where borderless words would not read
  as buttons, so `secondary` is a card-coloured pill with a line border.
- **The app bar's title** is the page heading's (`x-page-heading` fills the
  `app-bar-title` section), so an editor says "Edit Chili". A page that wants its one
  primary action in the bar (MM-38's "Add" on `/recipes`) fills `app-bar-action`,
  inside its root element:
  `@section('app-bar-action')<x-button tone="primary" icon="plus" as="a" href="{{ route('recipes.new') }}" wire:navigate :block="false">Add</x-button>@endsection`.
- **Both app-bar sections are rendered once, outside the Livewire component.** So the
  action must be a **link** (`as="a" href wire:navigate`): a `wire:click` there reaches
  no component. And the title does not follow a re-render: it is the one the page
  opened with. The editors go back to their list when a save works, so a renamed
  recipe never stays under its old name; while a name is being typed, or after a save
  that failed, the heading on the page shows the new name and the bar the old one.
- **The tab bar is the same `<nav>` as the wide-screen row**, fixed to the bottom below
  `sm`. Pages leave room with the layout's `pb-tab-bar`; anything sticky at the bottom
  uses `bottom-tab-bar sm:bottom-0` (`x-action-bar` does), or it hides behind the bar.
  From `sm` to `md` the row shows icons only (six names do not fit); from `lg` the app
  name shows beside the logo.
- **Words in colour** follow "Words in colour" above: ink on every tint, and only links,
  errors and "done" in colour, through the word tokens.
- **Layers:** the tab bar lives inside the sticky app bar (`z-20`), so it paints in that
  layer. Anything sticky at the bottom of a page stays below it: `x-action-bar` is
  `z-10`.
- **A phone on its side:** the layout asks for the whole screen (`viewport-fit=cover`),
  so the body pads itself by the left and right safe areas, and the fixed tab bar pads
  itself (bottom too).
- **Every part in the design's list is built now:** the segmented control (MM-37, below)
  and the list row and the settings row (MM-38, below).

### Components: what MM-37 added

- **`x-segmented`** (in the table above), for `/plan`'s two shops; MM-38 may reuse it.
  The name is `text-sm` bold; the `detail` line is **12 px semibold, the one exception
  to "white on basil never smaller than `text-sm`"**: two windows' dates ("Mon 14 Dec to
  Wed 16 Dec") do not fit side by side on a 390 px phone at 14 px. It is still 4.54:1,
  which meets AA at any size. Narrower than 390 px it wraps in balanced halves.
- **`x-button shape="cell"`**: one button of a card's own row, filling its grid cell,
  48 px tall, with tile corners instead of a pill. `/plan`'s Lock · Change · Re-roll is
  `<div class="grid grid-cols-3 gap-1 border-t p-1">` with three of them.
- **`x-button words="primary|done|warn"`** writes a `plain` button's words (and icon)
  in one of the three colours words may have: Re-roll in basil, Unlock in done green,
  as in the mockup. Any other value is ignored and the words stay soft ink. A greyed-out button is the `disabled` attribute
  (Re-roll on a locked night), which `x-button` already fades.
- **What a night looks like comes from `App\Review\NightCard`**: `cookTone()` /
  `cookIcon()` (the role's colour; nobody is grey with `account-off-outline`),
  `timeTone()` / `timeIcon()` (dinner for a 60-minute project, a lightning bolt for
  15-minute chaos, otherwise a grey timer), `dishTone()` / `dishIcon()` for the circle
  when it is not a recipe (a freezer meal is thaw and `snowflake`, a night off grey
  `food-off-outline`, "Nothing fits" warn), and `chips()` (Cooked and Locked done,
  "Just this date" grey `calendar-edit`, "Out of the vault" prep `archive-outline`).
  MM-36 can use the same for the dashboard's nights.
- **A tinted line** (a soak, a raw split) is `rounded-xl bg-prep/10 px-3 py-2` with the
  icon in `text-prep` and the words in ink: `water` for something to start ahead,
  `call-split` for the split.
- **A list that is ticked at the fridge:** each store section is an `x-card` (no padding,
  `overflow-hidden`) with its rows divided; a row is the whole `<label>`, 56 px tall,
  the box 28 px (`accent-done`). A crossed-off row is tinted `bg-done/10`, its words
  `ink-soft` with a line through and a done-green check at the end.

### Components: what MM-36 added

All additive: without the new props each draws exactly what it did.

| Component | Added | Call it like this |
| --- | --- | --- |
| `x-tile` | `scale`: `sm` (default, the phone), `md` 18 px title, `lg` 20 px, `xl` 24 px with an 18 px state, for a screen read from across a room. `title` and `state` can be slots, for words with their own colour or clamp | `<x-tile scale="xl" size="48" tone="prep" icon="water" title="Soak the beans" state="Start by 6:00 pm" />` |
| `x-badge` | `size="lg"` (18 px); `shrink` lets it give up width and end in "…" in a full row | `<x-badge tone="shop" icon="cart" size="lg" shrink>Shop in 19 min</x-badge>` |
| `x-section-title` | `tone` colours the icon (the words stay soft); `size="lg"` (20 px) | `<x-section-title icon="calendar-check" tone="primary" size="lg">Today</x-section-title>` |
| `x-icon-dot` | `solid`: the colour as the fill and the icon white, for the one "do this next" tile. Not for kids or prep, where white is under 3:1 | `<x-icon-dot tone="shop" icon="cart" size="48" solid />` |

### Components: what MM-38 built

- **`x-list-row` is the one row** on `/recipes`, `/kitchen`, `/kid-foods` and the bulk
  ingredients page: a 48 px icon circle (56 px photo on `/recipes`), the title at 18 px
  bold, a meta line of short facts, each with its own dot or icon instead of "·"
  separators (they dangle when a phone wraps the line), and a chevron. It is at least
  44 px (`min-h-11`, as `PhoneLayoutTest` asks of every button) and 72 px with its circle.
- **Two kinds of row, one shape.** Where a thing has its own page (a recipe, a kitchen
  project), the row is a link to it, chevron right. Where a short list is edited in place
  with one save for the lot (the freezer stash, kid foods, bulk ingredients), the row is
  a button that opens its fields under it, chevron down / up, `aria-expanded`. A closed
  row's fields stay on the page (hidden), so the one save still takes every row. A row
  nobody has saved yet, a row being asked about, and a row with an error from the last
  save are always open, so a message is never folded away (`EditsRows::isOpen()`).
- **Remove is in the editor.** No list row carries Remove any more: it is the last card
  of the recipe and project editors ("Remove it" / "Delete it", the `warn` icon circle,
  then the same confirm panel as before), and the last thing in an opened stash, kid
  food or bulk ingredient row. "Bring back" stays on a retired row, beside it
  (`trailing`), because it only ever adds back.
- **`x-row-group` is how every list and every settings group is laid out:** section
  title outside the card, as in the mockups, then the card. The editors keep
  `x-settings-section` (a card with its title inside), with an icon circle each.
- **`x-settings-row` holds a field in a row.** The label is the row's, so the control is
  passed `bare`; long hints sit under the label across the row rather than under a
  narrow control. The time zone and the Slack channel are `stacked`. A checkbox row has
  no label: the checkbox labels itself.
- **The week is a row per night**: the day's short name, the cook as a chip in their
  colour (`select chip`, recoloured by Alpine as soon as the cook is changed, before the
  save) and the time as a grey chip. The time chip says "15 min", "30 min", "60+ min"
  (`Settings::weekTimeOptions()`), the same tiers, so a night fits on one line of a
  phone; everywhere else the tiers keep their names.
- **Filter chips on `/recipes`** are 44 px pills (`aria-pressed`): off is a card pill
  with a line border, on is basil with white bold words (4.54:1, as the primary button).
  The cooks' chips carry the cook's dot; "15 min" the lightning bolt in dinner, "Splits
  a bulk pack" the split icon in prep.
- **Words in colour stay three:** a link's word is `primary-deep` / `night-primary`; Remove is `warn-deep` / `night-warn` through
  `x-button tone="danger"`; everything else on a row is ink or soft ink.

## Photos

- **One photo per recipe**, uploaded from a phone or pasted as a link. A link is
  **downloaded once on save**, so a recipe site going away never leaves a broken picture
  on the tablet. Stored on the machine at home, resized for the two sizes used (a large
  one for tonight's card, a small circle for rows). **The photos go in the backup**:
  MM-10's nightly backup is the database alone, so the photos ticket adds the files.
- Frozen stash meals and kitchen projects can have one too, later; until then they use
  their icon.
- **No photo:** a tinted icon circle in the dish's place (dinner colour); on the rows of
  `/recipes`, the dish's initials in it (MM-42). A photo is added in the recipe's editor.
- **Built in MM-35:** the photo card on the recipe's edit page, and `x-recipe-photo` (in the
  components table above), which MM-36 to MM-38 use wherever a dish appears.
  `/plan` uses it at 56 px on every night with a recipe (MM-37); a freezer meal, a night
  off and "Nothing fits" keep their own tinted icon. The files are
  `Recipe::photoUrl()` (small, square) and `photoUrl('large')`; the details are in
  `docs/decisions.md`, "What MM-35 added".

## The kitchen dashboard

What it puts first, and where, at 1280×800, light by day, dark by the tablet's switch:

1. **Top bar:** the Milly logo (basil tile), the date, **the badges** (the next shop
   with a countdown on the day, the next prep block, the freezer count and how many are
   low), the clock.
2. **Left, seven twelfths: Tonight.** One picture card: the photo, the dish at 48 px,
   then fact tiles: the cook (in their colour), the time, and a raw split if there is
   one; then the kids' tile. A night off or "Nothing fits" keeps today's wording, with
   a tinted icon in place of the photo.
3. **Right, five twelfths: Today, then Tomorrow.** One tile per job due **today**, in
   time order: the shop if it is today (the strong tile, until it is done), a soak or
   prep step, a thaw, the prep block if it is tonight, and the projects on it. Then a
   "Tomorrow" heading with tomorrow's jobs, smaller. Nothing due: one calm tile.
   Overflow keeps MM-14's "and N more".
4. **Bottom: This week.** One row of tiles, the nights after tonight, each a photo
   circle, the dish, the day and the cook's dot, with a blue shop tile where the next
   shop falls.

Still nothing to tap (bar one small Settings button at the end of Today's heading,
added later so the tablet has a way back to Settings; not in the header, whose badges
use all of its width), still one screen, still the same words as `/plan` and Slack
(MM-14's rules hold); only how it looks changes.

**Built in MM-36** ([demo](demos/MM-36.md), the details in `decisions.md`, "What MM-36
added"). Where it settled what the plan above left open:

- **Sizes:** badges 18 px (`x-badge size="lg"`), section headings 20 px
  (`x-section-title size="lg"`), a Today tile's title 24 px and its state 18 px
  (`x-tile scale="xl"`), Tomorrow's 20 / 16 px (`scale="lg"`), tonight's facts and the
  week strip 18 / 14 px (`scale="md"`). Today's strong shop tile has the solid blue
  circle (`x-icon-dot solid`).
- **Tonight's card** is white, with the photo inset at the top (`x-recipe-photo
  size="card"`, stretched to the height left over) and the facts as two tiles, the cook
  and the time; the raw split and the kids' line are rows below them, each with its icon.
- **The badge row** says times short ("Prep block Mon 8 pm"); the shop and prep badges
  end in "…" before the clock is pushed off a narrow day.
- **A quiet day** is one tile with `coffee-outline`: "Nothing due today".
- **A full column** keeps today first: a shop gone by or a project done gives up its
  place before anything still to do (`Job::fitting()`).
- **The strip's shop tile** is a narrow blue tile, "Shop / Wed 5:30 pm", and only the
  next shop gets one.

## The phone pages

- **`/plan`:** the segmented control for the two shops, a badge row (the shop, items to
  buy, projects), then one card per night: photo circle, the day, the dish, chips for the
  cook and the time ("Locked" when it is), a tinted line for a soak or a raw split, the
  kids line, and a row of three labelled icon buttons: **Lock · Change · Re-roll**. The
  grocery list keeps its sticky bar. A night whose dinner is one unhealthy dinner in a row
  too many says so first under the dish, in a compact prep `x-notice` (MM-49).
- **`/recipes`:** an "Add" button in the app bar, a search field, filter chips (who can
  cook it, 15 min, splits a bulk pack), and the vault as list rows with photos. Tap a
  row to open the recipe's card (MM-41, below); it opened the editor until then. Built in MM-38; the recipe-file upload (MM-29) stays above the search.
- **`/settings`:** grouped cards of settings rows. The week is a row per night with
  the cook as a chip in their colour and the time as a second chip. Save stays a sticky
  bar.
- `/kitchen`, `/kid-foods` and the editors follow the same parts.

## The recipe card

What tapping a recipe opens (`/recipes/{recipe}`, MM-41), on `/recipes` and on `/plan`. To
read, with nothing to fill in; the editor is behind **Edit** in the app bar. The mockup is
[`design/mockups/recipe-card.html`](design/mockups/recipe-card.html), and **round 2 at the
top of it is the pick**.

| Day | Evening |
| --- | --- |
| ![](design/screenshots/recipe-card-round-2-day.jpg) | ![](design/screenshots/recipe-card-round-2-eve.jpg) |

What the household said, in order:

| Asked | Answer |
| --- | --- |
| Which of three layouts? | **3, "By the clock"**, with its rows, over 1 ("Tonight's card") and 2 ("Big photo") |
| What would you change? | **The bigger photo** from layout 2 |
| Cooking instructions? | **Yes, store them, even as a vague reminder.** Built in MM-50. They go under "Cook": folded, with the first step peeking, or one plain line for a reminder. Seen in the preview and approved |
| Long recipes? | **Let parts fold**: the cooking steps, and the ingredients. Tried with a curry of 30 ingredients, split into spices, produce, meat |
| Anything unclear? | **"To buy" and "Check you have" need to be plainly apart** |
| Does a dish on `/plan` open it too? | **Yes** |

From the top:

1. **The photo**, 4:3 and edge to edge on a phone, with the name card over its bottom edge.
   No photo: no empty box, just the fork and knife circle beside the name.
2. **The facts as chips**: who can cook it, the time, and last **the health rating**
   (MM-46): a plain chip with its icon and the word, or "Not rated yet". What a recipe
   file left to check says "to check" instead of a guess.
3. **How it goes**, a line of stops in the order they happen: what to start ahead, longest
   lead first (`water`, prep); Cook, with what is done while cooking under it (`knife`),
   then how to cook it (MM-50): two or more steps are a grey fold, shut, with "8 steps" and
   the first one peeking, and numbered once open; a single line is a plain reminder;
   For the kids. With nothing filled in there are still two stops, so it never looks broken.
4. **The ingredients as two `x-fold` cards.** *To buy* is the shop blue; *Check you have* is
   grey and quiet. To buy opens unfolded unless it is longer than 8; Check you have opens
   folded, with the names showing. A list longer than 8 is split by store section, in the
   household's walk. A bulk pack is marked on its own ingredient.
5. **Where it is from**, a link when it is a web address.

A recipe waiting to be checked has a prep-orange notice with the page's one primary button,
"Edit and check it". A retired one has a grey notice.

**The rows on `/recipes` that go with it are layout 3's** (`x-recipe-row`, built in MM-42): a
56 px photo circle, the name, the rating under it with small icons for prep and bulk packs,
and the time over the cook in a column down the right. **No photo is the dish's initials** on
the dinner tint ("QP"), not the same fork and knife on every row. That changes principle 5's
"tinted icon" for these rows only.

- **The rating is the word alone**, as in the mockup, so the only icons on the line are the
  two that mean something to do. Those two have no words, so each is labelled for a screen
  reader ("2 prep steps", "Splits a bulk pack: Ground beef").
- **To check** is a prep-orange line under the rating. A phone shows the two words; from
  `sm` there is room for what to check. What the file didn't know says "Time?" or "Cook?"
  in the column, never the stand-in.
- **Out of the vault** is the same row. "Bring back" is under it on a phone and beside it
  from `sm`.
- **Not on the row, because the pick leaves them out:** "no kid off-ramp yet" and "Add a
  photo". The card says the first; a photo is added in the editor.

## The tickets that build it

In this order. Each restyles; none changes what a page does, except where its ticket
says so (photos, search on `/recipes`, where Remove sits).

1. **MM-34** the theme: tokens, Figtree, icons, day/evening, the shared components, the
   phone shell with the tab bar.
2. **MM-35** recipe photos: upload or link, stored at home, in the backup. Can run beside
   MM-34.
3. **MM-36** the kitchen dashboard.
4. **MM-37** `/plan` and the grocery list.
5. **MM-38** `/recipes`, `/kitchen`, `/kid-foods`, `/settings` and the editors.

## What was not chosen

Recorded so nobody re-proposes it by accident. Mockups and pictures are kept beside C's.

- **A, "Farmhouse kitchen":** warm paper, tomato and sage, a serif (Fraunces) for dish
  names, photo cards.
- **B, "Market day":** ink outlines, hard offset shadows, chunky type (Bricolage
  Grotesque), a loud colour per cook, today's jobs as tickets.
- **Cyan, paprika and plum** as the brand colour (see `c-phones.html?v=brands`).
