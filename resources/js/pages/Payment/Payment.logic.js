import { markRaw } from "vue";
import { mapActions, mapGetters, mapMutations, mapState } from "vuex";
import { DepartureBox, Icon, OrderSummary } from "../../components";
import { createCardForm, postOrder } from "../../api";
import { afterAnimation, chosenDeparture, formatPrice, t } from "../../utils";
import {
    CARD_FIELDS,
    CUSTOMER_FIELDS,
    buildOrder,
    cardErrors,
    emptyCustomer,
    generalErrors,
    paymentReceipt,
    pickCustomer,
    prefillCustomer,
    testPayments,
    validateCustomer
} from "./Payment.utils.js";

// how long the "Copied" confirmation stays on the button
const COPIED_MS = 2000;

const paymentLogic = {
    name: "Payment",
    components: { DepartureBox, Icon, OrderSummary },
    data: () => ({
        customerFields: CUSTOMER_FIELDS,
        cardFields: CARD_FIELDS,
        ...emptyCustomer(),
        error: "",
        // "braintree" | "fake": decided by the server (PAYMENT_DRIVER)
        driver: "",
        // test environment (no real money): the page shows the test cards
        testMode: false,
        // dialog with the test cards, and the key of the card just copied ("accepted" | "declined")
        testOpen: false,
        // the test cards dialog is fading out (ui-modal--leaving)
        testLeaving: false,
        copied: "",
        hostedFieldInstance: false,
        nonce: "",
        // { field_key: [message] }: from the checks in the browser or from the server
        errors: {},
        sending: false
    }),
    computed: {
        ...mapState(["user", "departure"]),
        ...mapGetters(["cartLines", "cartCount", "cartPayable", "cartPricing", "cartRestaurant"]),
        // shown on the pay button: the total the server priced with the promotions; the server charges its own anyway
        amount() {
            return formatPrice(this.cartPayable);
        },
        testGuide() {
            return this.testMode ? testPayments(this.driver) : null;
        },
        paymentErrors() {
            return generalErrors(this.errors);
        }
    },
    watch: {
        // logged-in customer: name, email and phone come from the account (/api/me may answer after mount)
        user: {
            immediate: true,
            handler(user) {
                if (user?.role === "customer") Object.assign(this.$data, prefillCustomer(this.$data, user));
            }
        }
    },
    async mounted() {
        try {
            const { driver, testMode, fields } = await createCardForm();
            this.driver = driver;
            this.testMode = testMode;
            // markRaw: a Braintree instance must not be wrapped in a Vue 3 reactive Proxy
            this.hostedFieldInstance = markRaw(fields);
        } catch (error) {
            console.error(error);
            this.error = t("checkout.errors.service");
        }
    },
    methods: {
        ...mapActions(["clearCart", "loadUser"]),
        ...mapMutations(["setDeparture"]),
        ...mapActions(["loadCart"]),
        formatPrice,
        t,
        fieldError(key) {
            return this.errors[key]?.[0] ?? "";
        },
        // focus moves into the dialog and back to the opener, so Esc and Tab work at once
        async openTestCards() {
            this.testOpen = true;
            await this.$nextTick();
            this.$refs.testClose?.focus();
        },
        // fades out, then closes; focus goes back to the "Test mode" bar
        async closeTestCards() {
            if (this.testLeaving) return;
            this.testLeaving = true;
            await this.$nextTick();
            await afterAnimation(this.$refs.testDialog);
            this.testOpen = false;
            this.testLeaving = false;
            this.$refs.testOpener?.focus();
        },
        // the hosted fields are iframes: the card number can only be copied, then pasted
        async copyCard(row) {
            try {
                await navigator.clipboard.writeText(row.card.replace(/\s/g, ""));
                this.copied = row.key;
                setTimeout(() => {
                    if (this.copied === row.key) this.copied = "";
                }, COPIED_MS);
            } catch (error) {
                console.error(error);
            }
        },
        // typing in a field removes its error
        clearError(key) {
            if (!this.errors[key]) return;
            const { [key]: _removed, ...rest } = this.errors;
            this.errors = rest;
        },
        // brings the first invalid field into view (the customer may be scrolled down at the button)
        async showErrors(errors) {
            this.errors = errors;
            await this.$nextTick();
            const first = this.$el?.querySelector?.(".field.is-error");
            first?.scrollIntoView?.({ behavior: "smooth", block: "center" });
            first?.querySelector("input")?.focus({ preventScroll: true });
        },
        // customer fields and card are checked together, so every error shows up at once;
        // nothing is sent while the card form is not ready or the previous attempt is running
        async payWithCreditCard() {
            if (!this.hostedFieldInstance || this.sending || !this.cartCount) return;
            this.error = "";
            this.nonce = "";
            const customer = validateCustomer(this.$data);
            let nonce = "";
            let card = {};
            try {
                ({ nonce } = await this.hostedFieldInstance.tokenize());
            } catch (error) {
                card = cardErrors(error);
                // not a field problem (e.g. network): show the message of the card form
                if (!Object.keys(card).length) {
                    console.error(error);
                    this.error = error.message;
                }
            }
            const errors = { ...customer, ...card };
            if (Object.keys(errors).length) {
                await this.showErrors(errors);
                return;
            }
            if (!nonce) return;
            this.nonce = nonce;
            await this.postForm();
        },
        async postForm() {
            this.sending = true;
            const departure = chosenDeparture(this.departure, this.cartRestaurant?.slug);
            // the total the customer saw is sent back: if the offers changed meanwhile nothing is charged
            const expected = this.cartPricing ? this.cartPricing.total : null;
            const order = buildOrder(this.cartLines, pickCustomer(this.$data), this.nonce, departure, expected);
            try {
                const response = await postOrder(order);
                if (response.errors) {
                    // the total changed (an offer ended or ran out): the bag is read again, the customer pays after seeing it
                    if (response.errors.total) await this.loadCart();
                    await this.showErrors(response.errors);
                    return;
                }
                this.errors = {};
                Object.assign(this.$data, emptyCustomer());
                this.clearCart();
                this.setDeparture(null);
                // the account menu offers "Order again" for this new order (.claude/plans/PIANO_RIORDINO.md)
                if (this.user) this.loadUser();
                this.$router.push({ name: "success", query: paymentReceipt(response, this.driver, this.testMode) });
            } catch (error) {
                // network error: cart and page stay, the customer can try again
                console.error(error);
                this.error = t("checkout.errors.network");
            } finally {
                this.sending = false;
            }
        }
    }
};

export { paymentLogic };
