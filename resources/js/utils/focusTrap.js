// focus trap of the dialogs of the site (ReviewModal, LoginPrompt): Tab never leaves an open dialog

// elements reachable with Tab inside a dialog
const FOCUSABLE = "button:not([disabled]), textarea:not([disabled]), input:not([disabled]), a[href], [tabindex='0']";

// the element Tab should move to: wraps from the last to the first and back (null = let the browser do it)
const trapTarget = (elements, active, backwards) => {
    if (!elements.length) return null;
    const first = elements[0];
    const last = elements[elements.length - 1];
    if (backwards && active === first) return last;
    if (!backwards && active === last) return first;
    return elements.includes(active) ? null : first;
};

export { FOCUSABLE, trapTarget };
