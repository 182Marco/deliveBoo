import { mapMutations, mapState } from "vuex";
import { Icon } from "../Icon";
import { currentLocale, dealBadge, dealConditions, dealTarget, dealWhen, t } from "../../utils";

// offers of the restaurant page under the hero (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.2): what, conditions,
// days and hours. `promotions` of /api/restaurantsMenu: locked = for a segment the visitor is not in (a guest is
// invited to log in), applies = valid at the departure of the bag. The prices themselves come from the API.
const promoStripLogic = {
    name: "PromoStrip",
    components: { Icon },
    props: {
        promotions: { type: Array, default: () => [] }
    },
    computed: {
        ...mapState(["user"]),
        items() {
            const locale = currentLocale();
            return this.promotions.map(promotion => ({
                promotion,
                badge: dealBadge(promotion, t),
                target: dealTarget(promotion, t, locale),
                details: [...dealConditions(promotion, t, locale), ...dealWhen(promotion, t, locale)].join(" · ")
            }));
        }
    },
    methods: {
        ...mapMutations(["openLoginPrompt"]),
        t,
        unlock() {
            this.openLoginPrompt({ title: t("deals.lockedTitle") });
        }
    }
};

export { promoStripLogic };
