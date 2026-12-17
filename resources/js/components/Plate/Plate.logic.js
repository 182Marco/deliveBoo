import { mapActions, mapGetters, mapMutations, mapState } from "vuex";
import { FoodImage } from "../FoodImage";
import { Icon } from "../Icon";
import { QuantityStepper } from "../QuantityStepper";
import { SaveButton } from "../SaveButton";
import { canAddPlate, formatPrice, isCustomizable, lineKey, optionsLabels, t } from "../../utils";

// one dish of the menu; the "one restaurant per order" warning lives once in RestMenu
const plateLogic = {
    name: "Plate",
    components: { FoodImage, Icon, QuantityStepper, SaveButton },
    props: {
        plate: Object
    },
    computed: {
        ...mapGetters(["lineQuantity", "cartRestaurant", "variantsOf"]),
        ...mapState(["cartMode"]),
        // something to leave out or to add (.claude/plans/PIANO_PERSONALIZZAZIONE.md); the local cart has no customisation
        customizable() {
            return this.cartMode === "server" && isCustomizable(this.plate);
        },
        // portions of the dish as on the menu: the stepper changes only that line (customised lines live in the bag)
        portionsInCart() {
            return this.lineQuantity(lineKey(this.plate.id));
        },
        // the customised versions in the bag, each with its short text ("Without Onion · + Cheddar ×2")
        variants() {
            if (this.cartMode !== "server") return [];
            return this.variantsOf(this.plate.id).map(line => ({ ...line, label: optionsLabels(line.details, t).join(" · ") }));
        },
        // with versions the column has 3–4 controls: smaller ones still fit the photo of a narrow card
        compact() {
            return this.variants.length > 0;
        },
        price() {
            return formatPrice(this.plate.price);
        },
        // a promotion on this dish (`promo` of the menu: price of one portion as on the menu); only while it can be ordered
        onSale() {
            return Boolean(this.plate.promo) && this.orderable;
        },
        salePrice() {
            return formatPrice(this.plate.promo?.price);
        },
        // the badge: how much is saved on one portion, in euros or percent, taken from the prices the server computed
        dealLabel() {
            const { list_price: list, price } = this.plate.promo;
            const percent = Math.round((1 - price / list) * 100);
            return percent > 0 && percent < 100 ? `-${percent}%` : `-€${formatPrice(list - price)}`;
        },
        // the API says whether it can be ordered now (availability and season); older payloads only have visible
        orderable() {
            return this.plate.orderable ?? Boolean(this.plate.visible);
        },
        unavailableLabel() {
            return t(this.plate.availability === "sold_out" ? "dish.soldOut" : "dish.unavailable");
        }
    },
    methods: {
        ...mapActions({ addOneToCart: "addOne", removeOneFromCart: "removeOne" }),
        ...mapMutations(["openCustomizer", "changeWarn"]),
        t,
        // plates of another restaurant open the warning instead (decided by the store)
        addToCart() {
            this.addOneToCart(this.plate);
        },
        removeOne() {
            this.removeOneFromCart(this.plate);
        },
        ...mapActions(["setLineQuantity"]),
        // the white stepper of a version: same behaviour as the green one (bin on the last portion)
        changeVariant(variant, step) {
            this.setLineQuantity({ line: variant.line, quantity: variant.quantity + step });
        },
        // the pencil next to a version reopens the sheet on it
        editVariant(variant) {
            this.openCustomizer({ plate: this.plate, line: variant.line });
        },
        // the sheet (PlateCustomizer); a dish of another restaurant opens the warning instead
        customize() {
            if (!canAddPlate(this.cartRestaurant, this.plate)) {
                this.changeWarn();
                return;
            }
            this.openCustomizer({ plate: this.plate });
        }
    }
};

export { plateLogic };
