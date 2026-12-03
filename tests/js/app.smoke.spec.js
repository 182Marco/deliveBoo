// Smoke test of the whole SPA: real router + real store, API answered by fixtures.
// Every route must render its page without Vue warnings or errors.
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import axios from "axios";
import App from "../../resources/js/App.vue";
import { router } from "../../resources/js/routes.js";
import { createAppStore as createStore } from "../../resources/js/store.js";

vi.mock("axios", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("braintree-web", () => ({
    default: {
        client: { create: vi.fn(() => Promise.resolve({})) },
        hostedFields: { create: vi.fn(() => Promise.resolve({ tokenize: vi.fn() })) }
    }
}));

const REST = { id: 7, name: "Mc Donald's", slug: "mc-donalds", city: "Modena", address: "via Moro 52", phone: "1", img: "https://example.com/r.jpg", average: 4.2, count: 12 };
const PLATE = { id: 11, name: "Fries", price: 2.5, restaurant_id: 7, description: "d", ingredients: "i", img: "https://example.com/p.jpg", visible: 1 };
const ORDER = { id: 42, placed_at: "2026-11-20T19:30:00+01:00", delivered_at: "2026-11-20T20:05:00+01:00", price: 7.5, status: "paid", fulfillment_status: "delivered", address: "Langstrasse 1", restaurant: { name: "Mc Donald's", slug: "mc-donalds", img: null }, lines: [{ name: "Fries", quantity: 3, unit_price: 2.5 }], review: null, can_review: true };
const REVIEWS = { summary: { average: 4.2, count: 2, distribution: { 5: 1, 4: 1, 3: 0, 2: 0, 1: 0 } }, reviews: { data: [{ id: 1, rating: 5, comment: "Hot food, quick rider.", created_at: "2026-11-20T21:00:00+01:00", author: { name: "Anna B.", avatar_seed: "user-1", avatar_overrides: {} }, reply: "Thank you!", replied_at: null }], current_page: 1, last_page: 1, per_page: 4, total: 1 } };
// an offer as App\Promotions\Deals sends it (home card, restaurant page) and a dish priced with it
const DEAL = { id: 3, name: "Pizza week", kind: "percent", scope: "items", value: 20, percent: 20, audience: "all", min_subtotal: 25, min_items: null, stackable: false, targets: { plates: [], courses: ["pizza"], excluded_plates: [], excluded_courses: [] }, course_names: { pizza: "Pizza" }, starts_at: null, ends_at: null, weekdays: 31, time_from: "18:00", time_to: "20:00", ends_today: false, for_you: false, now: false };
const PROMO_PLATE = { ...PLATE, id: 12, promo: { promotion_id: 3, price: 2, discount: 0.5, conditional: true } };
const PAGE = (data) => ({ data, current_page: 1, last_page: 2, per_page: 4, total: 5 });

function api(url) {
    if (url === "/api/types") return { data: { types: [{ id: 1, name: "Fast Food", img: "https://example.com/t.jpg" }] } };
    if (url === "/api/restaurantsTopRated") return { data: [REST] };
    if (url.startsWith("/api/restaurantsMenu/")) return { data: { rating: { average: 4.2, count: 12 }, location: REST, types: ["Fast Food"], menu: PAGE([PLATE, PROMO_PLATE]), promotions: [{ ...DEAL, locked: false, applies: true }, { ...DEAL, id: 4, audience: "new", locked: true, applies: true }] } };
    if (url === "/api/deals") return { data: [{ restaurant: { ...REST, types: ["Fast Food"] }, deal: DEAL }] };
    if (/^\/api\/restaurants\/[^/]+\/reviews$/.test(url)) return { data: REVIEWS };
    if (url.startsWith("/api/restaurants/")) return { data: PAGE([REST]) };
    if (url === "/api/me") return { data: { user: null } };
    if (url === "/api/me/orders") return { data: PAGE([ORDER]) };
    if (url === "/api/me/saved") return { data: { restaurants: [{ id: REST.id, name: REST.name, slug: REST.slug, city: "Zürich", img: null, average: 4.2, count: 12 }], plates: [{ id: PLATE.id, name: PLATE.name, img: null, price: 2.5, orderable: false, restaurant: { name: REST.name, slug: REST.slug } }] } };
    if (url === "/api/payments/config") return { data: { driver: "fake", authorization: null } };
    // server cart switched off (CART_SERVER=false): the site keeps the local cart
    if (url === "/api/cart") throw Object.assign(new Error("Not Found"), { response: { status: 404, data: {} } });
    throw new Error("unexpected GET " + url);
}

let warnings;
beforeEach(() => {
    localStorage.clear();
    axios.get.mockImplementation(url => Promise.resolve(api(url)));
    window.scrollTo = vi.fn();
    warnings = [];
    vi.spyOn(console, "warn").mockImplementation((...a) => warnings.push(a.join(" ")));
    vi.spyOn(console, "error").mockImplementation((...a) => warnings.push(a.join(" ")));
    vi.spyOn(console, "log").mockImplementation(() => {});
});
afterEach(() => vi.restoreAllMocks());

async function render(path, prepare = () => {}) {
    const store = createStore();
    prepare(store);
    await router.push(path);
    await router.isReady();
    const wrapper = mount(App, { global: { plugins: [store, router] }, attachTo: document.body });
    await flushPromises();
    await flushPromises();
    return wrapper;
}

const withCart = store => {
    store.commit("addPlate", { ...PLATE });
};

describe("every SPA route renders without Vue warnings", () => {
    const cases = [
        ["/", "home"],
        ["/chosen-restaurant-menu-and-details/mc-donalds", "restMenu"],
        ["/Restaurants-matching-the-single-type-you-choose/1", "singleType"],
        ["/your-cart", "cart", withCart],
        ["/payment", "payment", withCart],
        ["/well-done!Successfull-payment!Your-order-has-been-confirmed", "success"],
        ["/my-orders", "myOrders"],
        ["/saved", "saved"],
        ["/this/page/does/not/exist", undefined]
    ];

    for (const [path, name, prepare] of cases) {
        it(path, async () => {
            const wrapper = await render(path, prepare);
            expect(router.currentRoute.value.name).toBe(name);
            // the page component of the route is really rendered inside <router-view>
            const page = router.currentRoute.value.matched[0].components.default;
            expect(wrapper.findComponent(page).exists()).toBe(true);
            expect(wrapper.html().length).toBeGreaterThan(100);
            expect(warnings).toEqual([]);
            wrapper.unmount();
        });
    }

    it("home shows the top rated restaurants from the API", async () => {
        const wrapper = await render("/");
        expect(axios.get).toHaveBeenCalledWith("/api/types");
        expect(axios.get).toHaveBeenCalledWith("/api/restaurantsTopRated");
        expect(wrapper.text()).toContain("Mc Donald's");
        // the offers of today right after the hero, labels written by the site
        const deals = wrapper.find("#deals");
        expect(deals.exists()).toBe(true);
        expect(deals.text()).toContain("−20%");
        expect(deals.text()).toContain("On Pizza");
        expect(deals.text()).toContain("min. order €25");
        expect(deals.text()).toContain("From 18:00");
        wrapper.unmount();
    });

    it("home hides the deals section without offers", async () => {
        axios.get.mockImplementation(url => Promise.resolve(url === "/api/deals" ? { data: [] } : api(url)));
        const wrapper = await render("/");
        expect(wrapper.find("#deals").exists()).toBe(false);
        wrapper.unmount();
    });

    it("a cuisine page opened from its address lists the restaurants of that cuisine", async () => {
        // a stale selection from a previous visit must not win over the address
        const wrapper = await render("/Restaurants-matching-the-single-type-you-choose/1", store => store.commit("addType", 3));
        expect(axios.get).toHaveBeenCalledWith(expect.stringMatching(/^\/api\/restaurants\/1(\?|$)/));
        expect(wrapper.text()).toContain("Mc Donald's");
        expect(wrapper.text()).not.toContain("Choose a cuisine to start");
        wrapper.unmount();
    });

    it("restaurant menu shows its plates", async () => {
        const wrapper = await render("/chosen-restaurant-menu-and-details/mc-donalds");
        expect(axios.get).toHaveBeenCalledWith("/api/restaurantsMenu/mc-donalds?page=1");
        expect(wrapper.text()).toContain("Fries");
        // offers under the hero: a guest is invited to log in for the reserved one
        expect(wrapper.text()).toContain("Offers at this restaurant");
        expect(wrapper.text()).toContain("Mon–Fri · 18:00–20:00");
        expect(wrapper.text()).toContain("Log in to unlock");
        // the dish priced by the API: struck menu price, offer price, badge of its promotion
        expect(wrapper.find("s.ui-price--was").text()).toBe("€2.50");
        expect(wrapper.text()).toContain("Was €2.50, now €2.00");
        expect(wrapper.find(".dish-flag--deal").text()).toBe("−20%");
        expect(wrapper.text()).toContain("Conditions apply");
        wrapper.unmount();
    });
});
