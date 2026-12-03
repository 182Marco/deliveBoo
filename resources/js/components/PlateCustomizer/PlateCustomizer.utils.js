// pure helpers of the customisation sheet (.claude/plans/PIANO_PERSONALIZZAZIONE.md)

// portions of one line of the bag (config/cart.php max_quantity)
const MAX_QUANTITY = 20;

// the ingredient is left out → back in, and the other way round
const toggleId = (list, id) => (list.includes(id) ? list.filter(e => e !== id) : [...list, id]);

// portions of an extra within 0..max; 0 takes it away
const withExtra = (add, id, quantity, max) => {
    const { [id]: _old, ...rest } = add;
    const next = Math.max(0, Math.min(quantity, max));
    return next ? { ...rest, [id]: next } : rest;
};

// the sheet opens empty for a new line, with the options and portions of the line being edited
const startingState = (customizing, lines) => {
    const line = customizing?.line ? lines.find(l => l.line === customizing.line) : null;
    return {
        options: { remove: [...(line?.options?.remove ?? [])], add: { ...(line?.options?.add ?? {}) } },
        quantity: line?.quantity ?? 1
    };
};

export { MAX_QUANTITY, startingState, toggleId, withExtra };
