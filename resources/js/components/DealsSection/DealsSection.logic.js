import { FoodImage } from "../FoodImage";
import { Icon } from "../Icon";
import { SaveButton } from "../SaveButton";
import { StarsBox } from "../StarsBox";
import { fetchDeals } from "../../api";
import { currentLocale, dealBadge, dealChip, dealConditions, dealTarget, t } from "../../utils";

// share of the visible rail moved by the arrows (as TopRated)
const SCROLL_STEP = 0.85;

// home section «Deals» (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1): the best offer of each restaurant usable
// today, "for you" first (GET /api/deals). Hidden without offers; a click opens the restaurant, where PromoStrip says all.
const dealsSectionLogic = {
    name: "DealsSection",
    components: { FoodImage, Icon, SaveButton, StarsBox },
    data: () => ({
        deals: []
    }),
    async created() {
        try {
            this.deals = await fetchDeals();
        } catch (error) {
            // the section is a plus: the home works without it
            console.error(error);
        }
    },
    computed: {
        // labels in the language of the page (re-computed when it changes)
        cards() {
            const locale = currentLocale();
            return this.deals.map(({ restaurant, deal }) => ({
                restaurant,
                deal,
                badge: dealBadge(deal, t),
                target: dealTarget(deal, t, locale),
                conditions: dealConditions(deal, t, locale).join(" · "),
                chip: dealChip(deal, t)
            }));
        }
    },
    methods: {
        menuRoute: rest => ({ name: "restMenu", params: { slug: rest.slug } }),
        t,
        scrollRail(direction) {
            const rail = this.$refs.rail;
            rail.scrollBy({ left: direction * rail.clientWidth * SCROLL_STEP, behavior: "smooth" });
        }
    }
};

export { dealsSectionLogic };
