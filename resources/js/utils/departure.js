// Departure of an order (.claude/plans/PIANO_PARTENZA_ORDINI.md). Opening hours are local times of Zurich:
// days and times are always shown on that clock, whatever the time zone of the browser.
const TIMEZONE = "Europe/Zurich";

// "YYYY-MM-DD" of a moment on the clock of Zurich
const localDate = (moment, timeZone = TIMEZONE) =>
    new Intl.DateTimeFormat("en-CA", { timeZone, year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date(moment));

const localTime = (moment, timeZone = TIMEZONE) =>
    new Intl.DateTimeFormat("en-GB", { timeZone, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(new Date(moment));

// days between two "YYYY-MM-DD" (calendar days, no clock involved)
const daysBetween = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000);

// short name of a local day in the language of the site: "Sun 30 Nov"
const shortDay = (date, locale) =>
    new Intl.DateTimeFormat(locale, { timeZone: "UTC", weekday: "short", day: "numeric", month: "short" }).format(
        new Date(`${date}T12:00:00Z`)
    );

// label of a day chip: "Today", "Tomorrow", then "Sun 30 Nov"
const dayLabel = (date, now, locale, t) => {
    const ahead = daysBetween(localDate(now), date);
    if (ahead === 0) return t("departure.today");
    if (ahead === 1) return t("departure.tomorrow");
    return shortDay(date, locale);
};

// "today at 19:15", "tomorrow at 11:00", "Sun 30 Nov at 11:00"
const whenLabel = (moment, now, locale, t) => {
    const date = localDate(moment);
    const time = localTime(moment);
    const ahead = daysBetween(localDate(now), date);
    if (ahead === 0) return t("departure.todayAt", { time });
    if (ahead === 1) return t("departure.tomorrowAt", { time });
    return t("departure.dayAt", { day: shortDay(date, locale), time });
};

// is this moment one of the bookable slots of the answer of GET /api/restaurants/{slug}/departures?
const isBookable = (days, at) =>
    Boolean(at) && (days ?? []).some(day => day.slots.some(slot => Date.parse(slot.at) === Date.parse(at)));

// what the bag says: "scheduled" (a valid choice for this restaurant), otherwise "asap" when open,
// "opening" (leaves at next_opening) when closed. choice = { slug, at } of the store or null
const departurePlan = (info, choice, slug) => {
    if (choice && choice.slug === slug && isBookable(info?.days, choice.at)) return { kind: "scheduled", at: choice.at };
    if (info && !info.open && info.next_opening) return { kind: "opening", at: info.next_opening };
    return { kind: "asap", at: null };
};

// the departure to send with the order: only a valid choice for the restaurant of the bag
// (without one the server decides: at once, or at the next opening)
const chosenDeparture = (choice, slug, now = Date.now()) =>
    Boolean(choice && slug) && choice.slug === slug && Date.parse(choice.at) > now ? choice.at : null;

export { chosenDeparture, dayLabel, daysBetween, departurePlan, isBookable, localDate, localTime, TIMEZONE, whenLabel };
