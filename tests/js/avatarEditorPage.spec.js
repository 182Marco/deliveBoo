// partner area: jsBack/avatarEditor.js mounts the svg-avatar editor and keeps the form in sync
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";

const page = ({ value = '{"seed":"user-3","overrides":{"hair":"bun"}}', unsaved = false } = {}) => {
    document.body.innerHTML = `
        <form data-avatar-form ${unsaved ? "data-avatar-unsaved" : ""}>
            <input type="hidden" name="seed" value="user-3" data-avatar-seed-input>
            <input type="hidden" name="overrides" value='{"hair":"bun"}' data-avatar-overrides-input>
            <div data-avatar-editor data-value='${value}' data-labels='{"surprise":"Sorprendimi"}'></div>
            <button type="submit" data-avatar-save disabled>Save</button>
        </form>`;
};

const radio = value => document.querySelector(`[role=radio][data-value="${value}"]`);
let current = null;

const load = async () => {
    const { setupAvatarEditorPage } = await import("../../resources/js/jsBack/avatarEditor.js");
    current?.destroy();
    current = setupAvatarEditorPage();
    return current;
};

describe("jsBack/avatarEditor.js", () => {
    beforeEach(() => page());
    afterEach(() => {
        current?.destroy();
        current = null;
    });

    it("mounts the editor with the stored value and the host labels; Save starts disabled", async () => {
        await load();
        expect(radio("bun").getAttribute("aria-checked")).toBe("true");
        expect([...document.querySelectorAll(".sa-editor-action")].map(b => b.textContent)).toContain("Sorprendimi");
        expect(document.querySelector("[data-avatar-save]").disabled).toBe(true);
    });

    it("a change fills the hidden fields and enables Save; undoing it disables Save again", async () => {
        await load();
        radio("button").click();
        const overrides = JSON.parse(document.querySelector("[data-avatar-overrides-input]").value);
        expect(overrides).toEqual({ hair: "bun", nose: "button" });
        expect(document.querySelector("[data-avatar-seed-input]").value).toBe("user-3");
        expect(document.querySelector("[data-avatar-save]").disabled).toBe(false);
        document.querySelector(`[role=radio][aria-label="Nose: Soft"]`).click();
        expect(document.querySelector("[data-avatar-save]").disabled).toBe(true);
    });

    it("warns before leaving with unsaved changes, not after submitting", async () => {
        await load();
        const leave = () => {
            const event = new Event("beforeunload", { cancelable: true });
            window.dispatchEvent(event);
            return event.defaultPrevented;
        };
        expect(leave()).toBe(false);
        radio("button").click();
        expect(leave()).toBe(true);
        document.querySelector("[data-avatar-form]").dispatchEvent(new Event("submit"));
        expect(leave()).toBe(false);
    });

    it("falls back to the hidden fields when the data attribute is broken", async () => {
        page({ value: "{not json" });
        await load();
        expect(radio("bun").getAttribute("aria-checked")).toBe("true");
    });

    it("after a rejected submit Save stays enabled to retry", async () => {
        page({ unsaved: true });
        await load();
        expect(document.querySelector("[data-avatar-save]").disabled).toBe(false);
    });

    it("does nothing on pages without the form", async () => {
        document.body.innerHTML = "<p>other page</p>";
        const { setupAvatarEditorPage } = await import("../../resources/js/jsBack/avatarEditor.js");
        expect(setupAvatarEditorPage()).toBeNull();
        vi.restoreAllMocks();
    });
});

describe("the full-screen sheet on phones", () => {
    const withScreen = matches => {
        const listeners = [];
        window.matchMedia = vi.fn(query => ({
            matches: query.includes("max-width: 599.98px") ? matches : false,
            media: query,
            addEventListener: (_, fn) => listeners.push(fn),
            removeEventListener: vi.fn()
        }));
    };
    const pageWithHeader = () => {
        document.body.innerHTML = `
            <a class="adm-skip" href="#main">Skip</a>
            <header class="adm-header"><a href="/">Foodsy</a></header>
            <a class="adm-back" href="/my-orders" data-avatar-behind>Cancel</a>
            <div class="adm-page-head" data-avatar-behind><h1>Customise your avatar</h1></div>
            <form data-avatar-form>
                <div class="adm-avatar-bar"><a href="/my-orders" aria-label="Cancel" data-avatar-leave>x</a></div>
                <input type="hidden" name="seed" value="user-3" data-avatar-seed-input>
                <input type="hidden" name="overrides" value='{}' data-avatar-overrides-input>
                <div data-avatar-editor data-value='{"seed":"user-3","overrides":{}}' data-labels='{}'></div>
                <button type="submit" data-avatar-save disabled>Save</button>
            </form>`;
    };
    afterEach(() => {
        current?.destroy();
        current = null;
        delete window.matchMedia;
    });

    it("on a phone: the header and the page behind are out of reach, the page does not scroll, the editor fills the sheet", async () => {
        withScreen(true);
        pageWithHeader();
        await load();
        expect(document.querySelector(".adm-header").inert).toBe(true);
        expect(document.querySelector(".adm-skip").inert).toBe(true);
        expect([...document.querySelectorAll("[data-avatar-behind]")].every(e => e.inert)).toBe(true);
        expect(document.querySelector("form").inert).toBeFalsy();
        expect(document.documentElement.classList.contains("adm-scroll-lock")).toBe(true);
        expect(document.querySelector(".sa-editor").classList.contains("sa-editor--fill")).toBe(true);
        expect(document.querySelector(".sa-editor-slider")).not.toBeNull();
    });

    it("on a wider screen nothing is hidden and the editor keeps its page layout", async () => {
        withScreen(false);
        pageWithHeader();
        await load();
        expect(document.querySelector(".adm-header").inert).toBe(false);
        expect(document.querySelector(".sa-editor").classList.contains("sa-editor--fill")).toBe(false);
    });

    it("on a phone Cancel slides the sheet down, then leaves the page", async () => {
        withScreen(true);
        pageWithHeader();
        const navigate = vi.fn();
        current = (await import("../../resources/js/jsBack/avatarEditor.js")).setupAvatarEditorPage(document, { navigate });
        await Promise.resolve();
        const form = document.querySelector("form");
        let finish;
        form.getAnimations = () => [{ finished: new Promise(r => (finish = r)) }];

        const click = new MouseEvent("click", { bubbles: true, cancelable: true, button: 0 });
        document.querySelector("[data-avatar-leave]").dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        expect(form.classList.contains("adm-avatar-form--leaving")).toBe(true);
        expect(navigate).not.toHaveBeenCalled();

        finish();
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(navigate).toHaveBeenCalledWith(expect.stringMatching(/\/my-orders$/));
    });

    it("on a wider screen, or with a new-tab click, Cancel is a plain link", async () => {
        // what the page did with the click, then stop jsdom from trying to navigate
        const seen = [];
        const record = event => {
            seen.push(event.defaultPrevented);
            event.preventDefault();
        };
        document.addEventListener("click", record);
        const navigate = vi.fn();
        const click = init => document.querySelector("[data-avatar-leave]").dispatchEvent(
            new MouseEvent("click", { bubbles: true, cancelable: true, button: 0, ...init })
        );

        withScreen(false);
        pageWithHeader();
        current = (await import("../../resources/js/jsBack/avatarEditor.js")).setupAvatarEditorPage(document, { navigate });
        click();
        current.destroy();
        current = null;

        withScreen(true);
        pageWithHeader();
        current = (await import("../../resources/js/jsBack/avatarEditor.js")).setupAvatarEditorPage(document, { navigate });
        click({ metaKey: true });

        document.removeEventListener("click", record);
        expect(seen).toEqual([false, false]);
        expect(navigate).not.toHaveBeenCalled();
    });

    it("leaving gives everything back", async () => {
        withScreen(true);
        pageWithHeader();
        await load();
        current.destroy();
        current = null;
        expect(document.querySelector(".adm-header").inert).toBe(false);
        expect(document.documentElement.classList.contains("adm-scroll-lock")).toBe(false);
    });
});
