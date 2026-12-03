// Live summary of the partner promotion form: the same sentences as App\Promotions\PromotionSummary
// (tests/Feature/Admin/PromotionAdminTest::testTheSummarySentence), from the same keys of strings.json.
import { describe, expect, it } from "vitest";
import strings from "../../resources/js/utils/strings.json";
import { daysText, preview, sectionValues, summarize, warnings } from "../../resources/js/jsBack/promotionSummary.js";

// the branch of one language, as __('partner.promotions') hands it to the page
const lang = (node, code) =>
    typeof node?.[code] === "string" ? node[code] : Object.fromEntries(Object.entries(node).map(([k, v]) => [k, lang(v, code)]));

const ctx = (code = "en") => ({
    strings: lang(strings.partner.promotions, code),
    courseLabels: lang(strings.partner.plates.courses, code),
    courseOrder: ["starter", "pizza", "main", "water", "beer"],
    plates: [
        { id: 3, name: "Margherita", price: 12, course: "pizza" },
        { id: 1, name: "Bruschetta", price: 8, course: "starter" },
        { id: 7, name: "Lager", price: 5, course: "beer" }
    ],
    others: 0,
    locale: code
});

const base = {
    kind: "percent", value: "20", target: "menu", courses: [], plates: [], exclude: [], audience: "all", weekdays: [0, 1, 2, 3, 4, 5, 6],
    stackable: false, starts_on: null, ends_on: null, time_from: null, time_to: null, min_subtotal: null, min_items: null,
    max_redemptions: null, max_per_customer: null, budget: null
};
const line = (fields, code) => {
    const { headline, details } = summarize({ ...base, ...fields }, ctx(code));
    return [headline, ...details].join(" · ");
};

describe("promotion summary", () => {
    it("writes the same sentences as the server", () => {
        expect(line({ value: "12.5", exclude: ["water", "beer"] })).toBe("−12.5% on the whole menu except Water, Beer");
        expect(line({ target: "courses", courses: ["pizza"], audience: "lapsed", weekdays: [0, 1, 2, 3, 4], time_from: "18:00", time_to: "20:00", ends_on: "2026-12-31", min_subtotal: "30", max_per_customer: "1" }))
            .toBe("−20% on Pizza · Lapsed customers · Mon–Fri · 18:00–20:00 · until 31 Dec 2026 · min. order €30.00 · 1 per customer");
        expect(line({ kind: "special_price", value: "8", target: "plates", plates: [3] })).toBe("Margherita at €8.00");
        expect(line({ target: "plates", plates: [3, 1, 7], weekdays: [0, 2, 5, 6], stackable: true, max_redemptions: "100", budget: "250", min_items: "2" }))
            .toBe("−20% on 3 dishes · Mon, Wed, Sat, Sun · from 2 items · stackable · max 100 uses · budget €250.00");
        expect(line({ kind: "amount_off", value: "5", target: "order", audience: "new", starts_on: "2026-12-24" }))
            .toBe("−€5.00 on the order · New customers · from 24 Dec 2026");
        expect(line({ kind: "amount_off", value: "5", target: "order", audience: "new", starts_on: "2026-12-24" }, "it"))
            .toBe("−€5.00 sull'ordine · Nuovi clienti · dal 24 dic 2026");
    });

    it("days, sections, preview and warnings", () => {
        expect(daysText([5, 6], { mon: "Mon", tue: "Tue", wed: "Wed", thu: "Thu", fri: "Fri", sat: "Sat", sun: "Sun" })).toBe("Sat, Sun");
        expect(daysText([0, 1, 2, 3, 4, 5, 6], {})).toBeNull();

        expect(sectionValues(base, ctx())).toEqual({ who: "Everyone", when: "Always", conditions: "None", limits: "No limits" });
        expect(sectionValues({ ...base, max_per_customer: "1", min_subtotal: "20", weekdays: [5, 6] }, ctx()))
            .toEqual({ who: "Everyone", when: "Sat, Sun", conditions: "min. order €20.00", limits: "1 per customer" });

        // −15% on 12.00 = 10.20, half up in cents like the engine
        expect(preview({ ...base, value: "15", target: "courses", courses: ["pizza"] }, ctx())).toEqual({ name: "Margherita", was: "€12.00", now: "€10.20" });
        expect(preview({ ...base, kind: "amount_off", target: "order" }, ctx())).toBeNull();

        const reach = { lapsed: { count: 0, cutoff: null } };
        expect(warnings({ ...base, value: "60", audience: "lapsed" }, { ...ctx(), others: 2 }, reach).map(w => w.text)).toEqual([
            "2 other promotions are live or scheduled: each dish gets the best one.",
            "No customer is in this segment right now.",
            "Discount of 50% or more."
        ]);
        expect(warnings({ ...base, value: "60", audience: "lapsed" }, { ...ctx(), others: 2 }, reach).map(w => w.key)).toEqual(["overlap", "noCustomers", "deep"]);
        expect(warnings(base, ctx(), null)).toEqual([]);
    });
});
