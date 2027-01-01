// Pure helpers of the fee editor (jsBack/platform/fees.js): the rows of one kind are sent as a whole set, so the order
// the admin sees is the order the server validates and reports errors for.

// numeric "from" of a row; an empty or invalid value goes last, so a half-filled row never moves the others
const fromOf = row => {
    const value = Number.parseFloat(row.from);
    return Number.isFinite(value) ? value : Infinity;
};

// stable sort by "from" (items are { from, ... }); returns a new array, the input is not changed
export const orderByFrom = items => [...items].sort((a, b) => {
    const x = fromOf(a);
    const y = fromOf(b);
    if (x === y) return 0;
    return x < y ? -1 : 1;
});

// the payload of one row as the server reads it (to_amount empty = no limit)
export const rowPayload = ({ from, to, value }) => ({
    from_amount: from === "" || from === null ? null : from,
    to_amount: to === "" || to === undefined || to === null ? null : to,
    value,
});
