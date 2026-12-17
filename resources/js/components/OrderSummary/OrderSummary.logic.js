import { mapActions, mapGetters } from "vuex";
import { Icon } from "../Icon";
import { QuantityStepper } from "../QuantityStepper";
import { formatPrice, optionsLabels, t } from "../../utils";

// live summary of the bag: editable on the menu and in the bag, read-only at checkout
const orderSummaryLogic = {
    name: "OrderSummary",
    components: { Icon, QuantityStepper },
    props: {
        readonly: Boolean,
        // route name of the main button: none, no button
        ctaRoute: { type: String, default: "" },
        // empty: "Review order"
        ctaLabel: { type: String, default: "" }
    },
    computed: {
        // one line per plate and options, with its number of portions
        ...mapGetters({ lines: "cartLines", count: "cartCount", pricing: "cartPricing", payable: "cartPayable", hints: "cartHints" }),
        // the total to pay: priced by the server with the promotions (the list prices while a change is on its way)
        amount() {
            return formatPrice(this.payable);
        },
        // why an offer did not apply, the first one only: "Add €4.50 to get an offer"
        hint() {
            const [first] = this.hints;
            return first ? t(`summary.hint.${first.code}`, first.params ?? {}) : "";
        }
    },
    methods: {
        ...mapActions(["setLineQuantity"]),
        formatPrice,
        t,
        // the line is cheaper than its list price: the server priced it with a promotion
        saved: line => (line.pricing?.discount ?? 0) > 0,
        labels(line) {
            return optionsLabels(line.details, t);
        }
    }
};

export { orderSummaryLogic };
