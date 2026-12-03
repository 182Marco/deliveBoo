// Dish customisation on the site (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the options key (same text as the server),
// the price preview, lines of the bag by plate + options, the customisation sheet. axios is mocked.
import { describe, it, expect, beforeEach, vi } from "vitest";
import { readFileSync } from "node:fs";
import { mount } from "@vue/test-utils";
import axios from "axios";
import cases from "../fixtures/plate-options.json";
import { createAppStore as createStore } from "../../resources/js/store.js";
import { describeOptions, lineKey, optionsKey, optionsLabels, optionsPayload, unitPrice } from "../../resources/js/utils/plateOptions.js";
import { groupLines } from "../../resources/js/utils/cart.js";
import { setLocale, t } from "../../resources/js/utils/i18n.js";
import { startingState, toggleId, withExtra } from "../../resources/js/components/PlateCustomizer/PlateCustomizer.utils.js";
import PlateCustomizer from "../../resources/js/components/PlateCustomizer/PlateCustomizer.vue";
import Plate from "../../resources/js/components/Plate/Plate.vue";

vi.mock("axios", () => ({ default: { get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() } }));

const BURGER = {
    id: 12,
    name: "Burger",
    price: 8,
    restaurant_id: 7,
    restaurant_slug: "mc-donalds",
    orderable: true,
    customizable: true,
    removable: [{ id: 3, name: "Onion" }, { id: 4, name: "Pickles" }],
    extras: [
        { id: 21, name: "Cheddar", price: 1.5, max: 2, allergens: ["Milk"] },
        { id: 22, name: "Bacon", price: 2, max: 3, allergens: [] }
    ]
};
const OPTIONS = { remove: [3], add: { 21: 2 } };

// an answer of /api/cart with these [plate, quantity, options] lines, shaped like CartService::snapshot()
const answer = (lines, version = 1) => ({
    data: {
        cart: {
            owner: "guest",
            version,
            restaurant: lines.length ? { id: 7, slug: "mc-donalds", name: "Mc" } : null,
            items: lines.map(([plate, quantity, options = null]) => ({
                line: lineKey(plate.id, options),
                plate_id: plate.id,
                quantity,
                options: options ?? { remove: [], add: {} },
                details: describeOptions(plate, options),
                unit_price: unitPrice(plate, options),
                plate
            })),
            count: lines.reduce((acc, [, q]) => acc + q, 0),
            total: 0
        },
        notices: []
    }
});

let store;
const serverStore = async (initial = answer([])) => {
    axios.get.mockResolvedValueOnce(initial);
    await store.dispatch("loadCart");
};

beforeEach(() => {
    localStorage.clear();
    axios.get.mockReset();
    axios.put.mockReset();
    axios.delete.mockReset();
    vi.spyOn(console, "error").mockImplementation(() => {});
    setLocale("en");
    store = createStore();
});

describe("options of a dish", () => {
    it("builds the same key as App\\Plates\\PlateOptions on the server", () => {
        for (const { options, key } of cases) expect(optionsKey(options)).toBe(key);
        expect(lineKey(12, OPTIONS)).toBe("12:r3|a21x2");
        expect(lineKey(12)).toBe("12:");
    });

    it("extras raise the price, removals are free", () => {
        expect(unitPrice(BURGER, { remove: [3, 4] })).toBe(8);
        expect(unitPrice(BURGER, OPTIONS)).toBe(11);
        expect(unitPrice(BURGER, { add: { 21: 1, 22: 3 } })).toBe(15.5);
        // an extra the dish no longer offers counts nothing
        expect(unitPrice(BURGER, { add: { 99: 1 } })).toBe(8);
    });

    it("sends nothing for the plate as on the menu and short texts for the bag", () => {
        expect(optionsPayload({ remove: [], add: { 21: 0 } })).toBeNull();
        expect(optionsPayload(OPTIONS)).toEqual({ remove: [3], add: { 21: 2 } });
        expect(optionsLabels(describeOptions(BURGER, OPTIONS), t)).toEqual(["Without Onion", "+ Cheddar ×2"]);
    });

    it("sheet helpers: toggles, limits and the state of the edited line", () => {
        expect(toggleId([3], 3)).toEqual([]);
        expect(toggleId([], 4)).toEqual([4]);
        expect(withExtra({ 21: 2 }, 21, 3, 2)).toEqual({ 21: 2 });
        expect(withExtra({ 21: 1 }, 21, 0, 2)).toEqual({});
        const lines = [{ line: "12:r3|a21x2", options: OPTIONS, quantity: 2 }];
        expect(startingState({ plate: BURGER, line: "12:r3|a21x2" }, lines)).toEqual({ options: OPTIONS, quantity: 2 });
        expect(startingState({ plate: BURGER, line: null }, lines)).toEqual({ options: { remove: [], add: {} }, quantity: 1 });
    });
});

describe("lines of the bag", () => {
    it("keeps the lines of the same dish together, plain line first", () => {
        const FRIES = { id: 11, name: "Fries", price: 2.5, restaurant_id: 7 };
        const line = (plate, options) => ({ line: lineKey(plate.id, options), plate, quantity: 1 });
        const mixed = [line(BURGER, OPTIONS), line(FRIES), line(BURGER), line(FRIES, { remove: [5] }), line(BURGER, { add: { 22: 1 } })];

        expect(groupLines(mixed).map(l => l.line)).toEqual(["12:", "12:r3|a21x2", "12:a22x1", "11:", "11:r5"]);
    });

    it("a version added while other dishes are in the bag shows next to its dish at once", async () => {
        const FRIES = { ...BURGER, id: 11, name: "Fries", customizable: false, removable: [], extras: [] };
        await serverStore(answer([[BURGER, 1], [FRIES, 2]]));
        axios.put.mockReturnValueOnce(new Promise(() => {}));

        store.dispatch("addConfigured", { plate: BURGER, options: OPTIONS });
        await new Promise(r => setTimeout(r, 0));

        expect(store.getters.cartLines.map(l => l.line)).toEqual(["12:", "12:r3|a21x2", "11:"]);
    });


    it("the same plate with other options is another line; portionsOf counts them all", async () => {
        await serverStore(answer([[BURGER, 1]]));
        axios.put.mockResolvedValueOnce(answer([[BURGER, 1], [BURGER, 2, OPTIONS]], 2));

        await store.dispatch("addConfigured", { plate: BURGER, options: OPTIONS, quantity: 2 });

        expect(axios.put).toHaveBeenCalledWith("/api/cart/items/12", { quantity: 2, options: { remove: [3], add: { 21: 2 } } });
        expect(store.getters.cartLines.map(l => [l.line, l.quantity, l.unitPrice])).toEqual([
            ["12:", 1, 8],
            ["12:r3|a21x2", 2, 11]
        ]);
        expect(store.getters.portionsOf(12)).toBe(3);
        expect(store.getters.cartAmount).toBe(30);
    });

    it("shows a new customised line at once, before the server answers", async () => {
        await serverStore();
        axios.put.mockReturnValueOnce(new Promise(() => {}));

        store.dispatch("addConfigured", { plate: BURGER, options: OPTIONS });
        await new Promise(r => setTimeout(r, 0));

        const [line] = store.getters.cartLines;
        expect(line.line).toBe("12:r3|a21x2");
        expect(line.unitPrice).toBe(11);
        expect(optionsLabels(line.details, t)).toEqual(["Without Onion", "+ Cheddar ×2"]);
    });

    it("the stepper of a line keeps its options; the last portion deletes that line only", async () => {
        await serverStore(answer([[BURGER, 1], [BURGER, 1, OPTIONS]]));
        axios.delete.mockResolvedValueOnce(answer([[BURGER, 1]], 2));

        await store.dispatch("setLineQuantity", { line: "12:r3|a21x2", quantity: 0 });

        expect(axios.delete).toHaveBeenCalledWith("/api/cart/items/12", { params: { options: "r3|a21x2" } });
        expect(store.getters.cartLines.map(l => l.line)).toEqual(["12:"]);
    });

    it("editing a line sends one replace and shows the new options at once", async () => {
        await serverStore(answer([[BURGER, 2]]));
        let done;
        axios.put.mockReturnValueOnce(new Promise(r => (done = r)));

        const edit = store.dispatch("replaceLine", { line: "12:", options: OPTIONS, quantity: 2 });
        await new Promise(r => setTimeout(r, 0));

        expect(axios.put).toHaveBeenCalledWith("/api/cart/items/12/replace", { from: "", options: { remove: [3], add: { 21: 2 } }, quantity: 2 });
        expect(store.getters.cartLines.map(l => [l.line, l.quantity])).toEqual([["12:r3|a21x2", 2]]);
        done(answer([[BURGER, 2, OPTIONS]], 2));
        await edit;
        expect(store.state.cartOverrides).toEqual({});
    });
});

describe("customisation sheet", () => {
    const mountSheet = async () => {
        await serverStore();
        const wrapper = mount(PlateCustomizer, {
            global: { plugins: [store], mocks: { $route: { fullPath: "/menu" } }, stubs: { FoodImage: true, Icon: true } }
        });
        store.commit("openCustomizer", { plate: BURGER });
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        return wrapper;
    };

    it("the price goes up with the extras and stays the same when something is left out", async () => {
        const wrapper = await mountSheet();
        const submit = () => wrapper.find(".custom-submit").text();
        expect(submit()).toContain("€8.00");

        await wrapper.find("input[type=checkbox]").setValue(true);
        expect(submit()).toContain("€8.00");

        const plus = wrapper.findAll(".custom-list")[1].findAll("button")[1];
        await plus.trigger("click");
        await plus.trigger("click");
        expect(submit()).toContain("€11.00");
        // the cheddar stops at its limit (2)
        expect(plus.attributes("disabled")).toBeDefined();
        expect(wrapper.text()).toContain("Contains: Milk");
    });

    it("with three versions in the bag a new one shows the limit instead of the options", async () => {
        await serverStore(answer([[BURGER, 1, OPTIONS], [BURGER, 1, { add: { 22: 1 } }], [BURGER, 1, { add: { 22: 2 } }]]));
        const wrapper = mount(PlateCustomizer, {
            global: { plugins: [store], mocks: { $route: { fullPath: "/menu" } }, stubs: { FoodImage: true, Icon: true, RouterLink: true } }
        });
        store.commit("openCustomizer", { plate: BURGER });
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain("Limit reached for this dish");
        expect(wrapper.text()).toContain("You already have 3 different versions");
        expect(wrapper.find(".custom-submit").exists()).toBe(false);
        expect(wrapper.find("input[type=checkbox]").exists()).toBe(false);

        // editing one of them is still possible
        store.commit("closeCustomizer");
        await wrapper.vm.$nextTick();
        store.commit("openCustomizer", { plate: BURGER, line: "12:r3|a21x2" });
        await wrapper.vm.$nextTick();
        expect(wrapper.find(".custom-submit").exists()).toBe(true);
    });

    it("adds the line with its options and closes", async () => {
        const wrapper = await mountSheet();
        axios.put.mockResolvedValueOnce(answer([[BURGER, 1, { remove: [3], add: {} }]], 2));

        await wrapper.find("input[type=checkbox]").setValue(true);
        await wrapper.find(".custom-submit").trigger("click");
        await new Promise(r => setTimeout(r, 0));

        expect(axios.put).toHaveBeenCalledWith("/api/cart/items/12", { quantity: 1, options: { remove: [3], add: {} } });
        expect(store.state.customizing).toBeNull();
    });
});

describe("dish card", () => {
    const mountCard = async () => {
        await serverStore();
        return mount(Plate, { props: { plate: BURGER }, global: { plugins: [store], stubs: { FoodImage: true, Icon: true, SaveButton: true } } });
    };

    it("+ adds the dish as on the menu at once, without the sheet", async () => {
        const wrapper = await mountCard();
        axios.put.mockResolvedValueOnce(answer([[BURGER, 1]], 2));

        await wrapper.find(".dish-add").trigger("click");
        await new Promise(r => setTimeout(r, 0));

        expect(axios.put).toHaveBeenCalledWith("/api/cart/items/12", { quantity: 1 });
        expect(store.state.customizing).toBeNull();
        expect(wrapper.find(".stepper").exists()).toBe(true);
    });

    it("the pencil opens the sheet; a customised line does not change the stepper of the plain dish", async () => {
        const wrapper = await mountCard();
        await wrapper.find(".dish-edit").trigger("click");
        expect(store.state.customizing).toEqual({ plate: BURGER, line: null });

        store.commit("setServerCart", answer([[BURGER, 1, OPTIONS]], 3).data.cart);
        await wrapper.vm.$nextTick();
        expect(wrapper.find(".dish-add").exists()).toBe(true);
    });

    it("+ and its green stepper stay bottom right; the pencil stays top right with the versions below it", async () => {
        const BACON = { add: { 22: 1 } };
        const wrapper = await mountCard();
        store.commit("setServerCart", answer([[BURGER, 2], [BURGER, 1, OPTIONS], [BURGER, 3, BACON]], 3).data.cart);
        await wrapper.vm.$nextTick();

        // bottom right: only the dish as on the menu, no pencil next to it
        const quick = wrapper.find(".dish-action");
        expect(quick.findAll(".dish-edit")).toHaveLength(0);
        expect(quick.find(".stepper").classes()).not.toContain("stepper--light");

        // top right: the pencil for a new version first, then one row per version (pencil + white stepper)
        const custom = wrapper.find(".dish-custom");
        expect(custom.classes()).toContain("dish-custom--compact");
        expect(quick.classes()).toContain("dish-action--compact");
        // white and green steppers shrink in a narrow card (container query on .dish)
        expect(quick.find(".stepper").classes()).toContain("stepper--fit");
        expect(custom.element.children[0].classList.contains("dish-edit")).toBe(true);
        const rows = custom.findAll(".dish-row");
        expect(rows).toHaveLength(2);
        expect(rows[0].element.children[0].classList.contains("dish-edit")).toBe(true);
        expect(rows[0].find(".dish-edit").attributes("title")).toBe("Without Onion · + Cheddar ×2");
        expect(rows[0].find(".stepper").classes()).toContain("stepper--light");
    });

    it("at first: the pencil top right and the + bottom right", async () => {
        const wrapper = await mountCard();
        expect(wrapper.find(".dish-custom > .dish-edit").exists()).toBe(true);
        expect(wrapper.findAll(".dish-row")).toHaveLength(0);
        expect(wrapper.find(".dish-action .dish-add").exists()).toBe(true);
        expect(wrapper.find(".dish-custom").classes()).not.toContain("dish-custom--compact");
    });

    it("the white stepper changes its own version; the last portion deletes it", async () => {
        const wrapper = await mountCard();
        store.commit("setServerCart", answer([[BURGER, 1, OPTIONS]], 3).data.cart);
        await wrapper.vm.$nextTick();
        axios.put.mockResolvedValueOnce(answer([[BURGER, 2, OPTIONS]], 4));

        const [minus, plus] = wrapper.findAll(".dish-row")[0].find(".stepper").findAll("button");
        await plus.trigger("click");
        await new Promise(r => setTimeout(r, 0));
        expect(axios.put).toHaveBeenCalledWith("/api/cart/items/12", { quantity: 2, options: { remove: [3], add: { 21: 2 } } });

        store.commit("setServerCart", answer([[BURGER, 1, OPTIONS]], 5).data.cart);
        await wrapper.vm.$nextTick();
        axios.delete.mockResolvedValueOnce(answer([], 6));
        await minus.trigger("click");
        await new Promise(r => setTimeout(r, 0));
        expect(axios.delete).toHaveBeenCalledWith("/api/cart/items/12", { params: { options: "r3|a21x2" } });
    });

    it("the pencil of a version reopens the sheet on it", async () => {
        const wrapper = await mountCard();
        store.commit("setServerCart", answer([[BURGER, 1, OPTIONS]], 3).data.cart);
        await wrapper.vm.$nextTick();

        await wrapper.findAll(".dish-row")[0].find(".dish-edit").trigger("click");
        expect(store.state.customizing).toEqual({ plate: BURGER, line: "12:r3|a21x2" });
    });

    it("the heart sits on the left of the photo", () => {
        const css = readFileSync("resources/js/components/Plate/Plate.css", "utf8");
        expect(css).toMatch(/\.dish-save \{[^}]*left: var\(--space-3\)/);
    });

    it("a dish without options has no pencil", async () => {
        await serverStore();
        const wrapper = mount(Plate, {
            props: { plate: { ...BURGER, customizable: false, removable: [], extras: [] } },
            global: { plugins: [store], stubs: { FoodImage: true, Icon: true, SaveButton: true } }
        });
        expect(wrapper.find(".dish-edit").exists()).toBe(false);
    });
});

describe("narrow dish card", () => {
    it("shrinks the controls only inside a card under 280px", () => {
        const plate = readFileSync("resources/js/components/Plate/Plate.css", "utf8");
        const stepper = readFileSync("resources/js/components/QuantityStepper/QuantityStepper.css", "utf8");
        expect(plate).toMatch(/container: dish \/ inline-size/);
        expect(plate).toMatch(/@container dish \(max-width: 279px\)[\s\S]*\.dish-edit--compact \{\s*width: 28px/);
        expect(stepper).toMatch(/@container dish \(max-width: 279px\)[\s\S]*\.stepper-btn--fit \{\s*width: 24px/);
    });
});
