import { mapActions, mapGetters, mapMutations, mapState } from "vuex";
import { DepartureBox, FoodImage, Icon, QuantityStepper } from "../../components";
import { formatPrice, isCustomizable, optionsLabels, t } from "../../utils";

const cartLogic = {
    name: "Cart",
    components: { DepartureBox, FoodImage, Icon, QuantityStepper },
    computed: {
        // one row per plate and options, with its number of portions
        ...mapState(["cartMode"]),
        ...mapGetters({ lines: "cartLines", count: "cartCount", total: "cartAmount", cartReady: "cartReady", restaurant: "cartRestaurant" }),
        // a dish no longer orderable (sold out, deleted) blocks the checkout until it is removed
        hasUnavailable() {
            return this.lines.some(line => line.plate.orderable === false);
        }
    },
    methods: {
        ...mapActions(["setLineQuantity", "clearCart"]),
        ...mapMutations(["openCustomizer"]),
        formatPrice,
        t,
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
