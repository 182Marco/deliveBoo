import { mapGetters, mapMutations, mapState } from "vuex";
import { FoodImage } from "../FoodImage";
import { Icon } from "../Icon";
import { QuantityStepper } from "../QuantityStepper";
import { FOCUSABLE, MAX_VARIANTS, afterAnimation, formatPrice, t, trapTarget, unitPrice } from "../../utils";
import { MAX_QUANTITY, startingState, toggleId, withExtra } from "./PlateCustomizer.utils.js";

// Customisation of a dish (.claude/plans/PIANO_PERSONALIZZAZIONE.md): what to leave out (free) and which extras to add
// (price × portions, up to the limit of each extra), then the portions and one primary button with the price.
// Opened by the store (customizing = { plate, line }): from the + of a dish (new line) or from "Edit" in the bag
// (that line). Mounted once in App; sheet on phones, centred modal from 600px. The price shown is a preview:
// the server always recomputes it from the db.
const plateCustomizerLogic = {
    name: "PlateCustomizer",
    components: { FoodImage, Icon, QuantityStepper },
    data: () => ({
        options: { remove: [], add: {} },
        quantity: 1,
        maxQuantity: MAX_QUANTITY,
        maxVariants: MAX_VARIANTS,
        working: false,
        // the sheet is going away (ui-modal--sheet-leaving): the store closes it once it is gone
        leaving: false,
        opener: null
    }),
    computed: {
        ...mapState(["customizing"]),
        ...mapGetters(["cartLines", "variantsOf"]),
        plate() {
            return this.customizing?.plate ?? {};
        },
        editing() {
            return Boolean(this.customizing?.line);
        },
        // a new version while the bag already has the most for this dish (config/cart.php max_variants)
        atLimit() {
            return !this.editing && Boolean(this.plate.id) && this.variantsOf(this.plate.id).length >= MAX_VARIANTS;
        },
        removable() {
            return this.plate.removable ?? [];
        },
        extras() {
            return this.plate.extras ?? [];
        },
        basePrice() {
            return formatPrice(this.plate.price ?? 0);
        },
        totalPrice() {
            return formatPrice(unitPrice(this.plate, this.options) * this.quantity);
        }
    },
    watch: {
        async customizing(value) {
            this.leaving = false;
            this.working = false;
            if (!value) return;
            this.opener = document.activeElement;
            Object.assign(this, startingState(value, this.cartLines));
            await this.$nextTick();
            this.$refs.closer?.focus();
        },
        // another page: the sheet was about the previous one
        "$route.fullPath"() {
            if (this.customizing) this.closeCustomizer();
        }
    },
    methods: {
        ...mapMutations(["closeCustomizer"]),
        formatPrice,
        t,
        isRemoved(id) {
            return this.options.remove.includes(id);
        },
        toggleRemove(id) {
            this.options = { ...this.options, remove: toggleId(this.options.remove, id) };
        },
        extraQuantity(id) {
            return this.options.add[id] ?? 0;
        },
        changeExtra(extra, step) {
            this.options = { ...this.options, add: withExtra(this.options.add, extra.id, this.extraQuantity(extra.id) + step, extra.max) };
        },
        async submit() {
            if (this.working) return;
            this.working = true;
            const payload = { options: this.options, quantity: this.quantity };
            const added = this.editing
                ? await this.$store.dispatch("replaceLine", { line: this.customizing.line, ...payload })
                : await this.$store.dispatch("addConfigured", { plate: this.plate, ...payload });
            this.working = false;
            // false = another restaurant: the warning opens instead, the focus stays with it
            await this.close({ restoreFocus: added !== false });
        },
        // slides away (fades from 600px), then closes; focus goes back to the button that opened it
        async close({ restoreFocus = true } = {}) {
            if (this.leaving || !this.customizing) return;
            this.leaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.dialog);
            this.closeCustomizer();
            if (restoreFocus) this.opener?.focus?.();
            this.opener = null;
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

export { plateCustomizerLogic };
