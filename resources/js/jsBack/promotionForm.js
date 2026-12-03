// Promotion form of the partner hub (admin/promotions/form.blade.php, .claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md
// §6.3): ideas that fill every field, chips that show their state, panels of the chosen target, sections that show
// their value when closed, customers per segment (GET promotions/reach/{slug}) and the live summary. Without this
// script the form still posts every field and the page shows the server summary.
import { preview, price, sectionValues, summarize, warnings, choice, fill } from "./promotionSummary.js";

const LISTS = ["courses", "plates", "exclude", "weekdays"];
const TEXTS = ["value", "starts_on", "ends_on", "time_from", "time_to", "min_subtotal", "min_items", "max_redemptions", "max_per_customer", "budget", "name"];
// allowed targets of each kind (StorePromotionRequest)
const TARGETS = { percent: ["menu", "courses", "plates", "order"], amount_off: ["order"], special_price: ["plates"] };

const setup = form => {
    const ctx = JSON.parse(form.dataset.config);
    ctx.strings.form = ctx.strings.form ?? {};
    const $ = selector => form.querySelector(selector);
    const $$ = selector => [...form.querySelectorAll(selector)];
    const field = name => form.elements.namedItem(name);
    let reach = null;

    // ---------------------------------------------------------------- read the fields (disabled ones too)
    const checked = name => $$(`input[name="${name}[]"]`).filter(i => i.checked).map(i => i.value);
    const radio = name => $$(`input[name="${name}"]`).find(i => i.checked)?.value;
    const read = () => {
        const out = {
            kind: radio("kind") ?? "percent",
            target: radio("target") ?? "menu",
            audience: radio("audience") ?? "all",
            courses: checked("courses"),
            plates: checked("plates").map(Number),
            exclude: checked("exclude"),
            weekdays: checked("weekdays").map(Number),
            stackable: $$('input[name="stackable"][type="checkbox"]')[0]?.checked ?? false
        };
        TEXTS.forEach(name => {
            out[name] = field(name)?.value?.trim() || null;
        });
        return out;
    };

    // ---------------------------------------------------------------- write the fields (ideas)
    const setRadio = (name, value) => $$(`input[name="${name}"]`).forEach(i => (i.checked = i.value === String(value)));
    const setList = (name, values) => {
        const wanted = new Set((values ?? []).map(String));
        $$(`input[name="${name}[]"]`).forEach(i => (i.checked = wanted.has(i.value)));
    };
    const apply = preset => {
        setRadio("kind", preset.kind);
        setRadio("target", preset.target);
        setRadio("audience", preset.audience);
        LISTS.forEach(name => setList(name, preset[name]));
        TEXTS.forEach(name => {
            if (field(name)) field(name).value = preset[name] ?? "";
        });
        $$('input[name="stackable"][type="checkbox"]').forEach(i => (i.checked = Boolean(preset.stackable)));
        $$("[data-params-for] input").forEach(i => (i.value = i.dataset.default));
        // the sections the idea changed open by themselves: one sees what it set
        const open = {
            who: preset.audience !== "all",
            when: Boolean(preset.starts_on || preset.ends_on || preset.time_from) || (preset.weekdays ?? []).length < 7,
            conditions: Boolean(preset.min_subtotal || preset.min_items || preset.stackable) || (preset.exclude ?? []).length > 0,
            limits: Boolean(preset.max_redemptions || preset.max_per_customer || preset.budget)
        };
        Object.entries(open).forEach(([key, value]) => {
            if (value) $(`[data-section="${key}"]`).open = true;
        });
    };

    // ---------------------------------------------------------------- show the state
    const render = () => {
        const fields = read();

        // the kind decides which targets exist
        const allowed = TARGETS[fields.kind] ?? TARGETS.percent;
        if (!allowed.includes(fields.target)) {
            setRadio("target", allowed[0]);
            fields.target = allowed[0];
        }
        $$("[data-target-choice]").forEach(label => (label.hidden = !allowed.includes(label.dataset.targetChoice)));
        $$("[data-target-panel]").forEach(panel => (panel.hidden = panel.dataset.targetPanel !== fields.target));
        const exclude = $("[data-exclude-block]");
        if (exclude) exclude.hidden = fields.target === "plates";
        const valueLabel = $("[data-value-label]");
        if (valueLabel) valueLabel.textContent = ctx.strings.form.value?.[fields.kind] ?? valueLabel.textContent;

        // chips and segment cards follow their input
        $$("[data-choice]").forEach(label => label.classList.toggle("ui-chip--active", label.querySelector("input").checked));
        $$("[data-audience-choice]").forEach(label => label.classList.toggle("adm-promo-audience--on", label.querySelector("input").checked));
        $$("[data-params-for]").forEach(box => {
            const on = box.dataset.paramsFor === fields.audience;
            box.hidden = !on;
            if (form.dataset.locked !== "1") box.querySelectorAll("input").forEach(i => (i.disabled = !on));
        });

        // discounted price next to every chosen dish
        $$("[data-plate-price]").forEach(span => {
            const plate = ctx.plates.find(p => p.id === Number(span.dataset.platePrice));
            const one = preview({ ...fields, target: "plates", plates: [plate.id] }, ctx);
            span.textContent = fields.plates.includes(plate.id) && one ? `${one.was} → ${one.now}` : price(plate.price);
        });

        const summary = summarize(fields, ctx);
        $("[data-summary-headline]").textContent = summary.headline;
        $("[data-summary-details]").textContent = summary.details.join(" · ");
        const values = sectionValues(fields, ctx);
        $$("[data-section-value]").forEach(span => (span.textContent = values[span.dataset.sectionValue]));

        const dish = preview(fields, ctx);
        $("[data-preview]").hidden = !dish;
        if (dish) {
            $("[data-preview-name]").textContent = dish.name;
            $("[data-preview-was]").textContent = dish.was;
            $("[data-preview-now]").textContent = dish.now;
        }
        const list = $("[data-warnings]");
        const notes = warnings(fields, ctx, reach);
        // phones: the bar keeps only the warnings that matter before «Activate»
        list.classList.toggle("adm-promo-aside-extra", notes.every(note => note.key === "overlap"));
        list.hidden = notes.length === 0;
        list.replaceChildren(
            ...notes.map(({ key, text }) => {
                const item = document.createElement("li");
                item.className = key === "overlap" ? "adm-promo-warning adm-promo-aside-extra" : "adm-promo-warning";
                item.textContent = text;
                return item;
            })
        );
    };

    // ---------------------------------------------------------------- customers per segment
    const showReach = segments => {
        reach = { ...(reach ?? {}), ...segments };
        $$("[data-reach]").forEach(span => {
            const data = reach[span.dataset.reach];
            if (!data) return;
            let text = choice(ctx.strings.form.customers, data.count);
            if (data.cutoff !== null && data.cutoff !== undefined) {
                const key = span.dataset.reach === "top_spenders" ? "cutoffTop" : "cutoffLow";
                text += ` · ${fill(ctx.strings.form[key], { amount: price(data.cutoff) })}`;
            }
            span.textContent = text;
        });
        render();
    };
    const fetchReach = async (audience = null) => {
        const url = new URL(ctx.reachUrl, window.location.origin);
        if (audience) {
            url.searchParams.set("audience", audience);
            $$(`[data-params-for="${audience}"] input`).forEach(i => url.searchParams.set(i.name.replace("audience_params", "params"), i.value));
        }
        try {
            const response = await fetch(url, { headers: { Accept: "application/json" }, credentials: "same-origin" });
            if (!response.ok) return;
            const { segments } = await response.json();
            showReach(audience ? { [audience]: segments[audience] } : segments);
        } catch {
            // the counts are a help: the form works without them
        }
    };
    let timer = null;

    // ---------------------------------------------------------------- events
    form.addEventListener("input", event => {
        if (event.target.closest("[data-params-for]")) {
            clearTimeout(timer);
            const audience = event.target.closest("[data-params-for]").dataset.paramsFor;
            timer = setTimeout(() => fetchReach(audience), 400);
        }
        render();
    });
    form.addEventListener("change", render);

    form.addEventListener("click", event => {
        const preset = event.target.closest("[data-preset]");
        if (preset) {
            event.preventDefault();
            apply(ctx.presets[preset.dataset.preset]);
            $$("[data-preset]").forEach(chip => {
                const on = chip === preset;
                chip.classList.toggle("ui-chip--active", on);
                chip.setAttribute("aria-pressed", on ? "true" : "false");
            });
            render();
            return;
        }
        const days = event.target.closest("[data-days]");
        if (days) {
            setList("weekdays", days.dataset.days.split(","));
            render();
            return;
        }
        const hours = event.target.closest("[data-hours]");
        if (hours) {
            const [from = "", to = ""] = hours.dataset.hours.split("-");
            field("time_from").value = from;
            field("time_to").value = to;
            render();
            return;
        }
        if (event.target.closest("[data-exclude-drinks]")) {
            const excluded = new Set(checked("exclude"));
            const all = ctx.drinks.every(course => excluded.has(course));
            ctx.drinks.forEach(course => (all ? excluded.delete(course) : excluded.add(course)));
            setList("exclude", [...excluded]);
            render();
        }
    });

    // instant search in the dishes, groups without a match disappear
    const search = $("[data-plate-search]");
    search?.addEventListener("input", () => {
        const query = search.value.trim().toLowerCase();
        $$("[data-plate-group]").forEach(group => {
            let shown = 0;
            group.querySelectorAll("[data-plate-row]").forEach(row => {
                row.hidden = query !== "" && !row.dataset.name.includes(query);
                shown += row.hidden ? 0 : 1;
            });
            group.hidden = shown === 0;
        });
    });
    // Enter in the search box filters, it never submits
    search?.addEventListener("keydown", event => {
        if (event.key === "Enter") event.preventDefault();
    });

    render();
    fetchReach();
};

document.querySelectorAll("[data-promotion-form]").forEach(setup);
