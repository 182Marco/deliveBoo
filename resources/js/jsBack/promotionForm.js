// the promotion form of the partner hub (admin/promotions/form.blade.php): what the page needs a script for.
// Without it the form still works, every part is just always visible.
const form = document.querySelector("#promotion-form");

if (form) {
    const kinds = form.querySelectorAll("[data-kind]");
    const targets = form.querySelectorAll("[data-target]");
    const targetSet = form.querySelector("[data-target-fieldset]");
    const panels = form.querySelectorAll("[data-target-panel]");
    const days = form.querySelectorAll("[data-day]");

    const checkedValue = inputs => [...inputs].find(input => input.checked)?.value;

    // the panel of the chosen target; euros off the order has no target, a special price needs dishes
    const showTargets = () => {
        const kind = checkedValue(kinds);
        if (kind === "special_price") {
            const plates = [...targets].find(input => input.value === "plates");
            if (plates) plates.checked = true;
        }
        if (targetSet) targetSet.hidden = kind === "amount_off";
        const target = checkedValue(targets) ?? "all";
        panels.forEach(panel => (panel.hidden = panel.dataset.targetPanel !== target));
    };

    // "this is a lot": a percentage of 50 or more. The text comes from the page (data-text), never from here
    const high = form.querySelector("[data-warning=high]");
    const value = form.querySelector("[name=value]");
    const warn = () => {
        if (!high || !value) return;
        high.textContent = high.dataset.text;
        high.hidden = !(checkedValue(kinds) === "percent" && Number(value.value) >= 50);
    };
    value?.addEventListener("input", warn);
    kinds.forEach(input => input.addEventListener("change", warn));
    warn();

    kinds.forEach(input => input.addEventListener("change", showTargets));
    targets.forEach(input => input.addEventListener("change", showTargets));
    showTargets();

    // Everyday / Weekdays / Weekend
    form.querySelectorAll("[data-days]").forEach(button =>
        button.addEventListener("click", () => {
            const chosen = button.dataset.days.split(",");
            days.forEach(day => (day.checked = chosen.includes(day.value)));
        })
    );
}
