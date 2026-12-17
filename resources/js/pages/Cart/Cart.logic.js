import { mapActions, mapGetters, mapMutations, mapState } from "vuex";
import { DepartureBox, FoodImage, Icon, QuantityStepper } from "../../components";
import { formatPrice, isCustomizable, optionsLabels, t } from "../../utils";

const cartLogic = {
    name: "Cart",
    components: { DepartureBox, FoodImage, Icon, QuantityStepper },
    computed: {
        // one row per plate and options, with its number of portions
        ...mapState(["cartMode"]),
        ...mapGetters({ lines: "cartLines", count: "cartCount", payable: "cartPayable", pricing: "cartPricing", hints: "cartHints", cartReady: "cartReady", restaurant: "cartRestaurant" }),
        // a dish no longer orderable (sold out, deleted) blocks the checkout until it is removed
        hasUnavailable() {
            return this.lines.some(line => line.plate.orderable === false);
        },
        // why an offer did not apply, the first one only
        hint() {
            const [first] = this.hints;
            return first ? t(`summary.hint.${first.code}`, first.params ?? {}) : "";
        }
    },
    methods: {
        ...mapActions(["setLineQuantity", "clearCart"]),
        ...mapMutations(["openCustomizer"]),
        formatPrice,
        t,
        // the server priced this line with an offer
        saved: line => (line.pricing?.discount ?? 0) > 0,
        labels(line) {
            return optionsLabels(line.details, t);
        },
        // "Edit" reopens the customisation sheet on this line (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
        canEdit(line) {
            return this.cartMode === "server" && line.plate.orderable !== false && isCustomizable(line.plate);
        },
        edit(line) {
            this.openCustomizer({ plate: line.plate, line: line.line });
        }
    }
};

export { cartLogic };
