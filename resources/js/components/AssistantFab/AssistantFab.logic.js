import { mapMutations, mapState } from "vuex";
import { Icon } from "../Icon";
import { t } from "../../utils";

// the round button at the bottom left (.claude/plans/PIANO_ASSISTENTE_AI.md, G.1): sparkles in the app, the Foodsy mark while the
// chat is open (a second tap closes it). Mounted once by App; not shown where nothing may distract (payment, success) or while
// the server has the assistant off
const HIDDEN_ROUTES = ["payment", "success"];

const assistantFabLogic = {
    name: "AssistantFab",
    components: { Icon },
    computed: {
        ...mapState(["assistantEnabled", "assistant"]),
        open() {
            return this.assistant.open;
        },
        visible() {
            return this.assistantEnabled && (this.open || !HIDDEN_ROUTES.includes(this.$route?.name));
        },
        // the bag bar of the restaurant page covers the bottom of the screen on phones: sit above it
        lifted() {
            return this.$route?.name === "restMenu" && (this.$store.getters.cartCount ?? 0) > 0;
        }
    },
    methods: {
        ...mapMutations(["openAssistant", "closeAssistant"]),
        t,
        toggle() {
            if (this.open) this.closeAssistant();
            else this.openAssistant();
        }
    }
};

export { assistantFabLogic };
