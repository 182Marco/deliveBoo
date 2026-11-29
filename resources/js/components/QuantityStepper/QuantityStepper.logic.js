import { Icon } from "../Icon";
import { t } from "../../utils";

// − n +: the parent owns the count and reacts to the two events. Without min the last − is a bin
// (it removes the line); with min/max the buttons stop at the limits (extras of the customisation sheet)
const quantityStepperLogic = {
    name: "QuantityStepper",
    components: { Icon },
    props: {
        count: { type: Number, required: true },
        // used in the accessible labels ("Add one Fries"); empty: "item"
        item: { type: String, default: "" },
        small: Boolean,
        // on a light surface (oat instead of forest)
        light: Boolean,
        // inside a narrow dish card (container "dish" under 280px) it shrinks to 28px: see Plate.css
        fit: Boolean,
        min: { type: Number, default: null },
        max: { type: Number, default: Infinity }
    },
    emits: ["increment", "decrement"],
    computed: {
        itemLabel() {
            return this.item || t("stepper.item");
        },
        atMin() {
            return this.min !== null && this.count <= this.min;
        },
        atMax() {
            return this.count >= this.max;
        }
    },
    methods: {
        t
    }
};

export { quantityStepperLogic };
