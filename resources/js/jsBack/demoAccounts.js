// Login page: "Use test users" opens a dialog with the demo accounts (components/demo-accounts.blade.php).
// Choosing one fills email and password and closes the dialog. While the email field holds exactly
// one of the demo emails the button is hidden (it keeps its room: the page never moves); as soon as
// the value differs, it is back.

import { leaveOverlay } from "../utils/overlay.js";

const HIDDEN = "auth-demo-trigger--hidden";
// closing animation of the dialog (admin.css: sheet down on phones, fade from 600px)
const LEAVING = "auth-dialog--leaving";
const DOT_ACTIVE = "auth-demo-dot--active";

// index of the card at the start of a horizontal row of equal cards
const cardInView = (scrollLeft, step) => (step > 0 ? Math.round(scrollLeft / step) : 0);

// strict equality with one of the demo emails (no trimming, no case folding)
const isDemoEmail = (value, emails) => emails.includes(value);

// "/login?demo=1" (the "test user" links of the site, .claude/plans/PIANO_PREFERITI.md) opens the dialog at once
const shouldAutoOpen = search => new URLSearchParams(search).get("demo") === "1";

// the native dialog when the browser has it (focus trap, Esc, inert page), otherwise the open attribute
const openDialog = dialog => (typeof dialog.showModal === "function" ? dialog.showModal() : dialog.setAttribute("open", ""));
const closeNow = dialog => (typeof dialog.close === "function" ? dialog.close() : dialog.removeAttribute("open"));
// the dialog slides away (fades from 600px) before it really closes
const closeDialog = dialog => {
    if (!dialog.open || dialog.classList.contains(LEAVING)) return Promise.resolve();
    return leaveOverlay([[dialog, LEAVING]], () => closeNow(dialog));
};

// the form reacts as if the person had typed: same events as typing
const fill = (input, value) => {
    input.value = value;
    input.dispatchEvent(new Event("input", { bubbles: true }));
    input.dispatchEvent(new Event("change", { bubbles: true }));
};

const initDemoAccounts = (root, search = "") => {
    const trigger = root.querySelector("[data-demo-open]");
    const dialog = root.getElementById ? root.getElementById("demoDialog") : root.querySelector("#demoDialog");
    const form = trigger?.closest("form");
    const email = form?.querySelector('input[name="email"]');
    const password = form?.querySelector('input[name="password"]');
    if (!trigger || !dialog || !email || !password) return null;

    const accounts = [...dialog.querySelectorAll("[data-demo-email]")];
    const emails = accounts.map(e => e.dataset.demoEmail);

    const sync = () => {
        const hidden = isDemoEmail(email.value, emails);
        trigger.classList.toggle(HIDDEN, hidden);
        // hidden by visibility: out of the tab order and of the accessibility tree too
        trigger.setAttribute("aria-hidden", String(hidden));
    };

    // under 900px the accounts are a swipeable row: the dots follow it and jump to a card
    const list = dialog.querySelector(".auth-demo-list");
    const items = list ? [...list.children] : [];
    const dots = [...dialog.querySelectorAll("[data-demo-dot]")];
    const markDot = index => dots.forEach((dot, i) => {
        dot.classList.toggle(DOT_ACTIVE, i === index);
        dot.setAttribute("aria-current", String(i === index));
    });
    const step = () => (items.length > 1 ? items[1].offsetLeft - items[0].offsetLeft : 0);
    list?.addEventListener("scroll", () => markDot(Math.min(cardInView(list.scrollLeft, step()), items.length - 1)), { passive: true });
    dots.forEach((dot, i) =>
        dot.addEventListener("click", () => items[i]?.scrollIntoView({ behavior: "smooth", block: "nearest", inline: "start" }))
    );

    const open = () => {
        if (list) list.scrollLeft = 0;
        markDot(0);
        openDialog(dialog);
    };
    trigger.addEventListener("click", open);
    dialog.querySelector("[data-demo-close]")?.addEventListener("click", () => closeDialog(dialog));
    // a click on the backdrop (outside the panel) closes it
    dialog.addEventListener("click", event => {
        if (event.target === dialog) closeDialog(dialog);
    });
    // Esc: the same animated close instead of the instant one of the browser
    dialog.addEventListener("cancel", event => {
        event.preventDefault();
        closeDialog(dialog);
    });
    // back to the button that opened it, unless an account was chosen (then focus goes to "Log in")
    dialog.addEventListener("close", () => {
        if (!isDemoEmail(email.value, emails)) trigger.focus();
    });

    accounts.forEach(account =>
        account.addEventListener("click", async () => {
            fill(email, account.dataset.demoEmail);
            fill(password, account.dataset.demoPassword);
            // the page behind is inert while the dialog is open: focus "Log in" once it is closed
            await closeDialog(dialog);
            form.querySelector('[type="submit"]')?.focus();
        })
    );

    email.addEventListener("input", sync);
    // old('email') after a failed login may already be a demo account
    sync();
    if (shouldAutoOpen(search)) open();

    return { sync };
};

initDemoAccounts(document, window.location.search);

export { cardInView, initDemoAccounts, isDemoEmail, shouldAutoOpen };
