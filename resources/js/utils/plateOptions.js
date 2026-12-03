// Dish customisation (.claude/plans/PIANO_PERSONALIZZAZIONE.md). Options = { remove: [ingredient ids], add: { extra id: portions } }:
// removing is free, every extra adds price × portions. The key is the canonical text of the options,
// built exactly like App\Plates\PlateOptions::key() on the server ('' = the plate as on the menu):
// "r3.7|a12x2.15x1". The server always recomputes prices: here they are only shown.

// different customised versions of one dish in the bag (config/cart.php max_variants): the dish card
// stacks them on the photo under the pencil, the + stays at the bottom (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
const MAX_VARIANTS = 3;

const emptyOptions = () => ({ remove: [], add: {} });

// ids as numbers, sorted and unique; extras with 0 portions left out
const normalizeOptions = options => {
    const remove = [...new Set((options?.remove ?? []).map(Number).filter(Number.isFinite))].sort((a, b) => a - b);
    const add = Object.fromEntries(
        Object.entries(options?.add ?? {})
            .map(([id, quantity]) => [Number(id), Number(quantity)])
            .filter(([id, quantity]) => Number.isFinite(id) && quantity > 0)
            .sort(([a], [b]) => a - b)
    );
    return { remove, add };
};

const optionsKey = options => {
    const { remove, add } = normalizeOptions(options);
    const parts = [];
    if (remove.length) parts.push(`r${remove.join(".")}`);
    const extras = Object.entries(add).sort(([a], [b]) => a - b);
    if (extras.length) parts.push(`a${extras.map(([id, quantity]) => `${id}x${quantity}`).join(".")}`);
    return parts.join("|");
};

// the line of the bag: a plate with its options (same text as "line" in the server snapshot)
const lineKey = (plateId, options) => `${plateId}:${optionsKey(options)}`;

const hasOptions = options => optionsKey(options) !== "";

// what the server is sent ({ remove, add }), or null for the plate as on the menu
const optionsPayload = options => (hasOptions(options) ? normalizeOptions(options) : null);

// a plate offers something to leave out or to add (menu API: customizable, removable, extras)
const isCustomizable = plate => Boolean(plate?.customizable ?? (plate?.removable?.length || plate?.extras?.length));

// price of one portion with the options (extras the plate no longer offers count nothing)
const unitPrice = (plate, options) => {
    const { add } = normalizeOptions(options);
    const extras = plate?.extras ?? [];
    const surcharge = Object.entries(add).reduce((acc, [id, quantity]) => {
        const extra = extras.find(e => e.id == id);
        return acc + (extra ? extra.price * quantity : 0);
    }, 0);
    return Math.round((Number(plate?.price ?? 0) + surcharge) * 100) / 100;
};

// names of the options, as the server describes them ({ removed: [{ id, name }], added: [{ id, name, quantity, unit_price }] }),
// null when there are none
const describeOptions = (plate, options) => {
    const { remove, add } = normalizeOptions(options);
    if (!remove.length && !Object.keys(add).length) return null;
    const name = (list, id) => (list ?? []).find(e => e.id == id)?.name ?? "";
    return {
        removed: remove.map(id => ({ id, name: name(plate?.removable, id) })),
        added: Object.entries(add).map(([id, quantity]) => ({
            id: Number(id),
            name: name(plate?.extras, id),
            quantity,
            unit_price: (plate?.extras ?? []).find(e => e.id == id)?.price ?? 0
        }))
    };
};

// the options of a description (snapshot of an order line or of the bag) as ids
const optionsOfDetails = details => ({
    remove: (details?.removed ?? []).map(e => e.id),
    add: Object.fromEntries((details?.added ?? []).map(e => [e.id, e.quantity]))
});

// the options of a line as short texts ("Without onion", "+ Buffalo mozzarella ×2"); translate = t of utils/i18n
const optionsLabels = (details, translate) => [
    ...(details?.removed ?? []).map(e => translate("customize.without", { name: e.name })),
    ...(details?.added ?? []).map(e =>
        e.quantity > 1 ? translate("customize.addedMany", { name: e.name, count: e.quantity }) : translate("customize.added", { name: e.name })
    )
];

export { MAX_VARIANTS, describeOptions, emptyOptions, hasOptions, isCustomizable, lineKey, normalizeOptions, optionsKey, optionsLabels, optionsOfDetails, optionsPayload, unitPrice };
