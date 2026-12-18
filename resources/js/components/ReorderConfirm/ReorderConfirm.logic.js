import { mapMutations, mapState } from "vuex";
import { Icon } from "../Icon";
import { afterAnimation, t } from "../../utils";

// "Replace your bag with this order?" (.claude/plans/PIANO_RIORDINO.md): opened by the store (reorderAsk) when
// "Order again" finds dishes in the bag, from "My orders", the account menu or the mobile menu.
// Mounted once in App. Confirm = the bag becomes the order, then the bag page.
const reorderConfirmLogic = {
    name: "ReorderConfirm",
    components: { Icon },
    data: () => ({
        leaving: false,
        working: false,
        // the button that opened it gets the focus back
        opener: null
    }),
    computed: {
        ...mapState(["reorderAsk", "serverCart"]),
        text() {
            const restaurant = this.reorderAsk?.restaurant?.name ?? "";
            const current = this.serverCart?.restaurant?.name ?? "";
            return !current || current === restaurant
                ? t("reorder.textSame", { restaurant })
                : t("reorder.textOther", { current, restaurant });
        }
    },
    watch: {
        async reorderAsk(ask) {
            if (!ask) return;
            this.opener = document.activeElement;
            this.leaving = false;
            this.working = false;
            await this.$nextTick();
            this.$refs.primary?.focus();
        }
    },
    methods: {
        ...mapMutations(["closeReorder"]),
        t,
        // fades out, then closes
        async close({ restoreFocus = true } = {}) {
            if (this.leaving) return;
            this.leaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.dialog);
            this.closeReorder();
            if (restoreFocus) this.opener?.focus?.();
        },
        cancel() {
            if (!this.working) this.close();
        },
        async confirm() {
            if (this.working) return;
            this.working = true;
            const { ok } = await this.$store.dispatch("reorder", { orderId: this.reorderAsk.orderId, fill: this.reorderAsk.fill, replace: true });
            if (ok) await this.$router.push({ name: "cart" });
            this.working = false;
            this.close({ restoreFocus: !ok });
        }
    }
};

export { reorderConfirmLogic };
