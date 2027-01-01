// Admin fee editor (resources/js/jsBack/platform/fees.js on the markup of platform/partials/fees.blade.php): the brackets are built
// from #feeData, the draft is sent whole on save, the errors of the server sit under the row they belong to (PIANO_FEE_UX steps 7-8).
import { describe, it, expect, beforeEach, vi } from "vitest";

const STRINGS = {
    from: "From :from", to: "up to", open: "Over :from", rate: "rate", removeBracket: "Remove", noBracket: "No bracket",
    saving: "Saving", saved: "Saved", saveFailed: "Not saved", networkError: "Network", example: "On :amount Foodsy keeps :fee.",
    exampleMonthly: "Monthly", exampleCap: "Cap", revenue: "Revenue :saved :proposed :delta :pct", restaurants: ":more :less",
    capHit: "Cap :limit :months :lost", capNone: "No cap", technical: "Technical", techItem: "Item", techSaved: "Saved", techDraft: "Draft",
    techFees: "Fees", techRate: "Rate", techPeriod: "Period :from :to", simulating: "Simulating", previewBlocked: "Blocked", previewFailed: "Failed",
};

const data = (saved = {}) => ({
    locale: "en",
    urls: { save: "/platform/fees/configuration", preview: "/platform/fees/preview" },
    steps: { fixed: 10, progressive: 1000 },
    saved: {
        model: "fixed", commission_percent: "25", max_effective_rate: null, min_margin_per_order: null,
        fixed: [{ to: 20, value: 1.5 }, { to: null, value: 2.5 }],
        progressive: [{ to: 1000, value: 5 }, { to: null, value: 8 }],
        ...saved,
    },
    strings: STRINGS,
});

const markup = () => `
<form id="feeConfig" data-fee-config>
  <input type="radio" name="model" value="legacy" data-fee-model>
  <input type="radio" name="model" value="fixed" data-fee-model checked>
  <input type="radio" name="model" value="progressive" data-fee-model>
  <input type="radio" name="model" value="combined" data-fee-model>
  <div data-fee-editor="legacy"><input id="feeCommission" type="number"><p data-error-for="commission_percent" hidden></p></div>
  <div data-fee-editor="fixed"><ol data-fee-brackets="fixed"></ol><p data-error-set="fixed" hidden></p><button type="button" data-fee-add="fixed">add</button></div>
  <div data-fee-editor="progressive"><ol data-fee-brackets="progressive"></ol><p data-error-set="progressive" hidden></p><button type="button" data-fee-add="progressive">add</button></div>
  <input id="feeCap" type="number"><p data-error-for="max_effective_rate" hidden></p>
  <input id="feeMargin" type="number"><p data-error-for="min_margin_per_order" hidden></p>
  <span data-fee-dirty hidden>unsaved</span><span data-fee-status></span>
  <button type="button" data-fee-cancel>cancel</button><button type="submit">save</button>
</form>
<button type="button" data-fee-preview data-action="/platform/fees/preview">simulate</button>
<div id="feePreview" hidden></div>`;

const mount = async (saved) => {
    document.body.innerHTML = `${markup()}<script type="application/json" id="feeData">${JSON.stringify(data(saved))}</script>`;
    vi.resetModules();
    await import("../../resources/js/jsBack/platform/fees.js");
};

const respond = (status, json = {}) => Promise.resolve({ status, json: () => Promise.resolve(json) });

describe("the admin fee editor", () => {
    beforeEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    it("builds one sentence per bracket: the lower limit is derived, only the upper limit and the value are inputs", async () => {
        await mount();
        const rows = document.querySelectorAll('[data-fee-brackets="fixed"] li.plat-fee-bracket');
        expect(rows).toHaveLength(2);
        const first = rows[0].querySelectorAll("input");
        expect(first).toHaveLength(2);
        expect(first[0].value).toBe("20");
        expect(rows[0].textContent).toContain("From €0.00");
        expect(rows[1].textContent).toContain("Over €20.00");
        expect(rows[1].querySelectorAll("input")).toHaveLength(1);
    });

    it("adding a bracket keeps the set whole and shows the draft as unsaved", async () => {
        await mount();
        document.querySelector('[data-fee-add="fixed"]').click();
        expect(document.querySelectorAll('[data-fee-brackets="fixed"] li.plat-fee-bracket')).toHaveLength(3);
        expect(document.querySelector("[data-fee-dirty]").hidden).toBe(false);
    });

    it("save sends the whole draft in one request, with the derived lower limits", async () => {
        await mount();
        const fetchMock = vi.fn(() => respond(200, { saved: true }));
        vi.stubGlobal("fetch", fetchMock);
        document.getElementById("feeConfig").dispatchEvent(new Event("submit", { cancelable: true }));
        await new Promise(r => setTimeout(r, 0));
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe("/platform/fees/configuration");
        expect(init.method).toBe("PUT");
        const body = JSON.parse(init.body);
        expect(body.model).toBe("fixed");
        expect(body.fixed).toEqual([
            { from_amount: 0, to_amount: 20, value: 1.5 },
            { from_amount: 20, to_amount: null, value: 2.5 },
        ]);
        expect(body.progressive).toHaveLength(2);
        expect(document.querySelector("[data-fee-status]").textContent).toBe("Saved");
        expect(document.querySelector("[data-fee-dirty]").hidden).toBe(true);
    });

    it("a refused save shows each error under the row it belongs to and changes nothing on the page", async () => {
        await mount();
        vi.stubGlobal("fetch", vi.fn(() => respond(422, { errors: { "fixed.1.from_amount": ["gap between 20 and 25"] } })));
        document.getElementById("feeConfig").dispatchEvent(new Event("submit", { cancelable: true }));
        await new Promise(r => setTimeout(r, 0));
        const second = document.querySelectorAll('[data-fee-brackets="fixed"] li.plat-fee-bracket')[1];
        expect(second.querySelector("p.ui-field-error").textContent).toBe("gap between 20 and 25");
        expect(document.querySelector("[data-fee-status]").textContent).toBe("Not saved");
        // the draft is kept as the admin typed it
        expect(document.querySelectorAll('[data-fee-brackets="fixed"] li.plat-fee-bracket')).toHaveLength(2);
    });

    it("leaving with unsaved changes asks for confirmation; without changes it does not", async () => {
        await mount();
        const before = new Event("beforeunload", { cancelable: true });
        window.dispatchEvent(before);
        expect(before.defaultPrevented).toBe(false);
        document.querySelector('[data-fee-add="fixed"]').click();
        const after = new Event("beforeunload", { cancelable: true });
        window.dispatchEvent(after);
        expect(after.defaultPrevented).toBe(true);
    });

    it("cancel returns the draft to what is saved", async () => {
        await mount();
        document.querySelector('[data-fee-add="fixed"]').click();
        document.querySelector("[data-fee-cancel]").click();
        expect(document.querySelectorAll('[data-fee-brackets="fixed"] li.plat-fee-bracket')).toHaveLength(2);
        expect(document.querySelector("[data-fee-dirty]").hidden).toBe(true);
    });

    it("the simulation posts the same draft and shows the example computed by the server", async () => {
        await mount({ model: "legacy", commission_percent: "15", fixed: [], progressive: [] });
        const fetchMock = vi.fn(() => respond(200, {
            valid: true, errors: [], warnings: [], baseline: { fees: 10 }, candidate: { fees: 12 },
            period: { from: "2026-01-01", to: "2026-12-31" },
            summary: {
                example: { amount: 30, candidate: { fee: 4.5, basis: "percentage" }, capped_monthly: false },
                revenue: { baseline: 10, candidate: 12, delta: 2, delta_pct: 0.2 },
                restaurants: { more: 3, less: 1 },
                cap: { limit: null, months_capped: 0, revenue_lost: 0 },
            },
        }));
        vi.stubGlobal("fetch", fetchMock);
        document.querySelector("[data-fee-preview]").click();
        await new Promise(r => setTimeout(r, 0));
        expect(fetchMock.mock.calls[0][0]).toBe("/platform/fees/preview");
        const box = document.getElementById("feePreview");
        expect(box.hidden).toBe(false);
        expect(box.textContent).toContain("On €30.00 Foodsy keeps €4.50.");
        expect(box.textContent).toContain("No cap");
        expect(box.querySelector("details")).not.toBeNull();
    });
});
