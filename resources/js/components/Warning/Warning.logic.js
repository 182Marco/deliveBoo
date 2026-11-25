import { mapActions, mapGetters, mapMutations } from "vuex";
import { Icon } from "../Icon";
import { afterAnimation, scrollToTop, t } from "../../utils";

// modal opened when a plate of another restaurant is added to the cart
const warningLogic = {
    name: "Warning",
    components: { Icon },
    data: () => ({
        // fading out (ui-modal--leaving): the store closes it once it is gone
        leaving: false
    }),
    computed: {
        ...mapGetters(["cartRestaurant"]),
        // restaurant of the plates already in the cart ("" once emptied, while the dialog closes)
        cartSlug() {
            return this.cartRestaurant?.slug ?? "";
        }
    },
    // keyboard focus moves into the dialog, so Esc and Tab work at once
    mounted() {
        this.$refs.primary?.focus();
    },
    methods: {
        ...mapMutations(["changeWarn"]),
        ...mapActions(["getMenuAndDetails", "clearCart"]),
        t,
        // fades out, then closes (and does what the button asked)
        async close(then = () => {}) {
            if (this.leaving) return;
            this.leaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.dialog);
            this.changeWarn();
            then();
        },
        emptyCartAndStay() {
            this.close(() => {
                this.clearCart();
                scrollToTop();
            });
        },
        // same route component, new slug: RestMenu does not reload by itself
        backToCartRestaurant() {
            const slug = this.cartSlug;
            this.close(() => {
                this.getMenuAndDetails({ page: 1, slug });
                scrollToTop();
            });
        }
    }
};

export { warningLogic };
