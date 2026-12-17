// The bag priced with the promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.2): the store only shows what
// the server priced, the departure goes with every cart call, and the checkout sends back the total it showed.
import { describe, it, expect, beforeEach, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import axios from "axios";
import { createAppStore as createStore } from "../../resources/js/store.js";
import { setCartAt } from "../../resources/js/api/cart.js";
import { setLocale } from "../../resources/js/utils/i18n.js";
import { buildOrder, generalErrors } from "../../resources/js/pages/Payment/Payment.utils.js";
import OrderSummary from "../../resources/js/components/OrderSummary/OrderSummary.vue";

vi.mock("axios", () => ({ default: { get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() } }));

const PIZZA = { id: 5, name: "Pizza", price: 10, orderable: true, restaurant_id: 7, restaurant_slug: "luigi" };
const pricing = (over = {}) => ({
    subtotal: 20, discount: 4, total: 16, hints: [], applied: [{ id: 1, label: "Twenty off", amount: 4, eligible: 20 }],
    lines: [], ...over
});
const cart = (over = {}) => ({
    cart: {
        owner: "guest", version: 1, restaurant: { id: 7, slug: "luigi", name: "Luigi" },
        items: [{ line: "5:", plate_id: 5, quantity: 2, options: null, options_key: "", details: null, unit_price: 10, line_total: 20, plate: PIZZA,
            pricing: { unit_discount: 2, discount: 4, total: 16, promotion_id: 1 } }],
        count: 2, total: 20, pricing: pricing(), ...over
    },
    notices: []
});
const stubs = { Icon: true, QuantityStepper: true, RouterLink: true };

let store;
beforeEach(async () => {
    setLocale("en");
    setCartAt(null);
    vi.clearAllMocks();
    store = createStore();
    axios.get.mockResolvedValue({ data: cart() });
    await store.dispatch("loadCart");
});

describe("the bag priced by the server", () => {
    it("pays the priced total, not the list prices", () => {
        expect(store.getters.cartAmount).toBe(20);
        expect(store.getters.cartPayable).toBe(16);
        expect(store.getters.cartDiscount).toBe(4);
    });

    it("while a change is on its way the list prices are shown, never a discount of the browser", () => {
        store.commit("setCartOverride", { plate: PIZZA, quantity: 3, seq: 1 });

        expect(store.getters.pricingPending).toBe(true);
        expect(store.getters.cartPricing).toBeNull();
        expect(store.getters.cartPayable).toBe(30);
    });

    it("the summary shows the old and the new price of a line, the offers and the total", async () => {
        const wrapper = mount(OrderSummary, { global: { plugins: [store], stubs } });
        await flushPromises();

        expect(wrapper.find(".ui-price--was").text()).toContain("€20.00");
        expect(wrapper.find(".summary-offer--saving").text()).toContain("Twenty off");
        expect(wrapper.find(".summary-offer--saving").text()).toContain("−€4.00");
        expect(wrapper.find(".summary-amount").text()).toBe("€16.00");
        expect(wrapper.find(".summary-saved").text()).toContain("€4.00");
    });

    it("the first hint says why an offer did not apply", async () => {
        axios.get.mockResolvedValue({ data: cart({ pricing: pricing({ discount: 0, total: 20, applied: [], hints: [{ id: 2, code: "min_subtotal", params: { missing: 4.5 } }] }) }) });
        await store.dispatch("loadCart");
        const wrapper = mount(OrderSummary, { global: { plugins: [store], stubs } });

        expect(wrapper.find(".summary-hint").text()).toBe("Add €4.5 to get an offer");
    });
});

describe("the departure of the bag", () => {
    const SLOT = new Date(Date.now() + 36 * 3600 * 1000).toISOString();

    it("goes with every cart call and prices the bag again when it changes", async () => {
        await store.dispatch("chooseDeparture", { slug: "luigi", at: SLOT });

        expect(store.state.departure).toEqual({ slug: "luigi", at: SLOT });
        expect(axios.get).toHaveBeenLastCalledWith("/api/cart", { params: { at: SLOT } });
    });

    it("forgetting it prices the bag on the default departure", async () => {
        await store.dispatch("chooseDeparture", { slug: "luigi", at: SLOT });
        await store.dispatch("chooseDeparture", null);

        expect(axios.get).toHaveBeenLastCalledWith("/api/cart");
    });
});

describe("checkout", () => {
    const customer = { customer_name: "Mario" };

    it("sends the total the customer saw", () => {
        expect(buildOrder([{ plate: PIZZA, quantity: 1, options: null }], customer, "nonce", null, 16).expected_total).toBe(16);
        expect("expected_total" in buildOrder([{ plate: PIZZA, quantity: 1, options: null }], customer, "nonce")).toBe(false);
    });

    it("a changed total is a general error shown above the pay button", () => {
        expect(generalErrors({ total: ["The total changed."] })).toEqual(["The total changed."]);
    });
});

describe("the menu follows the chosen departure", () => {
    it("asks the menu with `at` only for the restaurant the departure was chosen for", async () => {
        const { fetchRestaurantMenu } = await import("../../resources/js/api/catalog.js");
        axios.get.mockReset();
        axios.get.mockResolvedValue({ data: {} });

        await fetchRestaurantMenu("mc", 2, "2030-01-01T18:00:00Z");
        await fetchRestaurantMenu("mc", 1);

        expect(axios.get).toHaveBeenNthCalledWith(1, "/api/restaurantsMenu/mc?page=2&at=2030-01-01T18%3A00%3A00Z");
        expect(axios.get).toHaveBeenNthCalledWith(2, "/api/restaurantsMenu/mc?page=1");
    });
});
