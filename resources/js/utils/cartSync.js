// Serial queue of the cart writes sent to the server (.claude/plans/PIANO_CARRELLO.md): one request at a time,
// in order. A job pushed with the key of a job still waiting replaces it, so a burst of clicks on the
// same plate sends only the last quantity. A reset job (empty the cart) drops every waiting job:
// it supersedes them. Jobs handle their own errors; the queue only runs them.
const createCartQueue = () => {
    const waiting = new Map();
    let running = null;

    const drain = async () => {
        while (waiting.size) {
            const [key, job] = waiting.entries().next().value;
            waiting.delete(key);
            await job();
        }
        running = null;
    };

    const push = (key, job, { reset = false } = {}) => {
        if (reset) waiting.clear();
        waiting.set(key, job);
        running ??= drain();
        return running;
    };

    // resolves once nothing is waiting or running
    const idle = () => running ?? Promise.resolve();

    const busy = () => running !== null;

    return { busy, idle, push };
};

// lines of a server snapshot, in the shape of cartLines: { line, plate, quantity, options, details, unitPrice }.
// A line is a plate with its options (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
const snapshotLines = snapshot =>
    (snapshot?.items ?? []).map(({ line, plate, quantity, options, details, unit_price, pricing }) => ({
        line: line ?? `${plate.id}:`,
        plate,
        quantity,
        options: options ?? { remove: [], add: {} },
        details: details ?? null,
        unitPrice: unit_price ?? plate.price,
        // what the promotions leave to pay for this line ({ discount, total, ... } of the server), null = none
        pricing: pricing ?? null
    }));

// the confirmed lines with the changes still on their way ({ [line]: { plate, quantity, options, details, unitPrice } })
// on top: changed quantities in place, 0 removes, new lines at the end in the order they were added
const withOverrides = (lines, overrides) => {
    const changed = lines
        .map(line => (overrides[line.line] ? { ...line, quantity: overrides[line.line].quantity } : line))
        .filter(line => line.quantity > 0);
    const added = Object.entries(overrides)
        .filter(([key, { quantity }]) => quantity > 0 && !lines.some(line => line.line === key))
        .map(([key, { plate, quantity, options, details, unitPrice }]) => ({
            line: key,
            plate,
            quantity,
            options: options ?? { remove: [], add: {} },
            details: details ?? null,
            unitPrice: unitPrice ?? plate.price
        }));
    return [...changed, ...added];
};

// a newer snapshot of the same owner, or one of another owner (login, logout, expired session)
const isNewerSnapshot = (current, next) =>
    !current || current.owner !== next.owner || next.version >= current.version;

export { createCartQueue, isNewerSnapshot, snapshotLines, withOverrides };
