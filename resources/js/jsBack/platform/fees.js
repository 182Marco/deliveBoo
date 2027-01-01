// Fee configuration under the map (platform/partials/fees.blade.php). Each kind is one editor: the rows are edited in
// place, the whole set is sent on save (PUT …/{kind}/set, sorted by "from" first), and the preview posts the proposal
// (POST …/preview) and shows it next to the saved configuration. Nothing is written by the preview.
import { validateConstraints } from "../../utils/feeConstraints.js";
import { orderByFrom, rowPayload } from "../../utils/feeRows.js";

const strings = JSON.parse(document.getElementById("feeStrings")?.textContent || "{}");
const fieldSuffix = { from_amount: "from", to_amount: "to", value: "value" };

// the rows of one set are named {kind}[i][field] and have ids {kind}-i-suffix; this keeps them in step with the order on screen
const reindex = form => {
    const kind = form.dataset.kind;
    form.querySelectorAll("[data-fee-row]").forEach((row, i) => {
        row.querySelectorAll("input[data-field]").forEach(input => {
            const field = input.dataset.field;
            input.name = `${kind}[${i}][${field}]`;
            input.id = `${kind}-${i}-${fieldSuffix[field]}`;
            const label = input.previousElementSibling;
            if (label?.tagName === "LABEL") label.htmlFor = input.id;
        });
    });
};

const markDirty = form => {
    const note = form.querySelector("[data-fee-dirty]");
    if (note) note.hidden = false;
};

const readRows = form =>
    [...form.querySelectorAll("[data-fee-row]")].map(row => {
        const get = field => row.querySelector(`[data-field="${field}"]`).value;
        return { from: get("from_amount"), to: get("to_amount"), value: get("value") };
    });

// rows are put on screen in the order the server will validate them
const sortRows = form => {
    const tbody = form.querySelector("[data-fee-rows]");
    const rows = [...tbody.querySelectorAll("[data-fee-row]")].map(element => ({
        element,
        from: element.querySelector('[data-field="from_amount"]').value,
    }));
    orderByFrom(rows).forEach(({ element }) => tbody.append(element));
    reindex(form);
};

document.querySelectorAll("[data-fee-set]").forEach(form => {
    reindex(form);
    form.addEventListener("input", () => markDirty(form));
    form.addEventListener("submit", () => sortRows(form));
    form.querySelector("[data-fee-add]")?.addEventListener("click", () => {
        const node = form.querySelector("[data-fee-template]").content.firstElementChild.cloneNode(true);
        form.querySelector("[data-fee-rows]").append(node);
        reindex(form);
        markDirty(form);
        node.querySelector("input")?.focus();
    });
    form.querySelector("[data-fee-rows]").addEventListener("click", event => {
        const button = event.target.closest("[data-fee-remove]");
        if (!button) return;
        button.closest("[data-fee-row]").remove();
        reindex(form);
        markDirty(form);
    });
});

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

// ---- preview -------------------------------------------------------------------------------------------------------
const el = (tag, text = "", className = "") => {
    const node = document.createElement(tag);
    if (text !== "") node.textContent = text;
    if (className) node.className = className;
    return node;
};
const euro = value => (value === null || value === undefined ? "—" : `€${Number(value).toFixed(2)}`);
const rate = value => (value === null || value === undefined ? "—" : `${(Number(value) * 100).toFixed(2)}%`);

const proposal = () => {
    const sets = {};
    document.querySelectorAll("[data-fee-set]").forEach(form => {
        sets[form.dataset.kind] = readRows(form).map(rowPayload);
    });
    const cap = constraintsForm?.elements.max_effective_rate.value;
    return {
        model: document.querySelector("[data-fee-model]").value,
        max_effective_rate: cap === undefined || cap === "" ? null : Number(cap),
        ...sets,
    };
};

const comparisonRow = (label, saved, proposed) => {
    const row = el("tr");
    row.append(el("th", label, "ui-th"), el("td", saved, "ui-td ui-td--num"), el("td", proposed, "ui-td ui-td--num"));
    return row;
};

const renderPreview = (box, data) => {
    box.replaceChildren();
    const status = el("p", data.valid ? strings.previewOk : strings.previewBlocked);
    status.className = data.valid ? "ui-notice ui-notice--info" : "ui-notice ui-notice--error";
    box.append(status);

    if (data.errors?.length) {
        const list = el("ul", "", "plat-fee-preview-list");
        box.append(el("h4", strings.previewErrors, "plat-fee-title"), list);
        data.errors.forEach(error => {
            const item = el("li", `${strings.row} ${error.index + 1} · ${strings[error.field] ?? error.field}: ${error.message}`);
            list.append(item);
        });
    }
    if (data.warnings?.length) {
        const list = el("ul", "", "plat-fee-preview-list");
        box.append(el("h4", strings.previewWarnings, "plat-fee-title"), list);
        data.warnings.forEach(warning => list.append(el("li", warning.message ?? warning)));
    }

    const table = el("table", "", "ui-table plat-fee-table");
    const head = el("tr");
    head.append(el("th", "", "ui-th"), el("th", strings.previewSaved, "ui-th ui-th--num"), el("th", strings.previewProposed, "ui-th ui-th--num"));
    table.append(el("thead"), el("tbody"));
    table.querySelector("thead").append(head);
    const body = table.querySelector("tbody");
    const base = data.baseline;
    const cand = data.candidate;
    body.append(comparisonRow(strings.previewFees, euro(base?.fees), cand ? euro(cand.fees) : "—"));
    body.append(comparisonRow(strings.previewRate, rate(base?.effective_rate), cand ? rate(cand.effective_rate) : "—"));
    if (cand?.delta_vs_baseline) {
        const { fees, fees_pct: pct } = cand.delta_vs_baseline;
        const delta = fees === 0 ? strings.noDelta : `${fees > 0 ? "+" : ""}${euro(fees)}${pct === null ? "" : ` (${pct > 0 ? "+" : ""}${(pct * 100).toFixed(2)}%)`}`;
        body.append(comparisonRow(strings.previewDelta, "", delta));
    }
    box.append(table);

    if (cand?.top_contributors_impact?.length) {
        const list = el("ul", "", "plat-fee-preview-list");
        box.append(el("h4", strings.previewTop, "plat-fee-title"), list);
        cand.top_contributors_impact.forEach(r => {
            const change = r.delta === 0 ? strings.noDelta : `${r.delta > 0 ? "+" : ""}${euro(r.delta)}`;
            list.append(el("li", `${r.name ?? `#${r.restaurant_id}`}: ${euro(r.baseline_fees)} → ${euro(r.candidate_fees)} (${change})`));
        });
    }
    box.append(el("p", strings.previewDisclosure, "plat-note"));
};

const previewButton = document.querySelector("[data-fee-preview]");
const previewBox = document.getElementById("feePreview");
previewButton?.addEventListener("click", async () => {
    previewBox.hidden = false;
    previewBox.replaceChildren(el("p", "…", "plat-note"));
    // the errors of the last preview point at the inputs; clear them before a new one
    document.querySelectorAll("[data-fee-row] input.ui-input--error").forEach(input => input.classList.remove("ui-input--error"));
    try {
        const response = await fetch(previewButton.dataset.action, {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
            },
            body: JSON.stringify(proposal()),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(String(response.status));
        renderPreview(previewBox, data);
        (data.errors ?? []).forEach(error => {
            const input = document.querySelector(`[name="${error.kind}[${error.index}][${error.field}]"]`);
            input?.classList.add("ui-input--error");
        });
    } catch {
        previewBox.replaceChildren(el("p", strings.previewFailed, "ui-notice ui-notice--error"));
    }
});
