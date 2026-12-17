import { Icon } from "../Icon";
import { currentLocale, loginHref, t, whenLabel } from "../../utils";

// promotions of a restaurant page (`promotions` of GET /api/restaurantsMenu/{slug}), locked ones included
const promoStripLogic = {
    name: "PromoStrip",
    components: { Icon },
    props: {
        promotions: { type: Array, default: () => [] }
    },
    computed: {
        // back to this page after logging in (customers only: the server ignores anything but a relative path)
        loginHref() {
            return loginHref(this.$route.fullPath);
        }
    },
    methods: {
        whenOf: promotion => whenLabel(promotion.served_at, Date.now(), currentLocale(), t),
        t
    }
};

export { promoStripLogic };
