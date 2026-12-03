// Departure of an order (.claude/plans/PIANO_PARTENZA_ORDINI.md): pure helpers, the line of the bag with its
// "Schedule" sheet, and the departure sent with the order. axios is mocked: no request leaves the test.
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import axios from "axios";
import { DepartureBox, DepartureModal } from "../../resources/js/components";
import { buildOrder } from "../../resources/js/pages/Payment/Payment.utils.js";
import {
    chosenDeparture,
    dayLabel,
    departurePlan,
    isBookable,
    localDate,
    localTime,
    setLocale,
    t,
    whenLabel
} from "../../resources/js/utils";
import { createAppStore as createStore } from "../../resources/js/store.js";

vi.mock("axios", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

// Monday 23 November 2026, 12:00 in Zurich (11:00 UTC)
const NOW = Date.parse("2026-11-23T11:00:00Z");
const SLOT = "2026-11-24T17:15:00Z"; // Tuesday 18:15 in Zurich
const days = (open = true) => ({
    open,
    next_opening: open ? null : "2026-11-23T17:00:00Z",
    timezone: "Europe/Zurich",
    days: [
        { date: "2026-11-23", slots: [{ at: "2026-11-23T17:00:00Z", time: "18:00" }] },
        { date: "2026-11-24", slots: [{ at: SLOT, time: "18:15" }, { at: "2026-11-24T17:30:00Z", time: "18:30" }] },
        { date: "2026-11-25", slots: [] }
    ]
});

let wrappers = [];
const keep = wrapper => {
    wrappers.push(wrapper);
    return wrapper;
};

beforeEach(() => {
    localStorage.clear();
    axios.get.mockReset();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    setLocale("en");
    vi.spyOn(console, "error").mockImplementation(() => {});
});
afterEach(() => {
    wrappers.forEach(e => e.unmount());
    wrappers = [];
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe("departure helpers", () => {
    it("reads days and times on the clock of Zurich, whatever the browser", () => {
        expect(localDate("2026-11-23T23:30:00Z")).toBe("2026-11-24");
        expect(localTime("2026-11-23T23:30:00Z")).toBe("00:30");
        expect(localTime("2026-07-01T10:00:00Z")).toBe("12:00"); // summer time
    });

    it("names today, tomorrow and later days", () => {
        expect(dayLabel("2026-11-23", NOW, "en", t)).toBe("Today");
        expect(dayLabel("2026-11-24", NOW, "en", t)).toBe("Tomorrow");
        expect(dayLabel("2026-11-26", NOW, "en", t)).toMatch(/Thu/);
        expect(whenLabel("2026-11-23T17:00:00Z", NOW, "en", t)).toBe("today at 18:00");
        expect(whenLabel(SLOT, NOW, "en", t)).toBe("tomorrow at 18:15");
        expect(whenLabel("2026-11-27T10:00:00Z", NOW, "en", t)).toMatch(/Fri.* at 11:00/);
    });

    it("plans asap, the opening or the chosen time", () => {
        expect(departurePlan(days(true), null, "sushi")).toEqual({ kind: "asap", at: null });
        expect(departurePlan(days(false), null, "sushi")).toEqual({ kind: "opening", at: "2026-11-23T17:00:00Z" });
        expect(departurePlan(days(false), { slug: "sushi", at: SLOT }, "sushi")).toEqual({ kind: "scheduled", at: SLOT });
        // another restaurant or a time that is not bookable: ignored
        expect(departurePlan(days(true), { slug: "pizza", at: SLOT }, "sushi").kind).toBe("asap");
        expect(departurePlan(days(true), { slug: "sushi", at: "2026-11-25T10:00:00Z" }, "sushi").kind).toBe("asap");
        expect(isBookable(days().days, SLOT)).toBe(true);
        expect(isBookable(days().days, null)).toBe(false);
    });

    it("sends only a future choice for the restaurant of the bag", () => {
        expect(chosenDeparture({ slug: "sushi", at: SLOT }, "sushi")).toBe(SLOT);
        expect(chosenDeparture({ slug: "sushi", at: "2026-11-23T10:00:00Z" }, "sushi")).toBeNull();
        expect(chosenDeparture({ slug: "pizza", at: SLOT }, "sushi")).toBeNull();
        expect(chosenDeparture(null, "sushi")).toBeNull();
        const lines = [{ plate: { id: 7, restaurant_id: 3 }, quantity: 2 }];
        expect(buildOrder(lines, {}, "nonce", SLOT)).toMatchObject({ lines: [{ plate_id: 7, quantity: 2, options: null }], scheduled_for: SLOT });
        expect(buildOrder(lines, {}, "nonce").scheduled_for).toBeNull();
    });

    it("has every text in the five languages", () => {
        for (const locale of ["en", "it", "de", "fr", "es"]) {
            setLocale(locale);
            expect(t("departure.asap")).not.toBe("departure.asap");
            expect(t("menu.closed")).not.toBe("menu.closed");
        }
        setLocale("it");
        expect(t("menu.closed")).toBe("Chiuso");
    });
});

describe("DepartureBox", () => {
    const mountBox = (answer, props = {}) => {
        axios.get.mockResolvedValue({ data: answer });
        const store = createStore();
        const wrapper = keep(mount(DepartureBox, { props: { slug: "sushi", ...props }, global: { plugins: [store] } }));
        return { wrapper, store };
    };

    it("leaves at once when the restaurant is open", async () => {
        const { wrapper } = mountBox(days(true));
        await flushPromises();
        expect(axios.get).toHaveBeenCalledWith("/api/restaurants/sushi/departures");
        expect(wrapper.text()).toContain("Leaves as soon as you confirm");
        expect(wrapper.find(".ui-badge--saffron").exists()).toBe(false);
        expect(wrapper.find("button").text()).toContain("Schedule");
    });

    it("leaves at the opening when it is closed", async () => {
        const { wrapper } = mountBox(days(false));
        await flushPromises();
        expect(wrapper.find(".ui-badge--saffron").text()).toBe("Closed");
        expect(wrapper.text()).toContain("Leaves when the restaurant opens, today at 18:00.");
    });

    it("schedules a time from the sheet and forgets it again", async () => {
        const { wrapper, store } = mountBox(days(false));
        await flushPromises();
        await wrapper.find("button").trigger("click");
        const modal = wrapper.findComponent(DepartureModal);
        expect(modal.exists()).toBe(true);
        // 3 days, the closed one disabled; the first day with times is selected
        const dayButtons = modal.findAll(".dep-day");
        expect(dayButtons).toHaveLength(3);
        expect(dayButtons[2].attributes("disabled")).toBeDefined();
        expect(modal.find(".dep-asap").text()).toContain("When it opens (today at 18:00)");
        await dayButtons[1].trigger("click");
        expect(modal.findAll(".dep-time").map(e => e.text())).toEqual(["18:15", "18:30"]);
        await modal.findAll(".dep-time")[0].trigger("click");
        await modal.find(".ui-btn--primary").trigger("click");
        await flushPromises();
        expect(store.state.departure).toEqual({ slug: "sushi", at: SLOT });
        expect(wrapper.findComponent(DepartureModal).exists()).toBe(false);
        expect(wrapper.text()).toContain("Scheduled to leave tomorrow at 18:15");
        expect(wrapper.find("button").text()).toContain("Change time");

        await wrapper.find("button").trigger("click");
        await wrapper.find(".dep-asap").trigger("click");
        await wrapper.find(".ui-btn--primary").trigger("click");
        await flushPromises();
        expect(store.state.departure).toBeNull();
    });

    it("drops a stored choice that is no longer bookable", async () => {
        axios.get.mockResolvedValue({ data: days(true) });
        const store = createStore();
        store.commit("setDeparture", { slug: "sushi", at: "2026-11-20T17:00:00Z" });
        keep(mount(DepartureBox, { props: { slug: "sushi" }, global: { plugins: [store] } }));
        await flushPromises();
        expect(store.state.departure).toBeNull();
    });

    it("is read-only at checkout and offers a retry when the times do not load", async () => {
        const { wrapper } = mountBox(days(true), { readonly: true });
        await flushPromises();
        expect(wrapper.find("button").exists()).toBe(false);

        axios.get.mockRejectedValueOnce(new Error("offline"));
        const failing = keep(mount(DepartureBox, { props: { slug: "sushi" }, global: { plugins: [createStore()] } }));
        await flushPromises();
        expect(failing.text()).toContain("The times could not be loaded");
        axios.get.mockResolvedValue({ data: days(true) });
        await failing.find("button").trigger("click");
        await flushPromises();
        expect(failing.text()).toContain("Leaves as soon as you confirm");
    });
});
