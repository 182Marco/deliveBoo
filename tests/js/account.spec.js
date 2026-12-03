// Account of the Vue site (.claude/plans/PIANO_AUTH_CLIENTI.md, step 2.3): /api/me in the store, never in
// localStorage, and the header AccountMenu (login link, avatar menu, area link, logout).
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { mount, flushPromises, RouterLinkStub } from "@vue/test-utils";
import axios from "axios";
import { createAppStore } from "../../resources/js/store.js";
import { AccountMenu, MenuMobile, ReorderConfirm } from "../../resources/js/components";
import { accountAreaLink, fullName } from "../../resources/js/components/AccountMenu/AccountMenu.utils.js";

vi.mock("axios", () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const MARIO = {
    id: 62, name: "Mario", last_name: "Rossi", email: "customer@foodsy.test", phone: null,
    role: "customer", home: "/", avatar_url: null, avatar_seed: "user-62", avatar_overrides: {}
};

let store;
let wrapper;

beforeEach(() => {
    localStorage.clear();
    axios.get.mockReset();
    axios.post.mockReset();
    store = createAppStore();
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    vi.unstubAllGlobals();
});

const router = { push: vi.fn() };
const LAST_ORDER = { id: 42, restaurant: { name: "Sushi Kreis 4", slug: "sushi-kreis-4" } };
// an answer of POST /api/cart/reorder with one line
const CART_ANSWER = {
    data: {
        cart: {
            owner: "user", version: 3, restaurant: { id: 9, slug: "sushi-kreis-4", name: "Sushi Kreis 4" },
            items: [{ plate_id: 30, quantity: 2, line_total: 24, plate: { id: 30, name: "Maki", price: 12, restaurant_id: 9, restaurant_slug: "sushi-kreis-4", orderable: true } }],
            count: 2, total: 24
        },
        notices: []
    }
};

const mountMenu = () => {
    router.push.mockReset();
    wrapper = mount(AccountMenu, {
        global: { plugins: [store], stubs: { RouterLink: RouterLinkStub }, mocks: { $router: router } },
        attachTo: document.body
    });
    return wrapper;
};

describe("store", () => {
    it("loads the account from /api/me", async () => {
        axios.get.mockResolvedValue({ data: { user: MARIO } });
        await store.dispatch("loadUser");
        expect(axios.get).toHaveBeenCalledWith("/api/me");
        expect(store.state.user).toEqual(MARIO);
    });

    it("treats an error (banned account) as a guest", async () => {
        store.commit("setUser", MARIO);
        axios.get.mockRejectedValue({ response: { status: 403 } });
        await store.dispatch("loadUser");
        expect(store.state.user).toBeNull();
    });

    it("never writes the account in localStorage", async () => {
        store.commit("setUser", MARIO);
        store.commit("addType", 3);
        await flushPromises();
        const saved = JSON.parse(localStorage.getItem("vuex"));
        expect(saved.typesSelected).toEqual([3]);
        expect(saved).not.toHaveProperty("user");
        expect(localStorage.getItem("vuex")).not.toContain("customer@foodsy.test");
    });

    it("logs out on the server and forgets the account", async () => {
        store.commit("setUser", MARIO);
        axios.post.mockResolvedValue({ status: 204 });
        await store.dispatch("logoutUser");
        expect(axios.post).toHaveBeenCalledWith("/logout");
        expect(store.state.user).toBeNull();
    });
});

describe("AccountMenu", () => {
    it("shows the login link to guests", () => {
        const link = mountMenu().find("a.account-login");
        expect(link.attributes("href")).toBe("/login");
        expect(wrapper.find("details").exists()).toBe(false);
    });

    it("shows the svg avatar, the name and no area link to a customer", () => {
        store.commit("setUser", MARIO);
        mountMenu();
        expect(wrapper.find("a.account-login").exists()).toBe(false);
        expect(wrapper.find("summary svg").exists()).toBe(true);
        expect(wrapper.find(".account-name").text()).toBe("Mario");
        expect(wrapper.find(".account-full").text()).toBe("Mario Rossi");
        // "My orders" (SPA route) and "Your account": no partner hub / backoffice link
        expect(wrapper.findComponent(RouterLinkStub).props("to")).toEqual({ name: "myOrders" });
        expect(wrapper.findAll("a.account-item").map(a => a.attributes("href")).filter(Boolean)).toEqual(["/account", "/account/avatar"]);
        expect(wrapper.find('a[href="/account/avatar"]').text()).toBe("Customise avatar");
    });

    it("closes the menu when opening My orders", async () => {
        store.commit("setUser", MARIO);
        mountMenu();
        const details = wrapper.find("details").element;
        details.open = true;
        await wrapper.findComponent(RouterLinkStub).trigger("click");
        expect(details.open).toBe(false);
    });

    it("offers the avatar editor to every role", () => {
        for (const role of ["customer", "restaurateur", "admin"]) {
            store.commit("setUser", { ...MARIO, role, home: role === "admin" ? "/platform" : "/" });
            mountMenu();
            expect(wrapper.find('a.account-item[href="/account/avatar"]').exists()).toBe(true);
            wrapper.unmount();
            wrapper = null;
        }
    });

    it("links partners and admins to their area", () => {
        store.commit("setUser", { ...MARIO, role: "restaurateur", home: "/admin" });
        mountMenu();
        expect(wrapper.findAll("a.account-item").map(a => a.attributes("href"))).toEqual(["/account", "/account/avatar", "/admin"]);
        // their orders are guest orders: no "My orders"
        expect(wrapper.findComponent(RouterLinkStub).exists()).toBe(false);
    });

    it("uses the Google photo and falls back to the avatar when it does not load", async () => {
        store.commit("setUser", { ...MARIO, avatar_url: "https://lh3.example.com/photo.jpg" });
        mountMenu();
        const img = wrapper.find("img.account-photo");
        expect(img.attributes("src")).toBe("https://lh3.example.com/photo.jpg");
        await img.trigger("error");
        expect(wrapper.find("img.account-photo").exists()).toBe(false);
        expect(wrapper.find("summary svg").exists()).toBe(true);
    });

    it("closes with Esc and with a click outside", async () => {
        store.commit("setUser", MARIO);
        mountMenu();
        const details = wrapper.find("details").element;
        details.open = true;
        document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" }));
        await flushPromises();
        expect(details.open).toBe(false);
        details.open = true;
        document.body.dispatchEvent(new MouseEvent("click", { bubbles: true }));
        await flushPromises();
        expect(details.open).toBe(false);
    });

    it("opens on the trigger and fades out before closing, like the modals", async () => {
        store.commit("setUser", MARIO);
        mountMenu();
        const details = wrapper.find("details").element;
        const panel = wrapper.find(".account-panel");
        await wrapper.find("summary").trigger("click");
        expect(details.open).toBe(true);

        wrapper.find("summary").trigger("click");
        // the leaving class first, the open attribute only after the animation
        expect(panel.classes()).toContain("account-panel--leaving");
        await flushPromises();
        expect(details.open).toBe(false);
        expect(panel.classes()).not.toContain("account-panel--leaving");
    });

    it("offers Order again only to a customer with a last order", () => {
        store.commit("setUser", MARIO);
        mountMenu();
        expect(wrapper.text()).not.toContain("Order again");
        wrapper.unmount();

        store.commit("setUser", { ...MARIO, role: "restaurateur", last_order: LAST_ORDER });
        mountMenu();
        expect(wrapper.text()).not.toContain("Order again");
    });

    it("Order again fills an empty bag with the last order and opens it", async () => {
        store.commit("setUser", { ...MARIO, last_order: LAST_ORDER });
        store.commit("setCartMode", "server");
        axios.post.mockResolvedValue(CART_ANSWER);
        mountMenu();
        const item = wrapper.findAll("button.account-item").find(b => b.text().includes("Order again"));
        expect(item.text()).toContain("Sushi Kreis 4");

        await item.trigger("click");
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith("/api/cart/reorder/42", { replace: false });
        expect(store.getters.cartCount).toBe(2);
        expect(router.push).toHaveBeenCalledWith({ name: "cart" });
    });

    it("Order again with dishes in the bag asks first", async () => {
        store.commit("setUser", { ...MARIO, last_order: LAST_ORDER });
        store.commit("setCartMode", "server");
        store.commit("setServerCart", CART_ANSWER.data.cart);
        mountMenu();
        await wrapper.findAll("button.account-item").find(b => b.text().includes("Order again")).trigger("click");
        await flushPromises();
        expect(axios.post).not.toHaveBeenCalled();
        expect(store.state.reorderAsk).toEqual({ orderId: 42, restaurant: LAST_ORDER.restaurant });
    });

    it("logs out and reloads the home page", async () => {
        const assign = vi.fn();
        vi.stubGlobal("location", { ...window.location, assign });
        store.commit("setUser", MARIO);
        axios.post.mockResolvedValue({ status: 204 });
        mountMenu();
        await wrapper.find("button.account-item").trigger("click");
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith("/logout");
        expect(store.state.user).toBeNull();
        expect(assign).toHaveBeenCalledWith("/");
    });
});

describe("utils", () => {
    it("area links and full name", () => {
        expect(accountAreaLink("customer")).toBeNull();
        expect(accountAreaLink("restaurateur").text).toBe("account.partnerHub");
        expect(accountAreaLink("admin").text).toBe("account.platform");
        expect(fullName(MARIO)).toBe("Mario Rossi");
        expect(fullName(null)).toBe("");
    });
});

describe("MenuMobile account (under 600px the header has no avatar)", () => {
    const mountDrawer = () => {
        store.commit("toggleMenuMobile");
        router.push.mockReset();
        wrapper = mount(MenuMobile, {
            global: { plugins: [store], stubs: { RouterLink: RouterLinkStub, Transition: false }, mocks: { $router: router } },
            attachTo: document.body
        });
        return wrapper;
    };
    const hrefs = () => wrapper.findAll("a.drawer-link").map(a => a.attributes("href"));

    it("offers the login to guests and no account block", () => {
        mountDrawer();
        expect(hrefs()).toContain("/login");
        expect(wrapper.find(".drawer-account").exists()).toBe(false);
    });

    it("shows a customer's name, My orders, the account page and log out", () => {
        store.commit("setUser", MARIO);
        mountDrawer();
        expect(hrefs()).not.toContain("/login");
        const block = wrapper.find(".drawer-account");
        expect(block.find(".drawer-who-name").text()).toBe("Mario Rossi");
        expect(block.findAllComponents(RouterLinkStub).map(l => l.props("to"))).toContainEqual({ name: "myOrders" });
        expect(block.findAll("a.drawer-link").map(a => a.attributes("href")).filter(Boolean)).toEqual(["/account", "/account/avatar"]);
        expect(block.find("button.drawer-logout").exists()).toBe(true);
    });

    it("puts the account before the links shared with guests and the partner note last", () => {
        store.commit("setUser", MARIO);
        mountDrawer();
        const blocks = [...wrapper.find(".drawer").element.children].map(e => e.className);
        expect(blocks.indexOf("drawer-nav drawer-account")).toBeLessThan(blocks.indexOf("drawer-nav"));
        expect(blocks.at(-1)).toBe("drawer-foot");
    });

    it("no longer lists Add your restaurant (the note at the bottom invites partners)", () => {
        mountDrawer();
        expect(hrefs().filter(Boolean)).toEqual(["/login"]);
        expect(wrapper.find(".drawer-foot").text()).toContain("Own a restaurant?");
    });

    it("Order again closes the drawer and puts the last order in the bag", async () => {
        store.commit("setUser", { ...MARIO, last_order: LAST_ORDER });
        store.commit("setCartMode", "server");
        axios.post.mockResolvedValue(CART_ANSWER);
        mountDrawer();
        const item = wrapper.findAll(".drawer-account button.drawer-button").find(b => b.text().includes("Order again"));
        expect(item.text()).toContain("Sushi Kreis 4");

        await item.trigger("click");
        await flushPromises();
        expect(store.state.menuMobile).toBe(false);
        expect(axios.post).toHaveBeenCalledWith("/api/cart/reorder/42", { replace: false });
        expect(router.push).toHaveBeenCalledWith({ name: "cart" });
    });

    it("links partners to their area, without My orders", () => {
        store.commit("setUser", { ...MARIO, role: "restaurateur", home: "/admin" });
        mountDrawer();
        const block = wrapper.find(".drawer-account");
        expect(block.findAll("a.drawer-link").map(a => a.attributes("href"))).toEqual(["/account", "/account/avatar", "/admin"]);
        expect(block.findAllComponents(RouterLinkStub).some(l => l.props("to")?.name === "myOrders")).toBe(false);
    });

    it("logs out, closes the drawer and reloads the home page", async () => {
        const assign = vi.fn();
        vi.stubGlobal("location", { ...window.location, assign });
        store.commit("setUser", MARIO);
        axios.post.mockResolvedValue({ status: 204 });
        mountDrawer();
        await wrapper.find("button.drawer-logout").trigger("click");
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith("/logout");
        expect(store.state.menuMobile).toBe(false);
        expect(assign).toHaveBeenCalledWith("/");
    });
});

describe("ReorderConfirm (.claude/plans/PIANO_RIORDINO.md)", () => {
    const mountConfirm = () => {
        router.push.mockReset();
        wrapper = mount(ReorderConfirm, { global: { plugins: [store], mocks: { $router: router } }, attachTo: document.body });
        return wrapper;
    };

    it("names both restaurants, replaces the bag once confirmed and opens it", async () => {
        store.commit("setCartMode", "server");
        store.commit("setServerCart", { ...CART_ANSWER.data.cart, restaurant: { id: 7, slug: "mc-donalds", name: "Mc Donald's" } });
        mountConfirm();
        expect(wrapper.find("[role='alertdialog']").exists()).toBe(false);

        store.commit("askReorder", { orderId: 42, restaurant: LAST_ORDER.restaurant });
        await flushPromises();
        expect(wrapper.find("#reorder-text").text()).toContain("Mc Donald's");
        expect(wrapper.find("#reorder-text").text()).toContain("Sushi Kreis 4");

        axios.post.mockResolvedValue(CART_ANSWER);
        await wrapper.find(".ui-btn--primary").trigger("click");
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith("/api/cart/reorder/42", { replace: true });
        expect(router.push).toHaveBeenCalledWith({ name: "cart" });
        expect(store.state.reorderAsk).toBeNull();
    });

    it("keeps the bag on cancel", async () => {
        store.commit("setCartMode", "server");
        mountConfirm();
        store.commit("askReorder", { orderId: 42, restaurant: LAST_ORDER.restaurant });
        await flushPromises();
        await wrapper.find(".ui-btn--outline").trigger("click");
        await flushPromises();
        expect(axios.post).not.toHaveBeenCalled();
        expect(store.state.reorderAsk).toBeNull();
    });
});
