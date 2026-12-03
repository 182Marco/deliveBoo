// Live summary of the promotion form (admin/promotions/form): the same sentence as App\Promotions\PromotionSummary,
// from the same keys (partner.promotions.*, handed by the page already in the language of the request). Pure
// functions only: the truth stays the server summary after saving (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3).

const DAYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"];

// ":name" placeholders, "one|many" plurals like trans_choice for these languages
const fill = (text, replace = {}) =>
    Object.entries(replace).reduce((out, [key, value]) => out.replaceAll(`:${key}`, String(value)), String(text ?? ""));

const choice = (text, count, replace = {}) => {
    const [one, many = one] = String(text ?? "").split("|");
    return fill(count === 1 ? one : many, { count, ...replace });
};

const price = amount => `€${Number(amount || 0).toFixed(2)}`;

// 20 rather than 20.00, 12.5 kept
const number = value => String(Math.round(Number(value || 0) * 100) / 100);

// cents rounded half up, like the engine
const percentOff = (base, percent) => (Math.round(base * 100) - Math.round((Math.round(base * 100) * percent) / 100)) / 100;

/** runs of three or more days as a range (Mon–Fri), the others listed; null = every day or none */
const daysText = (days, labels) => {
    const set = new Set(days.map(Number));
    if (set.size === 0 || set.size === 7) return null;
    const parts = [];
    for (let day = 0; day < 7; day++) {
        if (!set.has(day)) continue;
        let end = day;
        while (end < 6 && set.has(end + 1)) end++;
        if (end - day >= 2) parts.push(`${labels[DAYS[day]]}–${labels[DAYS[end]]}`);
        else for (let d = day; d <= end; d++) parts.push(labels[DAYS[d]]);
        day = end;
    }
    return parts.join(", ");
};

// a Y-m-d day as "31 Dec 2026" in the page language (calendar day, no time zone shift)
const dateText = (day, locale) => {
    const [y, m, d] = day.split("-").map(Number);
    const lang = locale === "en" ? "en-GB" : locale;
    return new Intl.DateTimeFormat(lang, { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" }).format(
        new Date(Date.UTC(y, m - 1, d))
    );
};

/** included categories (menu order) then dishes (by id: up to two by name, otherwise counted) */
const targetList = (courses, plates, ctx) => {
    const s = ctx.strings.summary;
    const items = ctx.courseOrder.filter(c => courses.includes(c)).map(c => ctx.courseLabels[c] ?? c);
    const chosen = ctx.plates.filter(p => plates.includes(p.id)).sort((a, b) => a.id - b.id);
    if (chosen.length > 2) items.push(choice(s.dishes, chosen.length));
    else items.push(...chosen.map(p => p.name));
    return items.length ? items.join(", ") : null;
};

/** {headline, details} of the form fields */
const summarize = (fields, ctx) => {
    const s = ctx.strings.summary;
    const target = fields.target;
    const included = targetList(target === "courses" ? fields.courses : [], target === "plates" ? fields.plates : [], ctx);
    let headline;
    if (fields.kind === "special_price") {
        headline = fill(s.specialPrice, { what: included ?? "–", amount: price(fields.value) });
    } else {
        let what = target === "order" ? s.onOrder : included === null ? s.onMenu : fill(s.onList, { list: included });
        const excluded = target === "plates" ? null : targetList(fields.exclude.filter(c => !fields.courses.includes(c) || target !== "courses"), [], ctx);
        if (excluded) what += ` ${fill(s.except, { list: excluded })}`;
        const discount = fields.kind === "amount_off" ? fill(s.amountOff, { amount: price(fields.value) }) : fill(s.percent, { value: number(fields.value) });
        headline = fill(s.headline, { discount, what });
    }
    const details = [
        fields.audience !== "all" ? ctx.strings.audience[fields.audience] : null,
        daysText(fields.weekdays, ctx.strings.days),
        fields.time_from && fields.time_to ? `${fields.time_from}–${fields.time_to}` : null,
        fields.starts_on ? fill(s.from, { date: dateText(fields.starts_on, ctx.locale) }) : null,
        fields.ends_on ? fill(s.until, { date: dateText(fields.ends_on, ctx.locale) }) : null,
        Number(fields.min_subtotal) > 0 ? fill(s.minSubtotal, { amount: price(fields.min_subtotal) }) : null,
        Number(fields.min_items) > 0 ? choice(s.minItems, Number(fields.min_items)) : null,
        fields.stackable ? s.stackable : null,
        Number(fields.max_redemptions) > 0 ? choice(s.maxUses, Number(fields.max_redemptions)) : null,
        Number(fields.max_per_customer) > 0 ? fill(s.perCustomer, { count: Number(fields.max_per_customer) }) : null,
        Number(fields.budget) > 0 ? fill(s.budget, { amount: price(fields.budget) }) : null
    ].filter(Boolean);
    return { headline, details };
};

/** the value shown in the title of each closed section */
const sectionValues = (fields, ctx) => {
    const { strings } = ctx;
    const f = strings.form;
    const pick = texts => texts.filter(Boolean);
    const s = strings.summary;
    const when = pick([
        daysText(fields.weekdays, strings.days),
        fields.time_from && fields.time_to ? `${fields.time_from}–${fields.time_to}` : null,
        fields.starts_on ? fill(s.from, { date: dateText(fields.starts_on, ctx.locale) }) : null,
        fields.ends_on ? fill(s.until, { date: dateText(fields.ends_on, ctx.locale) }) : null
    ]);
    const conditions = pick([
        Number(fields.min_subtotal) > 0 ? fill(s.minSubtotal, { amount: price(fields.min_subtotal) }) : null,
        Number(fields.min_items) > 0 ? choice(s.minItems, Number(fields.min_items)) : null,
        fields.target !== "plates" && fields.exclude.length ? fill(s.except, { list: targetList(fields.exclude, [], ctx) }) : null,
        fields.stackable ? s.stackable : null
    ]);
    const limits = pick([
        Number(fields.max_redemptions) > 0 ? choice(s.maxUses, Number(fields.max_redemptions)) : null,
        Number(fields.max_per_customer) > 0 ? fill(s.perCustomer, { count: Number(fields.max_per_customer) }) : null,
        Number(fields.budget) > 0 ? fill(s.budget, { amount: price(fields.budget) }) : null
    ]);
    return {
        who: strings.audience[fields.audience],
        when: when.length ? when.join(" · ") : f.always,
        conditions: conditions.length ? conditions.join(" · ") : f.none,
        limits: limits.length ? limits.join(" · ") : f.noLimits
    };
};

/** a dish the promotion lowers, with its price before and after; null = none (order promotions, nothing chosen) */
const preview = (fields, ctx) => {
    if (fields.target === "order" || fields.kind === "amount_off") return null;
    const eligible = ctx.plates.filter(p => {
        if (fields.target === "plates") return fields.plates.includes(p.id);
        if (fields.target === "courses" && !fields.courses.includes(p.course)) return false;
        return !fields.exclude.includes(p.course);
    });
    const plate = fields.target === "plates" ? eligible.sort((a, b) => a.id - b.id)[0] : eligible[0];
    if (!plate) return null;
    const now = fields.kind === "special_price" ? Math.min(plate.price, Number(fields.value) || 0) : percentOff(plate.price, Number(fields.value) || 0);
    return { name: plate.name, was: price(plate.price), now: price(now) };
};

/** warnings of the summary: other live promotions, empty segment, deep discount */
// { key, text }: «overlap» is only informative (the form hides it in the phone bar), the others matter before «Activate»
const warnings = (fields, ctx, reach) => {
    const f = ctx.strings.form;
    const out = [];
    if (ctx.others > 0) out.push({ key: "overlap", text: choice(f.overlap, ctx.others) });
    if (fields.audience !== "all" && reach?.[fields.audience]?.count === 0) out.push({ key: "noCustomers", text: f.noCustomers });
    const value = Number(fields.value) || 0;
    const deepSpecial =
        fields.kind === "special_price" &&
        ctx.plates.some(p => fields.plates.includes(p.id) && value > 0 && value <= p.price / 2);
    if ((fields.kind === "percent" && value >= 50) || deepSpecial) out.push({ key: "deep", text: f.deep });
    return out;
};

export { choice, daysText, fill, percentOff, preview, price, sectionValues, summarize, warnings };
