// One-click reorder (.claude/plans/PIANO_RIORDINO.md), the same from "My orders", the account menu and the mobile menu.
// Empty bag: filled at once, then the bag page. Bag with dishes: the store opens ReorderConfirm (App).
// Server cart off (local mode): the restaurant menu, as before.
// order = { orderId, restaurant: { name, slug } }
const startReorder = async ({ store, router }, order) => {
    const ask = () => store.commit("askReorder", order);
    if (store.state.cartMode === "local") {
        await router.push({ name: "restMenu", params: { slug: order.restaurant.slug } });
        return;
    }
    if (store.getters.cartCount > 0) {
        ask();
        return;
    }
    const result = await store.dispatch("reorder", { orderId: order.orderId });
    if (result.ok) await router.push({ name: "cart" });
    else if (result.code === "cart_not_empty") ask();
    else if (result.code === "local") await router.push({ name: "restMenu", params: { slug: order.restaurant.slug } });
};

// "Go to the bag" of an assistant proposal: the same steps as startReorder, with the dishes of the card instead of a past order.
// proposal = the card validated by the server ({ restaurant: { id, name, slug }, lines: [{ plate_id, quantity }] })
const startFill = async ({ store, router }, proposal) => {
    const fill = { restaurant_id: proposal.restaurant.id, lines: proposal.lines.map(({ plate_id, quantity }) => ({ plate_id, quantity })) };
    const ask = () => store.commit("askReorder", { fill, restaurant: { name: proposal.restaurant.name, slug: proposal.restaurant.slug } });
    const menu = () => router.push({ name: "restMenu", params: { slug: proposal.restaurant.slug } });
    if (store.state.cartMode === "local") return { ok: false, code: "local", done: await menu() };
    if (store.getters.cartCount > 0) {
        ask();
        return { ok: false, code: "cart_not_empty", asked: true };
    }
    const result = await store.dispatch("reorder", { fill });
    if (result.ok) await router.push({ name: "cart" });
    else if (result.code === "cart_not_empty") ask();
    return result;
};

export { startFill, startReorder };
