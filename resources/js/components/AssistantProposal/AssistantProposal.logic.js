import { mapMutations } from "vuex";
import { fillCart } from "../../api";
import { Icon } from "../Icon";
import { formatPrice, startFill, t } from "../../utils";

// the order card of the assistant (.claude/plans/PIANO_ASSISTENTE_AI.md, H). Everything on it was rebuilt by the server;
// the buttons only send the ids back to the normal cart rules. In the site the bag is the one of the store; in the Blade
// pages (no router, no cart in the page) the dishes go to the server cart and the browser opens the bag page.
const assistantProposalLogic = {
    name: "AssistantProposal",
    components: { Icon },
    props: { proposal: { type: Object, required: true } },
    data: () => ({ working: false, failed: false }),
    computed: {
        url() {
            return `/chosen-restaurant-menu-and-details/${encodeURIComponent(this.proposal.restaurant.slug)}`;
        },
        notes() {
            const p = this.proposal;
            const notes = [];
            if (p.within_budget === false) notes.push(t("assistant.proposal.overBudget", { amount: formatPrice(p.budget_eur) }));
            for (const warning of p.warnings ?? []) {
                if (warning.code === "min_order_not_reached") notes.push(t("assistant.proposal.minOrder", { amount: formatPrice(p.min_order) }));
                else if (warning.code === "closed_now") notes.push(t("assistant.proposal.closed"));
            }
            if ((p.warnings ?? []).some(warning => warning.code === "allergens_not_declared")) notes.push(t("assistant.proposal.undeclared"));
            return notes;
        }
    },
    methods: {
        ...mapMutations(["closeAssistant"]),
        t,
        money: formatPrice,
        async goBag() {
            if (this.working) return;
            this.working = true;
            this.failed = false;
            try {
                if (this.$router) {
                    const result = await startFill({ store: this.$store, router: this.$router }, this.proposal);
                    // a bag with dishes: the confirmation of the page asks first, the chat steps aside so it can be seen
                    if (result.ok || result.asked) this.closeAssistant();
                    else if (result.code !== "local") this.failed = true;
                } else {
                    await this.fillAndOpen();
                }
            } finally {
                this.working = false;
            }
        },
        // pages without the site app: fill the server bag, ask before replacing dishes already there, then open the bag
        async fillAndOpen() {
            const fill = { restaurant_id: this.proposal.restaurant.id, lines: this.proposal.lines.map(({ plate_id, quantity }) => ({ plate_id, quantity })) };
            try {
                await fillCart(fill, false);
            } catch (error) {
                if (error.response?.data?.code !== "cart_not_empty" || !window.confirm(`${t("reorder.title")} ${this.proposal.restaurant.name}`)) {
                    this.failed = error.response?.data?.code !== "cart_not_empty";
                    return;
                }
                try {
                    await fillCart(fill, true);
                } catch {
                    this.failed = true;
                    return;
                }
            }
            window.location.href = "/your-cart";
        },
        viewRestaurant() {
            if (this.$router) {
                this.closeAssistant();
                this.$router.push({ name: "restMenu", params: { slug: this.proposal.restaurant.slug } });
            } else {
                window.location.href = this.url;
            }
        }
    }
};

export { assistantProposalLogic };
