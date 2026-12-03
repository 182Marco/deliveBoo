// Labels of the offers on the site (resources/js/utils/deals.js, §7): the server sends structured data, the site
// writes the words. English by default, Italian to check the list and day names of another language.
import { describe, expect, it } from "vitest";
import { dealBadge, dealChip, dealConditions, dealTarget, dealWhen, money, weekdaysText } from "../../resources/js/utils/deals.js";
import { translate } from "../../resources/js/utils/i18n.js";

const en = (key, params) => translate("en", key, params);
const it_ = (key, params) => translate("it", key, params);

const deal = (rules = {}) => ({
    kind: "percent",
    scope: "items",
    value: 20,
    targets: { plates: [], courses: [], excluded_plates: [], excluded_courses: [] },
    course_names: {},
    weekdays: 127,
    time_from: null,
    time_to: null,
    ends_at: null,
    ends_today: false,
    min_subtotal: null,
    min_items: null,
    ...rules
});

describe("offer labels", () => {
    it("badge by kind", () => {
        expect(dealBadge(deal(), en)).toBe("−20%");
        expect(dealBadge(deal({ value: 12.5 }), en)).toBe("−13%");
        expect(dealBadge(deal({ kind: "amount_off", scope: "order", value: 5 }), en)).toBe("€5 off");
        expect(dealBadge(deal({ kind: "amount_off", scope: "order", value: 4.5 }), it_)).toBe("−€4.50");
        expect(dealBadge(deal({ kind: "special_price", value: 8 }), en)).toBe("Special price");
        expect(money(20)).toBe("€20");
    });

    it("what it is on, with the category names sent by the server", () => {
        expect(dealTarget(deal(), en, "en")).toBe("On the whole menu");
        expect(dealTarget(deal({ scope: "order" }), en, "en")).toBe("On the whole order");
        expect(dealTarget(deal({ targets: { plates: [1, 2], courses: [] } }), en, "en")).toBe("On 2 dishes");
        expect(dealTarget(deal({ targets: { plates: [1], courses: [] } }), en, "en")).toBe("On 1 dish");
        const pizzas = deal({ targets: { plates: [], courses: ["pizza", "pasta"] }, course_names: { pizza: "Pizza", pasta: "Pasta" } });
        expect(dealTarget(pizzas, en, "en")).toBe("On Pizza and Pasta");
        expect(dealTarget(pizzas, it_, "it")).toBe("Su Pizza e Pasta");
    });

    it("conditions in short", () => {
        const rules = deal({
            min_subtotal: 25,
            min_items: 2,
            targets: { plates: [], courses: [], excluded_courses: ["beer"] },
            course_names: { beer: "Beer" }
        });
        expect(dealConditions(rules, en, "en")).toEqual(["except Beer", "min. order €25", "from 2 items"]);
        expect(dealConditions(deal(), en, "en")).toEqual([]);
    });

    it("days, hours and last day in Zurich", () => {
        expect(weekdaysText(127, "en")).toBe("");
        expect(weekdaysText(0b0011111, "en")).toBe("Mon–Fri");
        expect(weekdaysText(0b1100000, "en")).toBe("Sat, Sun");
        expect(weekdaysText(0b0011111, "it")).toBe("lun–ven");
        // ends_at = midnight of Zurich after the last day (23:00 UTC in winter): the last day is Monday 14
        const rules = deal({ weekdays: 0b0011111, time_from: "18:00", time_to: "20:00", ends_at: "2026-12-14T23:00:00Z" });
        expect(dealWhen(rules, en, "en")).toEqual(["Mon–Fri", "18:00–20:00", "until Mon, Dec 14"]);
        expect(dealWhen(deal({ ends_at: "2026-12-14T23:00:00Z", ends_today: true }), en, "en")).toEqual(["Ends today"]);
        expect(dealWhen(deal(), en, "en")).toEqual([]);
    });

    it("the time chip of a home card", () => {
        expect(dealChip(deal({ ends_today: true }), en)).toBe("Ends today");
        expect(dealChip(deal({ now: false, time_from: "18:00" }), en)).toBe("From 18:00");
        expect(dealChip(deal({ now: true, time_from: "11:00" }), en)).toBeNull();
    });
});
