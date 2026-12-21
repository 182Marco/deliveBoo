// Fee configuration under the map (platform/partials/fees.blade.php): the pencils and "Add" open a quick-edit
// dialog, filled from data-* of the button; the form is a normal POST (the server validates and audits).
// The dialogs fade in when "hidden" goes away and fade out before hiding again (leaveOverlay).
import { leaveOverlay } from "../../utils/overlay.js";

const tierBox = document.getElementById("feeTierDialog");
const constraintBox = document.getElementById("feeConstraintDialog");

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
wire(constraintBox);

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
document.querySelectorAll("[data-fee-constraints]").forEach(button => button.addEventListener("click", () => constraintBox && show(constraintBox)));
