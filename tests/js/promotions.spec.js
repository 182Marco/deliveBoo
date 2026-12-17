// Promotions on the customer site (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7): the dish card with the offer,
// the offers of the home, the strip of the restaurant page. axios is mocked.
import { describe, it, expect, beforeEach, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import axios from "axios";
import { createAppStore as createStore } from "../../resources/js/store.js";
import { setLocale } from "../../resources/js/utils/i18n.js";
import DealsSection from "../../resources/js/components/DealsSection/DealsSection.vue";
import Plate from "../../resources/js/components/Plate/Plate.vue";
import PromoStrip from "../../resources/js/components/PromoStrip/PromoStrip.vue";

vi.mock("axios", () => ({ default: { get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() } }));

const stubs = { FoodImage: true, Icon: true, SaveButton: true, RouterLink: { template: "<a><slot /></a>" }, StarsBox: true };
const PIZZA = { id: 5, name: "Pizza", price: 10, restaurant_id: 7, restaurant_slug: "luigi", orderable: true, promo: null };

beforeEach(() => {
    setLocale("en");
    vi.clearAllMocks();
    axios.get.mockResolvedValue({ data: { cart: { owner: "guest", version: 0, restaurant: null, items: [], count: 0, total: 0, pricing: null }, notices: [] } });
});

describe("dish card with an offer", () => {
    const mountCard = plate => mount(Plate, { props: { plate }, global: { plugins: [createStore()], stubs } });

    it("without an offer shows only the price", () => {
        const wrapper = mountCard(PIZZA);
        expect(wrapper.find(".ui-price--was").exists()).toBe(false);
        expect(wrapper.find(".dish-deal").exists()).toBe(false);
        expect(wrapper.find(".dish-price").text()).toBe("€10.00");
    });

    it("with an offer crosses out the list price, shows the new one and the percentage", () => {
        const wrapper = mountCard({ ...PIZZA, promo: { promotion_id: 1, list_price: 10, price: 8, discount: 2 } });
        expect(wrapper.find(".ui-price--was").text()).toContain("€10.00");
        expect(wrapper.find(".dish-price").text()).toBe("€8.00");
        expect(wrapper.find(".dish-deal").text()).toBe("-20%");
    });

    it("a dish that cannot be ordered shows no offer", () => {
        const wrapper = mountCard({ ...PIZZA, orderable: false, promo: { promotion_id: 1, list_price: 10, price: 8, discount: 2 } });
        expect(wrapper.find(".dish-deal").exists()).toBe(false);
        expect(wrapper.find(".dish-price").text()).toBe("€10.00");
    });
});

describe("offers of the home", () => {
    const deal = (id, over = {}) => ({
        restaurant: { id, name: `Rest ${id}`, slug: `rest-${id}`, city: "Zurich", img: null, rating_avg: 4.5, rating_count: 10 },
        deal: { id, label: "-20%", summary: "20% off on the whole menu", for_you: false, valid_now: true, served_at: "2030-01-01T10:00:00Z", ...over }
    });

    it("lists the offers with their badge and sentence", async () => {
        axios.get.mockResolvedValueOnce({ data: { deals: [deal(1), deal(2, { for_you: true, label: "-€5.00" })] } });
        const wrapper = mount(DealsSection, { global: { stubs } });
        await flushPromises();

        expect(axios.get).toHaveBeenCalledWith("/api/deals");
        expect(wrapper.findAll(".deal")).toHaveLength(2);
        expect(wrapper.text()).toContain("20% off on the whole menu");
        expect(wrapper.findAll(".deal-badge").map(e => e.text())).toEqual(["-20%", "-€5.00"]);
        expect(wrapper.findAll(".deal-chip")).toHaveLength(1);
    });

    it("an offer that starts later says when", async () => {
        axios.get.mockResolvedValueOnce({ data: { deals: [deal(1, { valid_now: false })] } });
        const wrapper = mount(DealsSection, { global: { stubs } });
        await flushPromises();

        expect(wrapper.find(".deal-later").text()).toMatch(/^Valid /);
    });

    it("shows nothing without offers or when the call fails", async () => {
        axios.get.mockResolvedValueOnce({ data: { deals: [] } });
        const empty = mount(DealsSection, { global: { stubs } });
        await flushPromises();
        expect(empty.find(".deals").exists()).toBe(false);

        axios.get.mockRejectedValueOnce(new Error("offline"));
        vi.spyOn(console, "error").mockImplementation(() => {});
        const failed = mount(DealsSection, { global: { stubs } });
        await flushPromises();
        expect(failed.find(".deals").exists()).toBe(false);
    });
});

describe("promotions of the restaurant page", () => {
    const promotion = (id, over = {}) => ({ id, label: "-15%", summary: "15% off on the whole menu", locked: false, valid_now: true, served_at: "2030-01-01T10:00:00Z", ...over });
    const mountStrip = promotions => mount(PromoStrip, { props: { promotions }, global: { stubs, mocks: { $route: { fullPath: "/restaurant/luigi" } } } });

    it("is hidden without promotions", () => {
        expect(mountStrip([]).find(".promos").exists()).toBe(false);
    });

    it("a locked promotion asks to log in and comes back to the page", () => {
        const wrapper = mountStrip([promotion(1), promotion(2, { locked: true, summary: "for lapsed customers" })]);
        const unlock = wrapper.findAll(".promo-unlock");

        expect(wrapper.findAll(".promo")).toHaveLength(2);
        expect(unlock).toHaveLength(1);
        expect(unlock[0].attributes("href")).toBe("/login?back=%2Frestaurant%2Fluigi");
    });
});
