import { mapMutations, mapState } from "vuex";
import { DemoHint } from "../DemoHint";
import { Icon } from "../Icon";
import { loginUrl } from "../DemoHint/DemoHint.utils.js";
import { FOCUSABLE, t, trapTarget } from "../../utils";

// invite to log in after a heart touched by a guest (store loginPrompt, PIANO_PREFERITI.md): "Log in"
// and, while the demo is on, the test users (DemoHint). Both come back to this page after the login.
// Mounted once by App; Esc, the close button and a click outside close it, focus goes back to the heart
const loginPromptLogic = {
    name: "LoginPrompt",
    components: { DemoHint, Icon },
    data: () => ({
        opener: null
    }),
    computed: {
        ...mapState(["loginPrompt"]),
        back() {
            return this.$route?.fullPath ?? "/";
        },
        loginHref() {
            return loginUrl(this.back);
        },
        title() {
            return this.loginPrompt?.name ? t("saved.promptTitle", { name: this.loginPrompt.name }) : t("saved.guestTitle");
        }
    },
    watch: {
        async loginPrompt(prompt) {
            if (!prompt) return;
            this.opener = document.activeElement;
            await this.$nextTick();
            this.$refs.login?.focus();
        },
        // another page: the invite was about the previous one
        "$route.fullPath"() {
            if (this.loginPrompt) this.closeLoginPrompt();
        }
    },
    methods: {
        ...mapMutations(["closeLoginPrompt"]),
        t,
        close() {
            this.closeLoginPrompt();
            this.opener?.focus?.();
            this.opener = null;
        },
        // Tab and Shift+Tab never leave the dialog
        trap(event) {
            const elements = [...this.$refs.dialog.querySelectorAll(FOCUSABLE)];
            const target = trapTarget(elements, document.activeElement, event.shiftKey);
            if (!target) return;
            event.preventDefault();
            target.focus();
        }
    }
};

export { loginPromptLogic };
