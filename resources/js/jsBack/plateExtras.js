// Extras of the dish form (admin/plates/partials/customization, .claude/plans/PIANO_PERSONALIZZAZIONE.md):
// "Add an extra" clones the row template, the bin takes a row away. Without this script the form
// still works with the rows the server rendered (one empty row is always there).
const setup = root => {
    const list = root.querySelector("[data-extras-list]");
    const template = root.querySelector("[data-extras-template]");
    const add = root.querySelector("[data-extras-add]");
    const max = Number(root.dataset.max) || 15;
    // new rows get indexes that no rendered row uses
    let next = list.children.length;

    const refresh = () => {
        add.hidden = list.children.length >= max;
    };

    add.addEventListener("click", () => {
        const html = template.innerHTML.replaceAll("__INDEX__", `n${next++}`);
        list.insertAdjacentHTML("beforeend", html);
        list.lastElementChild?.querySelector("input")?.focus();
        refresh();
    });

    list.addEventListener("click", event => {
        const button = event.target.closest("[data-extras-remove]");
        if (!button) return;
        const row = button.closest("[data-extras-row]");
        // the last row is emptied instead: there is always one to fill in
        if (list.children.length === 1) {
            row.querySelectorAll("input").forEach(input => {
                input.value = "";
            });
        } else {
            row.remove();
        }
        add.focus();
        refresh();
    });

    refresh();
};

document.querySelectorAll("[data-extras]").forEach(setup);
