// "Customise avatar" page (/account/avatar, every role). Mounts the svg-avatar editor and keeps the form in sync;
// saving is a normal form submit (validated by UpdateAvatarRequest).
import { mountAvatarEditor } from "svg-avatar/editor";
import { afterAnimation } from "../utils/overlay.js";

// phones: the form is a full-screen sheet over the page (resources/css/admin.css)
const SHEET_MEDIA = "(max-width: 599.98px)";
// the sheet slides down before "Cancel" / X leave the page (overlay motion of ui.css)
const LEAVING = "adm-avatar-form--leaving";

// a plain click (no new tab or window): the only one worth an animation
const plainClick = event => event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;

// while the sheet is open, the page and the site header behind it are out of reach (keyboard, readers)
// and the page does not scroll under it
const behindTheSheet = (root, sheet) => {
    root.documentElement?.classList.add("adm-scroll-lock");
    const query = globalThis.matchMedia?.(SHEET_MEDIA);
    const behind = [...root.querySelectorAll(".adm-header, .plat-header, .adm-skip, [data-avatar-behind]")].filter(e => !e.contains(sheet));
    const apply = () => behind.forEach(e => (e.inert = !!query?.matches));
    query?.addEventListener?.("change", apply);
    apply();
    return () => {
        query?.removeEventListener?.("change", apply);
        behind.forEach(e => (e.inert = false));
        root.documentElement?.classList.remove("adm-scroll-lock");
    };
};

const parse = (raw, fallback) => {
    try {
        const value = JSON.parse(raw);
        return value && typeof value === "object" && !Array.isArray(value) ? value : fallback;
    } catch {
        return fallback;
    }
};

const setupAvatarEditorPage = (root = document, { navigate = url => window.location.assign(url) } = {}) => {
    const form = root.querySelector("[data-avatar-form]");
    if (!form) return null;
    const mountEl = form.querySelector("[data-avatar-editor]");
    const seedInput = form.querySelector("[data-avatar-seed-input]");
    const overridesInput = form.querySelector("[data-avatar-overrides-input]");
    const save = form.querySelector("[data-avatar-save]");
    // after a rejected submit the page reopens on the unsaved composition: it can be saved again
    const unsaved = form.hasAttribute("data-avatar-unsaved");

    // broken attribute: fall back to the value in the hidden fields
    const fallback = { seed: seedInput.value, overrides: parse(overridesInput.value, {}) };
    let editor = null;

    const sync = value => {
        seedInput.value = value.seed;
        overridesInput.value = JSON.stringify(value.overrides);
        save.disabled = !(unsaved || editor?.isDirty());
    };

    editor = mountAvatarEditor(mountEl, {
        value: parse(mountEl.dataset.value, fallback),
        labels: parse(mountEl.dataset.labels, {}),
        // one section at a time: horizontal scroll, two chevrons and dots (no long page of options)
        layout: "slider",
        // on phones the editor fills the sheet: the preview stays on screen while choosing
        fillMedia: SHEET_MEDIA,
        onChange: sync
    });
    sync(editor.getValue());

    // warn before leaving with unsaved changes; never after submitting
    const guard = event => {
        if (editor.isDirty()) {
            event.preventDefault();
            event.returnValue = "";
        }
    };
    window.addEventListener("beforeunload", guard);
    const release = behindTheSheet(root.ownerDocument ?? root, form);
    form.addEventListener("submit", () => window.removeEventListener("beforeunload", guard));

    // phones, nothing unsaved: "Cancel" and X slide the sheet down, then leave. With unsaved changes
    // the browser asks first, so the sheet stays where it is
    const leave = async event => {
        const sheet = globalThis.matchMedia?.(SHEET_MEDIA)?.matches;
        if (!sheet || editor.isDirty() || !plainClick(event)) return;
        event.preventDefault();
        // read now: currentTarget is gone once the animation has run
        const href = event.currentTarget.href;
        form.classList.add(LEAVING);
        await afterAnimation(form);
        navigate(href);
    };
    const links = [...form.querySelectorAll("[data-avatar-leave]")];
    links.forEach(link => link.addEventListener("click", leave));
    // back from the next page (back/forward cache): the sheet is in place again
    const restore = () => form.classList.remove(LEAVING);
    window.addEventListener("pageshow", restore);

    return {
        editor,
        destroy: () => {
            window.removeEventListener("beforeunload", guard);
            window.removeEventListener("pageshow", restore);
            links.forEach(link => link.removeEventListener("click", leave));
            release();
            editor.destroy();
        }
    };
};

setupAvatarEditorPage();

export { setupAvatarEditorPage };
