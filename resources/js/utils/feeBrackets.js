// Pure helpers of the fee editor (jsBack/platform/fees.js). A set of brackets is a list of rows { to, value }: the lower limit
// ("from") is never typed, it is the upper limit of the row before (the first starts at 0), and the last row is always open
// (to = null). The upper limit is excluded: an order exactly at 20 € belongs to the bracket that starts at 20 €.
// The rows are immutable: every function returns a new list.

// the lower limit of every row, derived from the upper limits before it
export const derivedFrom = rows => rows.map((_, i) => (i === 0 ? 0 : rows[i - 1].to));

// the rows of a saved set (the server list of { from, to, value }); the values are kept as given (percent or euro)
export const rowsFromSaved = list => list.map(({ to, value }) => ({ to: to ?? null, value: Number(value) }));

// the set as the server reads it: from derived, to empty = open, value as typed (progressive rows are percentages)
export const toPayload = rows => {
    const from = derivedFrom(rows);
    return rows.map((row, i) => ({
        from_amount: from[i],
        to_amount: row.to === null || row.to === undefined || row.to === "" ? null : Number(row.to),
        value: row.value === "" || row.value === null || row.value === undefined ? null : Number(row.value),
    }));
};

// a new bracket before the open last one: its upper limit is one step above the lower limit of the last row, and the last row
// starts there. With no rows yet, one open bracket is created (from 0).
export const addBracket = (rows, step) => {
    if (rows.length === 0) return [{ to: null, value: 0 }];
    const lastFrom = derivedFrom(rows)[rows.length - 1];
    const last = rows[rows.length - 1];
    return [...rows.slice(0, -1), { to: lastFrom + step, value: last.value }, { to: null, value: last.value }];
};

// removes a row and gives its range to a neighbour: the row before takes the removed upper limit, or becomes open when the
// open last row is removed. The first row removed simply lets the next one start at 0.
export const removeBracket = (rows, index) => {
    const last = rows.length - 1;
    if (index < 0 || index > last) return rows;
    if (index === last && index > 0) {
        return rows.map((row, i) => (i === index - 1 ? { ...row, to: null } : row)).filter((_, i) => i !== index);
    }
    if (index > 0) {
        return rows.map((row, i) => (i === index - 1 ? { ...row, to: rows[index].to } : row)).filter((_, i) => i !== index);
    }

    return rows.filter((_, i) => i !== index);
};

// the upper limit of one row changed by the admin
export const setTo = (rows, index, to) => rows.map((row, i) => (i === index ? { ...row, to } : row));

// the value of one row changed by the admin
export const setValue = (rows, index, value) => rows.map((row, i) => (i === index ? { ...row, value } : row));

// the errors of the server keyed by input ("fixed.1.from_amount", "fixed" for the whole set), grouped by row index;
// the errors of the whole set are returned under "set"
export const errorsByRow = (errors, kind) => {
    const byRow = {};
    const set = [];
    Object.entries(errors ?? {}).forEach(([key, messages]) => {
        if (key === kind) {
            set.push(...messages);

            return;
        }
        const match = key.match(new RegExp(`^${kind}\\.(\\d+)\\.`));
        if (match) {
            byRow[match[1]] = [...(byRow[match[1]] ?? []), ...messages];
        }
    });

    return { byRow, set };
};
