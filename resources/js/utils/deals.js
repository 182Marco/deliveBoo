// Labels of the offers on the customer site (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7): the server sends
// structured data (App\Promotions\Deals: kind, value, targets, conditions, calendar) and never a sentence; here the
// words, in the language of the page. Nothing here computes a price: discounted prices come from the API.
import { formatPrice } from "./format.js";
import { TIMEZONE } from "./departure.js";

// "€5" for whole euros, "€4.50" otherwise
const money = value => (Number.isInteger(Number(value)) ? `€${Number(value)}` : `€${formatPrice(Number(value))}`);

// "Pizza and Pasta" in the language of the page
const listText = (items, locale) => new Intl.ListFormat(locale, { type: "conjunction" }).format(items);

// short badge of an offer: «−20%», «€5 off», «Special price»
const dealBadge = (deal, t) => {
    if (deal.kind === "percent") return t("deals.badge.percent", { value: Math.round(Number(deal.value)) });
    if (deal.kind === "amount_off") return t("deals.badge.amount", { amount: money(deal.value) });
    return t("deals.badge.special");
};

const courseNames = (deal, courses) => courses.map(course => deal.course_names?.[course] ?? course);

// what the offer is on: «On the whole menu», «On Pizza and Pasta», «On 2 dishes», «On the whole order»
const dealTarget = (deal, t, locale) => {
    if (deal.scope === "order") return t("deals.on.order");
    const { plates = [], courses = [] } = deal.targets ?? {};
    if (plates.length) return t("deals.on.plates", { count: plates.length });
    if (courses.length) return t("deals.on.courses", { list: listText(courseNames(deal, courses), locale) });
    return t("deals.on.menu");
};

// the conditions in short: «except Beer», «min. order €25», «from 2 items»
const dealConditions = (deal, t, locale) => {
    const excluded = deal.targets?.excluded_courses ?? [];
    return [
        excluded.length ? t("deals.except", { list: listText(courseNames(deal, excluded), locale) }) : null,
        deal.min_subtotal ? t("deals.minSubtotal", { amount: money(deal.min_subtotal) }) : null,
        deal.min_items ? t("deals.minItems", { count: deal.min_items }) : null
    ].filter(Boolean);
};

const EVERY_DAY = 127;
// 2024-01-01 was a Monday: day 0 of the mask (0 = Monday, like opening_hours)
const dayName = (day, locale) =>
    new Intl.DateTimeFormat(locale, { weekday: "short", timeZone: "UTC" }).format(new Date(Date.UTC(2024, 0, 1 + day)));

// days of a weekday mask: "" every day, «Mon–Fri» for a run of three or more, «Sat, Sun» otherwise
const weekdaysText = (mask, locale) => {
    if (mask === null || mask === undefined || Number(mask) === EVERY_DAY) return "";
    const days = [0, 1, 2, 3, 4, 5, 6].filter(day => Number(mask) & (1 << day));
    const run = days.length >= 3 && days[days.length - 1] - days[0] === days.length - 1;
    return run ? `${dayName(days[0], locale)}–${dayName(days[days.length - 1], locale)}` : days.map(day => dayName(day, locale)).join(", ");
};

// last day of the offer in Zurich (ends_at is the first moment after it): «Sun 14 Dec»
const lastDay = (endsAt, locale) =>
    new Intl.DateTimeFormat(locale, { timeZone: TIMEZONE, weekday: "short", day: "numeric", month: "short" }).format(
        new Date(Date.parse(endsAt) - 1000)
    );

// when it is valid: days, hours and last day, each a short piece («Mon–Fri», «18:00–20:00», «until Sun 14 Dec»)
const dealWhen = (deal, t, locale) =>
    [
        weekdaysText(deal.weekdays, locale),
        deal.time_from && deal.time_to ? t("deals.hours", { from: deal.time_from, to: deal.time_to }) : "",
        deal.ends_today ? t("deals.endsToday") : deal.ends_at ? t("deals.until", { date: lastDay(deal.ends_at, locale) }) : ""
    ].filter(Boolean);

// the time chip of a home card: «Ends today», or «From 18:00» when it starts later today
const dealChip = (deal, t) => {
    if (deal.ends_today) return t("deals.endsToday");
    if (deal.now === false && deal.time_from) return t("deals.startsAt", { time: deal.time_from });
    return null;
};

export { dealBadge, dealChip, dealConditions, dealTarget, dealWhen, money, weekdaysText };
