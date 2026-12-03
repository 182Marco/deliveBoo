import { mapMutations, mapState } from "vuex";
import { DemoHint } from "../DemoHint";
import { Icon } from "../Icon";
import { loginUrl } from "../DemoHint/DemoHint.utils.js";
import { FOCUSABLE, afterAnimation, t, trapTarget } from "../../utils";

// invite to log in after a heart touched by a guest (store loginPrompt, .claude/plans/PIANO_PREFERITI.md): "Log in"
// and, while the demo is on, the test users (DemoHint). Both come back to this page after the login.
// Mounted once by App; Esc, the close button and a click outside close it, focus goes back to the heart
const loginPromptLogic = {
    name: "LoginPrompt",
    components: { DemoHint, Icon },
    data: () => ({
        opener: null,
        // the sheet is going away (ui-modal--sheet-leaving): the store closes it once it is gone
        leaving: false
    }),
    computed: {
        ...mapState(["loginPrompt"]),
        back() {
            return this.$route?.fullPath ?? "/";
        },
        loginHref() {
            return loginUrl(this.back);
        },
        // a heart names what it saves; an offer for registered customers brings its own title
        title() {
            if (this.loginPrompt?.title) return this.loginPrompt.title;
            return this.loginPrompt?.name ? t("saved.promptTitle", { name: this.loginPrompt.name }) : t("saved.guestTitle");
        }
    },
    watch: {
        async loginPrompt(prompt) {
            this.leaving = false;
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
        // slides away (fades from 600px), then closes; focus goes back to the heart
        async close() {
            if (this.leaving) return;
            this.leaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.dialog);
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
