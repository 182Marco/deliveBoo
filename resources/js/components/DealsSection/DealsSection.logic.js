import { fetchDeals } from "../../api";
import { FoodImage } from "../FoodImage";
import { Icon } from "../Icon";
import { StarsBox } from "../StarsBox";
import { currentLocale, t, whenLabel } from "../../utils";

// the offers of the home page (GET /api/deals): one per restaurant, already ordered by the server
const dealsSectionLogic = {
    name: "DealsSection",
    components: { FoodImage, Icon, StarsBox },
    data: () => ({
        deals: []
    }),
    async created() {
        try {
            this.deals = (await fetchDeals()).deals;
        } catch (error) {
            console.error(error);
        }
    },
    methods: {
        menuRoute: restaurant => ({ name: "restMenu", params: { slug: restaurant.slug } }),
        // an offer that starts later: when the order would leave (the next opening)
        whenOf: deal => whenLabel(deal.served_at, Date.now(), currentLocale(), t),
        t
    }
};

export { dealsSectionLogic };
