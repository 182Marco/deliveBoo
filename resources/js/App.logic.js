import { mapActions } from "vuex";
import { AssistantFab } from "./components/AssistantFab";
import { AssistantShell } from "./components/AssistantShell";
import { CartNotice } from "./components/CartNotice";
import { Header } from "./components/Header";
import { LoginPrompt } from "./components/LoginPrompt";
import { Footer } from "./components/Footer";
import { PlateCustomizer } from "./components/PlateCustomizer";
import { ReorderConfirm } from "./components/ReorderConfirm";
import { t } from "./utils";

const appLogic = {
    name: "App",
    components: { AssistantFab, AssistantShell, CartNotice, Header, Footer, LoginPrompt, PlateCustomizer, ReorderConfirm },
    created() {
        this.getTypes();
        this.loadUser();
        // the cart lives on the server (or locally while the server cart is off): asked on every load
        this.loadCart();
        this.watchCart();
    },
    methods: {
        ...mapActions(["getTypes", "loadUser", "loadCart", "watchCart"]),
        t
    }
};

export { appLogic };
