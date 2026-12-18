import axios from "axios";

// The cart in the database (.claude/plans/PIANO_CARRELLO.md): of the logged-in account, otherwise of the guest
// cookie, which the server sets and the site never reads. Every answer is { cart, notices };
// errors (409 other restaurant, 422 not orderable or limits) carry the current cart too.
// A 404 on GET means the server cart is switched off: the site keeps its local cart.
// the departure the customer chose in the bag (ISO 8601), set by the store: the server prices the bag on it and
// ignores a value that is not valid. None = no extra argument at all.
let departureAt = null;
const setCartAt = at => {
    departureAt = at || null;
};
const withAt = () => (departureAt ? [{ params: { at: departureAt } }] : []);

const fetchCart = async () => (await axios.get("/api/cart", ...withAt())).data;

// absolute number of portions of the line of a plate with its options (idempotent: a repeated request changes
// nothing). options = { remove: [ingredient ids], add: { extra id: portions } } (.claude/plans/PIANO_PERSONALIZZAZIONE.md);
// none = the plate as on the menu
const putCartItem = async (plateId, quantity, options = null) =>
    (await axios.put(`/api/cart/items/${plateId}`, options ? { quantity, options } : { quantity }, ...withAt())).data;

// key = options key of the line (utils/plateOptions.js optionsKey); none = the plate as on the menu
const deleteCartItem = async (plateId, key = "") =>
    (key
        ? await axios.delete(`/api/cart/items/${plateId}`, { params: { options: key, ...(departureAt ? { at: departureAt } : {}) } })
        : await axios.delete(`/api/cart/items/${plateId}`, ...withAt())
    ).data;

// "Edit" from the bag: the line with the options key `from` becomes `quantity` portions with `options`
const replaceCartLine = async (plateId, from, options, quantity) =>
    (await axios.put(`/api/cart/items/${plateId}/replace`, { from, options, quantity }, ...withAt())).data;

const clearServerCart = async () => (await axios.delete("/api/cart", ...withAt())).data;

// one-off: the cart kept in localStorage by the previous version of the site, only into an empty cart
const importCart = async items => (await axios.post("/api/cart/import", { items }, ...withAt())).data;

// one-click reorder of a past order of the account (.claude/plans/PIANO_RIORDINO.md): replace = the customer confirmed
// that the dishes in the bag go away; without it a bag with dishes answers 409 cart_not_empty
const reorderCart = async (orderId, replace = false) => (await axios.post(`/api/cart/reorder/${orderId}`, { replace }, ...withAt())).data;

// "Go to the bag" of an assistant proposal (.claude/plans/PIANO_ASSISTENTE_AI.md, H): { restaurant_id, lines: [{ plate_id, quantity }] }.
// The server checks everything again; a bag with dishes answers 409 cart_not_empty until replace is sent
const fillCart = async (fill, replace = false) => (await axios.post("/api/cart/fill", { ...fill, replace }, ...withAt())).data;

// the CSRF token Laravel leaves in the XSRF-TOKEN cookie (axios reads it by itself; fetch does not)
const xsrfToken = () =>
    decodeURIComponent(
        document.cookie
            .split("; ")
            .find(e => e.startsWith("XSRF-TOKEN="))
            ?.slice("XSRF-TOKEN=".length) ?? ""
    );

// while the page unloads (reload, closed tab, link to a Laravel page): fetch with keepalive still
// reaches the server, axios would be cancelled. Absolute quantity: sending it twice changes nothing.
const sendCartItemOnUnload = (plateId, quantity, options = null, key = "") =>
    fetch(`/api/cart/items/${plateId}${quantity > 0 || !key ? "" : `?options=${encodeURIComponent(key)}`}`, {
        method: quantity > 0 ? "PUT" : "DELETE",
        keepalive: true,
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": xsrfToken()
        },
        body: quantity > 0 ? JSON.stringify(options ? { quantity, options } : { quantity }) : undefined
    }).catch(() => {});

export { clearServerCart, deleteCartItem, fetchCart, fillCart, importCart, putCartItem, reorderCart, replaceCartLine, sendCartItemOnUnload, setCartAt };
