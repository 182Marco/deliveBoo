import { mapActions, mapState } from "vuex";
import { Avatar } from "svg-avatar/vue";
import { Icon } from "../Icon";
import { afterAnimation, startReorder, t } from "../../utils";
import { accountAreaLink, fullName } from "./AccountMenu.utils.js";

// header account: "Log in" for guests, avatar menu (area of the role, log out) for accounts.
// A native <details>, closed by Esc and by a click outside like the partner hub menu.
// Same motion as the modals (0.2s fade in, fade out): the summary click is handled here, so closing
// waits for account-panel--leaving before taking the open attribute away.
const accountMenuLogic = {
    name: "AccountMenu",
    components: { Avatar, Icon },
    data: () => ({
        photoFailed: false,
        // fading out: a second close does nothing
        leaving: false
    }),
    computed: {
        ...mapState(["user"]),
        // Google photo when there is one and it loads, otherwise the svg-avatar of the seed
        showPhoto() {
            return !!this.user?.avatar_url && !this.photoFailed;
        },
        fullName() {
            return fullName(this.user);
        },
        areaLink() {
            return accountAreaLink(this.user?.role);
        },
        // { id, restaurant: { name, slug } } of /api/me, customers only
        lastOrder() {
            return this.user?.role === "customer" ? (this.user.last_order ?? null) : null;
        }
    },
    watch: {
        "user.avatar_url"() {
            this.photoFailed = false;
        }
    },
    mounted() {
        document.addEventListener("click", this.onDocumentClick);
        document.addEventListener("keydown", this.onKeydown);
    },
    beforeUnmount() {
        document.removeEventListener("click", this.onDocumentClick);
        document.removeEventListener("keydown", this.onKeydown);
    },
    methods: {
        ...mapActions(["logoutUser"]),
        t,
        onPhotoError() {
            this.photoFailed = true;
        },
        toggle() {
            const menu = this.$refs.menu;
            if (!menu) return;
            if (menu.open) this.close();
            else if (!this.leaving) menu.open = true;
        },
        // fade out, then close (an open <details> shows its panel until the attribute goes)
        async close() {
            const { menu, panel } = this.$refs;
            if (!menu?.open || this.leaving) return;
            this.leaving = true;
            panel?.classList.add("account-panel--leaving");
            await afterAnimation(panel);
            menu.open = false;
            panel?.classList.remove("account-panel--leaving");
            this.leaving = false;
        },
        orderAgain() {
            const order = this.lastOrder;
            this.close();
            startReorder({ store: this.$store, router: this.$router }, { orderId: order.id, restaurant: order.restaurant });
        },
        onDocumentClick(event) {
            if (this.$refs.menu?.open && !this.$refs.menu.contains(event.target)) this.close();
        },
        onKeydown(event) {
            if (event.key !== "Escape" || !this.$refs.menu?.open) return;
            this.close();
            this.$refs.trigger?.focus();
        },
        async onLogout() {
            this.close();
            await this.logoutUser();
            // a fresh page: new CSRF token and nothing of the account left in memory
            window.location.assign("/");
        }
    }
};

export { accountMenuLogic };
