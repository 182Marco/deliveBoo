// Fee configuration of the admin (platform/partials/fees.blade.php). One draft in memory: the model, the percentage, the two
// bracket sets, the cap and the margin. "Save" sends the whole draft in one request (PUT fees/configuration): all or nothing.
// "Simulate" sends the same draft to the preview (POST fees/preview), which writes nothing. Nothing is kept in the browser storage.
import {
    addBracket, derivedFrom, errorsByRow, removeBracket, rowsFromSaved, setTo, setValue, toPayload,
} from "../../utils/feeBrackets.js";

const form = document.getElementById("feeConfig");
const dataEl = document.getElementById("feeData");
if (form && dataEl) {
    const data = JSON.parse(dataEl.textContent);
    const { strings, urls, saved, steps, locale } = data;
    const money = new Intl.NumberFormat(locale, { style: "currency", currency: "EUR" });
    const num = new Intl.NumberFormat(locale, { maximumFractionDigits: 2 });
    const fill = (text, values) => Object.entries(values).reduce((t, [k, v]) => t.replaceAll(`:${k}`, v), text);
    const sign = value => (value > 0 ? "+" : "");

    // the draft: what the form shows and what is sent; the saved copy is what "cancel" and "unsaved" compare with
    const draft = {
        model: saved.model,
        commission: saved.commission_percent,
        cap: saved.max_effective_rate,
        margin: saved.min_margin_per_order,
        rows: { fixed: rowsFromSaved(saved.fixed), progressive: rowsFromSaved(saved.progressive) },
    };
    let baseline = JSON.stringify(draft);
    // the errors of the last save or simulation: shown, never part of the draft
    let errorState = { fixed: { byRow: {}, set: [] }, progressive: { byRow: {}, set: [] } };

    const payload = () => ({
        model: draft.model,
        commission_percent: draft.commission === "" || draft.commission === null ? null : Number(draft.commission),
        max_effective_rate: draft.cap === "" || draft.cap === null ? null : Number(draft.cap),
        min_margin_per_order: draft.margin === "" || draft.margin === null ? null : Number(draft.margin),
        fixed: toPayload(draft.rows.fixed),
        progressive: toPayload(draft.rows.progressive),
    });
    const isDirty = () => JSON.stringify(draft) !== baseline;

    // ---- the editors shown for the chosen model ---------------------------------------------------------------------------
    const usesKind = {
        legacy: { fixed: false, progressive: false, percent: true },
        fixed: { fixed: true, progressive: false, percent: false },
        progressive: { fixed: false, progressive: true, percent: false },
        combined: { fixed: true, progressive: true, percent: false },
    };
    const showEditors = () => {
        const use = usesKind[draft.model];
        form.querySelectorAll("[data-fee-editor]").forEach(el => {
            el.hidden = !use[el.dataset.feeEditor];
        });
    };

    // ---- bracket rows: the lower limit is a sentence, only the upper limit and the value are inputs -------------------------
    const unit = kind => (kind === "progressive" ? "%" : "€");
    const field = (label, value, onInput, onChange, extra = {}) => {
        const input = document.createElement("input");
        input.className = "ui-input plat-fee-input";
        input.type = "number";
        input.inputMode = "decimal";
        input.step = "0.01";
        input.min = "0";
        input.value = value === null || value === undefined ? "" : value;
        input.setAttribute("aria-label", label);
        Object.assign(input, extra);
        input.addEventListener("input", () => onInput(input.value));
        input.addEventListener("change", onChange);

        return input;
    };
    const text = (tag, content, cls = "") => {
        const node = document.createElement(tag);
        node.textContent = content;
        if (cls) node.className = cls;

        return node;
    };

    const renderBrackets = kind => {
        const list = form.querySelector(`[data-fee-brackets="${kind}"]`);
        const rows = draft.rows[kind];
        const from = derivedFrom(rows);
        const errors = errorState[kind];
        list.replaceChildren();
        rows.forEach((row, i) => {
            const last = i === rows.length - 1;
            const li = document.createElement("li");
            li.className = "plat-fee-bracket";
            const sentence = document.createElement("p");
            sentence.className = "plat-fee-sentence";
            if (last) {
                sentence.append(text("span", fill(strings.open, { from: money.format(from[i]) })));
            } else {
                sentence.append(text("span", fill(strings.from, { from: money.format(from[i]) })));
                sentence.append(text("span", strings.to));
                sentence.append(field(`${strings.to} (${i + 1})`, row.to, v => {
                    draft.rows[kind] = setTo(draft.rows[kind], i, v === "" ? null : Number(v));
                }, () => renderBrackets(kind), { required: true }));
                sentence.append(text("span", "€"));
            }
            sentence.append(text("span", strings.rate));
            sentence.append(field(`${strings.rate} (${i + 1})`, row.value, v => {
                draft.rows[kind] = setValue(draft.rows[kind], i, v === "" ? null : Number(v));
            }, () => renderBrackets(kind), { required: true }));
            sentence.append(text("span", unit(kind)));
            li.append(sentence);
            const remove = text("button", strings.removeBracket, "ui-btn ui-btn--ghost ui-btn--sm");
            remove.type = "button";
            remove.addEventListener("click", () => {
                draft.rows[kind] = removeBracket(draft.rows[kind], i);
                renderBrackets(kind);
                refresh();
            });
            li.append(remove);
            (errors.byRow[i] ?? []).forEach(message => li.append(text("p", message, "ui-field-error")));
            list.append(li);
        });
        const setError = form.querySelector(`[data-error-set="${kind}"]`);
        setError.replaceChildren(...errors.set.map(m => text("span", m)));
        setError.hidden = errors.set.length === 0;
        if (rows.length === 0) list.append(text("li", strings.noBracket, "plat-note"));
    };

    const renderAll = () => {
        showEditors();
        renderBrackets("fixed");
        renderBrackets("progressive");
        form.querySelector("#feeCommission").value = draft.commission ?? "";
        form.querySelector("#feeCap").value = draft.cap ?? "";
        form.querySelector("#feeMargin").value = draft.margin ?? "";
        refresh();
    };

    // ---- unsaved state and the warning before leaving ----------------------------------------------------------------------
    const refresh = () => {
        const dirty = isDirty();
        form.querySelector("[data-fee-dirty]").hidden = !dirty;
    };
    window.addEventListener("beforeunload", event => {
        // only while this form is on the page: a form that was removed can no longer lose anything
        if (form.isConnected && isDirty()) {
            event.preventDefault();
            event.returnValue = "";
        }
    });

    // ---- fields ------------------------------------------------------------------------------------------------------------
    form.querySelectorAll("[data-fee-model]").forEach(input => input.addEventListener("change", () => {
        draft.model = input.value;
        // the chosen card is marked with a modifier class (the radio itself stays visible and keyboard-operable)
        form.querySelectorAll("[data-fee-model]").forEach(radio => radio.closest(".plat-fee-model-card").classList.toggle("plat-fee-model-card--on", radio.checked));
        showEditors();
        refresh();
    }));
    form.querySelector("#feeCommission").addEventListener("input", event => { draft.commission = event.target.value; refresh(); });
    form.querySelector("#feeCap").addEventListener("input", event => { draft.cap = event.target.value; refresh(); });
    form.querySelector("#feeMargin").addEventListener("input", event => { draft.margin = event.target.value; refresh(); });
    form.querySelectorAll("[data-fee-add]").forEach(button => button.addEventListener("click", () => {
        const kind = button.dataset.feeAdd;
        draft.rows[kind] = addBracket(draft.rows[kind], steps[kind]);
        renderBrackets(kind);
        refresh();
    }));
    form.querySelector("[data-fee-cancel]").addEventListener("click", () => {
        Object.assign(draft, JSON.parse(baseline));
        clearErrors();
        renderAll();
    });

    // ---- errors of the server, each under the input it belongs to ------------------------------------------------------------
    const FIELD_ERRORS = ["commission_percent", "max_effective_rate", "min_margin_per_order"];
    const clearErrors = () => {
        form.querySelectorAll("[data-error-for]").forEach(p => { p.hidden = true; p.textContent = ""; });
        form.querySelector("[data-fee-status]").textContent = "";
        errorState = { fixed: { byRow: {}, set: [] }, progressive: { byRow: {}, set: [] } };
        renderBrackets("fixed");
        renderBrackets("progressive");
    };
    const showErrors = (errors) => {
        clearErrors();
        Object.entries(errors).forEach(([key, messages]) => {
            const named = FIELD_ERRORS.find(f => key === f);
            if (named) {
                const p = form.querySelector(`[data-error-for="${named}"]`);
                if (p) { p.textContent = messages.join(" "); p.hidden = false; }
            }
        });
        errorState = { fixed: errorsByRow(errors, "fixed"), progressive: errorsByRow(errors, "progressive") };
        renderBrackets("fixed");
        renderBrackets("progressive");
        form.querySelector("[data-fee-status]").textContent = strings.saveFailed;
    };

    // ---- save: one request, all or nothing -------------------------------------------------------------------------------
    const request = async (url, method, body) => {
        const response = await fetch(url, {
            method,
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
            },
            body: JSON.stringify(body),
        });
        const json = await response.json().catch(() => ({}));

        return { status: response.status, json };
    };

    form.addEventListener("submit", async event => {
        event.preventDefault();
        clearErrors();
        const status = form.querySelector("[data-fee-status]");
        status.textContent = strings.saving;
        try {
            const { status: code, json } = await request(urls.save, "PUT", payload());
            if (code === 422) return showErrors(json.errors ?? {});
            if (code !== 200) throw new Error(String(code));
            baseline = JSON.stringify(draft);
            status.textContent = strings.saved;
            refresh();
        } catch {
            status.textContent = strings.networkError;
        }
    });

    // ---- simulation: the draft against the saved configuration, no writes ---------------------------------------------------
    const previewBox = document.getElementById("feePreview");
    const line = (cls, content) => text("p", content, cls);
    const renderSummary = (box, data) => {
        const s = data.summary;
        const ex = s.example.candidate;
        if (ex.fee !== null) {
            box.append(line("plat-fee-line", fill(strings.example, { amount: money.format(s.example.amount), fee: money.format(ex.fee) })));
        } else {
            box.append(line("plat-fee-line", fill(strings.exampleMonthly, { amount: money.format(s.example.amount) })));
        }
        if (s.example.capped_monthly && ex.basis === "percentage") box.append(line("plat-note", strings.exampleCap));
        const r = s.revenue;
        const pct = r.delta_pct === null ? "—" : `${sign(r.delta_pct)}${num.format(r.delta_pct * 100)}%`;
        box.append(line("plat-fee-line", fill(strings.revenue, {
            saved: money.format(r.baseline), proposed: money.format(r.candidate), delta: `${sign(r.delta)}${money.format(r.delta)}`, pct,
        })));
        box.append(line("plat-fee-line", fill(strings.restaurants, { more: String(s.restaurants.more), less: String(s.restaurants.less) })));
        box.append(line("plat-note", s.cap.limit === null || s.cap.limit === undefined
            ? strings.capNone
            : fill(strings.capHit, { limit: `${num.format(s.cap.limit * 100)}%`, months: String(s.cap.months_capped), lost: money.format(s.cap.revenue_lost) })));
        const details = document.createElement("details");
        details.className = "plat-fee-technical";
        details.append(text("summary", strings.technical, "plat-fee-title plat-fee-summary"));
        const table = document.createElement("table");
        table.className = "ui-table plat-fee-table";
        const rowOf = (label, a, b) => {
            const tr = document.createElement("tr");
            tr.append(text("th", label, "ui-th"), text("td", a, "ui-td ui-td--num"), text("td", b, "ui-td ui-td--num"));
            return tr;
        };
        // the table scrolls on its own on a narrow screen: it never widens the page
        const wrap = document.createElement("div");
        wrap.className = "ui-table-wrap";
        wrap.append(table);
        details.append(wrap);
        table.append(rowOf(strings.techItem, strings.techSaved, strings.techDraft));
        table.append(rowOf(strings.techFees, money.format(data.baseline.fees), money.format(data.candidate.fees)));
        table.append(rowOf(strings.techRate, data.baseline.effective_rate === null ? "—" : `${num.format(data.baseline.effective_rate * 100)}%`,
            data.candidate.effective_rate === null ? "—" : `${num.format(data.candidate.effective_rate * 100)}%`));
        details.append(line("plat-note", fill(strings.techPeriod, { from: data.period.from, to: data.period.to })));
        box.append(details);
    };
    document.querySelector("[data-fee-preview]").addEventListener("click", async event => {
        previewBox.hidden = false;
        previewBox.replaceChildren(text("p", strings.simulating, "plat-note"));
        try {
            const { status: code, json } = await request(event.currentTarget.dataset.action, "POST", payload());
            if (code === 422) {
                previewBox.replaceChildren(text("p", strings.previewBlocked, "ui-notice ui-notice--error"));
                return showErrors(json.errors ?? {});
            }
            if (code !== 200) throw new Error(String(code));
            previewBox.replaceChildren();
            if ((json.errors ?? []).length > 0) {
                // the preview found blocking errors in the draft: the same errors as the save, under the same inputs
                previewBox.append(text("p", strings.previewBlocked, "ui-notice ui-notice--error"));
                const byKey = {};
                json.errors.forEach(e => { const k = e.index === null ? e.kind : `${e.kind}.${e.index}.${e.field}`; byKey[k] = [...(byKey[k] ?? []), e.message]; });
                return showErrors(byKey);
            }
            (json.warnings ?? []).forEach(w => previewBox.append(text("p", w.message ?? w, "ui-notice ui-notice--info")));
            renderSummary(previewBox, json);
        } catch {
            previewBox.replaceChildren(text("p", strings.previewFailed, "ui-notice ui-notice--error"));
        }
    });

    renderAll();
}
