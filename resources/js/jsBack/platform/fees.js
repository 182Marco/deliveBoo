// Fee configuration under the map (platform/partials/fees.blade.php): the pencils and "Add" open a quick-edit
// dialog, filled from data-* of the button; the form is a normal POST (the server validates and audits).
// The dialogs fade in when "hidden" goes away and fade out before hiding again (leaveOverlay).
import { leaveOverlay } from "../../utils/overlay.js";
import { validateConstraints } from "../../utils/feeConstraints.js";

const tierBox = document.getElementById("feeTierDialog");

const show = box => {
    box.hidden = false;
    box.querySelector("input:not([type=hidden])")?.focus();
};
const hide = box =>
    leaveOverlay(
        [
            [box, "ui-modal-backdrop--leaving"],
            [box.querySelector(".ui-modal"), "ui-modal--leaving"]
        ],
        () => (box.hidden = true)
    );

const wire = box => {
    if (!box) return;
    box.querySelectorAll("[data-fee-cancel]").forEach(button => button.addEventListener("click", () => hide(box)));
    box.addEventListener("keydown", event => event.key === "Escape" && hide(box));
    box.addEventListener("click", event => event.target === box && hide(box));
};
wire(tierBox);

const openTier = ({ action, kind, title, from = "", to = "", value = "", remove = "" }) => {
    const form = tierBox.querySelector("form.ui-modal");
    form.action = action;
    form.querySelector("[data-fee-method]").value = remove ? "PUT" : "POST";
    form.querySelector("[data-fee-title]").textContent = title;
    form.elements.from_amount.value = from;
    form.elements.to_amount.value = to;
    form.elements.value.value = value;
    // euros for a fixed fee, a percentage for a progressive one
    const label = form.querySelector("[data-fee-value-label]");
    label.textContent = label.dataset[kind];
    form.elements.value.max = kind === "progressive" ? "100" : "1000";
    const del = form.querySelector("[data-fee-delete]");
    del.hidden = !remove;
    document.getElementById("feeDeleteForm").action = remove;
    show(tierBox);
};

document.querySelectorAll("[data-fee-add]").forEach(button =>
    button.addEventListener("click", () => openTier({ action: button.dataset.action, kind: button.dataset.kind, title: button.dataset.title }))
);
document.querySelectorAll("[data-fee-edit]").forEach(button =>
    button.addEventListener("click", () =>
        openTier({
            action: button.dataset.action,
            kind: button.dataset.kind,
            title: button.dataset.title,
            from: button.dataset.from,
            to: button.dataset.to,
            value: button.dataset.value,
            remove: button.dataset.delete
        })
    )
);

// constraints form: validate before sending, with the same rules as the server (messages come from data-msg-*)
const constraintsForm = document.querySelector("[data-fee-constraints-form]");
if (constraintsForm) {
    const show = (input, message) => {
        input.parentElement.querySelector(".ui-field-error")?.remove();
        input.classList.toggle("ui-input--error", Boolean(message));
        if (!message) return input.removeAttribute("aria-invalid");
        const note = document.createElement("p");
        note.id = `${input.id}-error`;
        note.className = "ui-field-error";
        note.setAttribute("role", "alert");
        note.textContent = message;
        input.parentElement.append(note);
        input.setAttribute("aria-invalid", "true");
        input.setAttribute("aria-describedby", note.id);
    };
    constraintsForm.addEventListener("submit", event => {
        const { max_effective_rate: cap, min_margin_per_order: margin } = constraintsForm.elements;
        const result = validateConstraints({ cap: cap.value, margin: margin.value });
        const d = constraintsForm.dataset;
        show(cap, result.cap && (result.cap === "number" ? d.msgNumber : d.msgCap));
        show(margin, result.margin && (result.margin === "number" ? d.msgNumber : d.msgMargin));
        if (result.cap || result.margin) {
            event.preventDefault();
            (result.cap ? cap : margin).focus();
        }
    });
}
