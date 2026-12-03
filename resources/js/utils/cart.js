// Pure helpers on the cart. Storage today: an array with one entry per portion.
// Components never read that array: they use the store getters built on cartLines,
// so the storage can change (.claude/plans/PIANO_CARRELLO.md) without touching them.
const countPortions = (cart, plate) => cart.filter(e => e.id == plate.id).length;

// first portion of every plate, in cart order
const uniquePlates = cart =>
    cart.reduce((acc, cur) => (acc.some(e => e.id === cur.id) ? acc : [...acc, cur]), []);

// one line per plate, in cart order, in the shape of the server lines: { line, plate, quantity, options, details, unitPrice }.
// The local cart (server cart off) has no customisation: every plate is as on the menu
const cartLines = cart =>
    uniquePlates(cart).map(plate => ({
        line: `${plate.id}:`,
        plate,
        quantity: countPortions(cart, plate),
        options: { remove: [], add: {} },
        details: null,
        unitPrice: plate.price
    }));

// the price of a line includes its extras (unitPrice); older lines only know the plate price
const linesTotal = lines => lines.reduce((acc, { plate, quantity, unitPrice }) => acc + quantity * (unitPrice ?? plate.price), 0);

const linesCount = lines => lines.reduce((acc, { quantity }) => acc + quantity, 0);

// restaurant of the lines ({ id, slug }), null for an empty cart
const linesRestaurant = lines =>
    lines.length ? { id: lines[0].plate.restaurant_id, slug: lines[0].plate.restaurant_slug } : null;

// the lines of the same dish always together (.claude/plans/PIANO_PERSONALIZZAZIONE.md): every dish where it first
// entered the bag, its plain line first, then its customised versions in the order they were added
const groupLines = lines => {
    const order = [];
    const groups = new Map();
    lines.forEach(line => {
        const id = String(line.plate.id);
        if (!groups.has(id)) {
            groups.set(id, []);
            order.push(id);
        }
        groups.get(id).push(line);
    });
    const plainFirst = group => [...group.filter(l => l.line === `${l.plate.id}:`), ...group.filter(l => l.line !== `${l.plate.id}:`)];
    return order.flatMap(id => plainFirst(groups.get(id)));
};

// a single order can contain plates of one restaurant only
const canAddPlate = (restaurant, plate) => !restaurant || restaurant.id == plate.restaurant_id;

export { canAddPlate, cartLines, countPortions, groupLines, linesCount, linesRestaurant, linesTotal, uniquePlates };
