// Livewire brings Alpine; what the pages add to it is registered here.
document.addEventListener('alpine:init', () => {
    /*
     * x-form.suggest (MM-50): a text box with a list to pick from. The browser's own
     * <datalist> only offers what matches the words already in the box, so a filled box
     * offered nothing. This one opens with the whole list, and narrows it only while
     * somebody types. Any other word can still be typed.
     */
    window.Alpine.data('suggest', (options) => ({
        options,
        open: false,
        typed: null,
        active: -1,

        get shown() {
            const words = (this.typed ?? '').trim().toLowerCase();

            return words === '' ? this.options : this.options.filter((option) => option.toLowerCase().includes(words));
        },

        chosen(option) {
            return option.toLowerCase() === this.$refs.box.value.trim().toLowerCase();
        },

        show() {
            if (this.open) return;

            this.typed = null;
            this.active = this.options.findIndex((option) => this.chosen(option));
            this.open = this.options.length > 0;
            this.reveal();
        },

        hide() {
            this.open = false;
            this.active = -1;
        },

        toggle() {
            this.open ? this.hide() : this.show();
        },

        type() {
            this.typed = this.$refs.box.value;
            this.active = -1;
            this.open = this.shown.length > 0;
        },

        move(by) {
            if (! this.open) return this.show();

            this.active = (this.active + by + this.shown.length) % this.shown.length;
            this.reveal();
        },

        pick(option) {
            this.$refs.box.value = option;
            // Livewire hears a pick as it hears typing. Plain events: it would take a
            // CustomEvent's detail for the value. Hidden after, so type() can't reopen it.
            this.$refs.box.dispatchEvent(new Event('input', { bubbles: true }));
            this.$refs.box.dispatchEvent(new Event('change', { bubbles: true }));
            this.hide();
        },

        enter(event) {
            if (! this.open || this.active < 0) return this.hide();

            event.preventDefault();
            this.pick(this.shown[this.active]);
        },

        reveal() {
            this.$nextTick(() => {
                this.$refs.list?.scrollIntoView({ block: 'nearest' });
                this.$refs.list?.querySelector('[data-active]')?.scrollIntoView({ block: 'nearest' });
            });
        },
    }));
});
