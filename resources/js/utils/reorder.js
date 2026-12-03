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

export { startReorder };
