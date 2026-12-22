// Fee constraints form (backoffice, Maps tab): same rules as Platform\FeeController::updateConstraints.
// Empty = no constraint; cap: > 0 and <= 100 (%); margin: 0..1000 (€).
const parse = raw => {
    const text = String(raw ?? "").trim().replace(",", ".");
    if (text === "") return { empty: true };
    const value = Number(text);
    return Number.isFinite(value) ? { value } : { invalid: true };
};

// returns { cap, margin } with a code ("number" | "range") or null for each field
const validateConstraints = ({ cap, margin }) => {
    const c = parse(cap);
    const m = parse(margin);
    return {
        cap: c.empty ? null : c.invalid ? "number" : c.value > 0 && c.value <= 100 ? null : "range",
        margin: m.empty ? null : m.invalid ? "number" : m.value >= 0 && m.value <= 1000 ? null : "range"
    };
};

export { validateConstraints };
