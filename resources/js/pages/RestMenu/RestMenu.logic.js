import { mapActions, mapGetters, mapState } from "vuex";
import { FoodImage, Icon, OrderSummary, PaginateEl, Plate, PromoStrip, RestReviews, SaveButton, StarsBox, Warning } from "../../components";
import { currentLocale, formatPrice, t, whenLabel } from "../../utils";

const restMenuLogic = {
    name: "RestMenu",
    components: { FoodImage, Icon, OrderSummary, PaginateEl, Plate, PromoStrip, RestReviews, SaveButton, StarsBox, Warning },
    computed: {
        ...mapState(["restaurant", "menuPagination", "warn"]),
        ...mapGetters(["cartCount", "cartPayable"]),
        // stored average (arithmetic mean) and number of counted reviews; null average = no reviews yet
        rating() {
            return this.restaurant.rating ?? { average: null, count: 0 };
        },
        // closed now (opening = { open, next_opening } of the API): a label, orders still accepted
        closed() {
            return this.restaurant.opening?.open === false;
        },
        opensAt() {
            const next = this.restaurant.opening?.next_opening;
            return this.closed && next ? whenLabel(next, Date.now(), currentLocale(), t) : "";
        },
        amount() {
            return formatPrice(this.cartPayable);
        }
    },
    created() {
        this.getMenuAndDetails({ page: 1, slug: this.$route.params.slug });
    },
    watch: {
        // the page is reused when only the slug changes (e.g. a restaurant picked from the header search)
        "$route.params.slug"(slug) {
            if (slug) this.getMenuAndDetails({ page: 1, slug });
        }
    },
    methods: {
        ...mapActions(["getMenuAndDetails"]),
        t
    }
};

export { restMenuLogic };
