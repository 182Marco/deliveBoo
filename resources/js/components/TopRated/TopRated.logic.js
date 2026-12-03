import { FoodImage } from "../FoodImage";
import { Icon } from "../Icon";
import { SaveButton } from "../SaveButton";
import { StarsBox } from "../StarsBox";
import { fetchTopRated } from "../../api";
import { dealBadge, t } from "../../utils";
import { rankLabel } from "./TopRated.utils.js";

// share of the visible rail moved by the arrows
const SCROLL_STEP = 0.85;

const topRatedLogic = {
    name: "TopRated",
    components: { FoodImage, Icon, SaveButton, StarsBox },
    data: () => ({
        topRest: []
    }),
    async created() {
        try {
            // average = real arithmetic mean, order = Bayesian score (server side)
            this.topRest = await fetchTopRated();
        } catch (error) {
            console.error(error);
        }
    },
    methods: {
        menuRoute: rest => ({ name: "restMenu", params: { slug: rest.slug } }),
        rank: rankLabel,
        badge: deal => dealBadge(deal, t),
        t,
        // the rail stays swipeable; the arrows help mouse users
        scrollRail(direction) {
            const rail = this.$refs.rail;
            rail.scrollBy({ left: direction * rail.clientWidth * SCROLL_STEP, behavior: "smooth" });
        }
    }
};

export { topRatedLogic };
