import { Icon } from "../Icon";
import { afterAnimation, currentLocale, dayLabel, FOCUSABLE, t, trapTarget, whenLabel } from "../../utils";

// sheet of the bag (phones) / centred modal (from 600px): "as soon as possible" or a quarter of an hour
// from today to 7 days ahead while the restaurant is open (days of GET /api/restaurants/{slug}/departures).
// Emits "choose" with the chosen moment (null = as soon as possible) and "close"; Esc and a click outside close it.
const departureModalLogic = {
    name: "DepartureModal",
    components: { Icon },
    props: {
        // [{ date: "YYYY-MM-DD", slots: [{ at, time }] }], Zurich days
        days: { type: Array, required: true },
        // { open, next_opening }
        opening: { type: Object, required: true },
        // the moment chosen so far, null = as soon as possible
        value: { type: String, default: null }
    },
    emits: ["choose", "close"],
    data() {
        const days = this.days;
        const withValue = days.find(day => day.slots.some(slot => slot.at === this.value));
        return {
            chosen: withValue ? this.value : null,
            // the day of the choice, otherwise the first day with times
            date: (withValue ?? days.find(day => day.slots.length) ?? days[0])?.date ?? "",
            leaving: false,
            now: Date.now()
        };
    },
    computed: {
        slots() {
            return this.days.find(day => day.date === this.date)?.slots ?? [];
        },
        // closed restaurant: "as soon as possible" means "when it opens"
        asapLabel() {
            if (this.opening.open || !this.opening.next_opening) return t("departure.asapOption");
            return t("departure.openingOption", { when: whenLabel(this.opening.next_opening, this.now, currentLocale(), t) });
        }
    },
    mounted() {
        this.$refs.first.focus();
    },
    methods: {
        t,
        dayName(date) {
            return dayLabel(date, this.now, currentLocale(), t);
        },
        // goes away (slides on phones, fades from 600px), then tells the bag
        async leave(event, payload) {
            if (this.leaving) return;
            this.leaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.dialog);
            this.$emit(event, payload);
        },
        close() {
            this.leave("close");
        },
        confirm() {
            this.leave("choose", this.chosen);
        },
        // Tab and Shift+Tab never leave the dialog
        trap(event) {
            const elements = [...this.$refs.dialog.querySelectorAll(FOCUSABLE)];
            const target = trapTarget(elements, document.activeElement, event.shiftKey);
            if (!target) return;
            event.preventDefault();
            target.focus();
        }
    }
};

export { departureModalLogic };
