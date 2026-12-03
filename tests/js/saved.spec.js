// "Saved" (.claude/plans/PIANO_PREFERITI.md): hearts in the store, login invite for guests, DemoHint, SaveButton,
// LoginPrompt and the "Saved" page.
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import axios from "axios";
import { createAppStore } from "../../resources/js/store.js";
import { DemoHint, LoginPrompt, SaveButton } from "../../resources/js/components";
import { MyFavourites } from "../../resources/js/pages";
import { RouterLinkStub } from "@vue/test-utils";
import { loginUrl } from "../../resources/js/components/DemoHint/DemoHint.utils.js";

vi.mock("axios", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

const MARIO = { id: 62, name: "Mario", last_name: "Rossi", email: "customer@foodsy.test", role: "customer" };
const OWNER = { id: 3, name: "Federico", last_name: "Romiti", email: "o@foodsy.test", role: "restaurateur" };

let store;

beforeEach(() => {
    localStorage.clear();
    for (const fn of ["get", "post", "put", "delete"]) axios[fn].mockReset();
    vi.spyOn(console, "error").mockImplementation(() => {});
    store = createAppStore();
});

afterEach(() => {
    vi.restoreAllMocks();
});

const answerMe = (user, demo = true, saved = { restaurants: [{ id: 7 }], plates: [{ id: 41 }, { id: 42 }] }) =>
    axios.get.mockImplementation(async url => {
        if (url === "/api/me") return { data: { user, demo_login: demo } };
        if (url === "/api/me/saved") return { data: saved };
        throw new Error(`unexpected ${url}`);
    });

describe("store: loading", () => {
    it("loads the hearts of a customer after the account", async () => {
        answerMe(MARIO);
        await store.dispatch("loadUser");
        expect(store.state.demoLogin).toBe(true);
        expect(store.getters.isSaved("restaurant", 7)).toBe(true);
        expect(store.getters.isSaved("plate", "42")).toBe(true);
        expect(store.getters.isSaved("plate", 7)).toBe(false);
    });

    it("asks nothing for guests and partners", async () => {
        answerMe(null, false);
        await store.dispatch("loadUser");
        expect(axios.get).toHaveBeenCalledTimes(1);
        expect(store.state.demoLogin).toBe(false);

        answerMe(OWNER);
        await store.dispatch("loadUser");
        expect(axios.get).not.toHaveBeenCalledWith("/api/me/saved");
        expect(store.getters.canSave).toBe(false);
    });

    it("forgets the hearts with the account and never stores them", async () => {
        answerMe(MARIO);
        await store.dispatch("loadUser");
        await flushPromises();
        expect(localStorage.getItem("vuex") ?? "").not.toContain("saved");

        store.commit("setUser", null);
        expect(store.getters.isSaved("restaurant", 7)).toBe(false);
    });
});

describe("store: toggleSaved", () => {
    beforeEach(async () => {
        answerMe(MARIO, true, { restaurants: [], plates: [] });
        await store.dispatch("loadUser");
    });

    it("a guest gets the login invite and nothing is sent", async () => {
        store.commit("setUser", null);
        await store.dispatch("toggleSaved", { kind: "restaurant", id: 7, name: "Pizza Roma" });
        expect(store.state.loginPrompt).toEqual({ name: "Pizza Roma" });
        expect(axios.put).not.toHaveBeenCalled();
        store.commit("closeLoginPrompt");
        expect(store.state.loginPrompt).toBeNull();
    });

    it("shows the heart at once and saves it", async () => {
        let resolve;
        axios.put.mockReturnValue(new Promise(r => (resolve = r)));
        const done = store.dispatch("toggleSaved", { kind: "plate", id: 41, name: "Margherita" });
        expect(store.getters.isSaved("plate", 41)).toBe(true);
        resolve({ data: { saved: true } });
        await done;
        expect(axios.put).toHaveBeenCalledWith("/api/me/saved/plates/41");
    });

    it("removes a saved heart", async () => {
        store.commit("setSaved", { kind: "restaurant", id: 7, on: true });
        axios.delete.mockResolvedValue({ data: { saved: false } });
        await store.dispatch("toggleSaved", { kind: "restaurant", id: 7 });
        expect(store.getters.isSaved("restaurant", 7)).toBe(false);
        expect(axios.delete).toHaveBeenCalledWith("/api/me/saved/restaurants/7");
    });

    it("sends two quick clicks on the same item in order", async () => {
        const calls = [];
        let release;
        axios.put.mockImplementation(() => {
            calls.push("put");
            return new Promise(r => (release = () => r({ data: {} })));
        });
        axios.delete.mockImplementation(async () => {
            calls.push("delete");
            return { data: {} };
        });
        const first = store.dispatch("toggleSaved", { kind: "plate", id: 5 });
        const second = store.dispatch("toggleSaved", { kind: "plate", id: 5 });
        await flushPromises();
        expect(calls).toEqual(["put"]);
        release();
        await Promise.all([first, second]);
        expect(calls).toEqual(["put", "delete"]);
        expect(store.getters.isSaved("plate", 5)).toBe(false);
    });

    it("after an error the hearts come again from the server", async () => {
        axios.put.mockRejectedValue({ response: { status: 500 } });
        await store.dispatch("toggleSaved", { kind: "restaurant", id: 9 });
        expect(store.getters.isSaved("restaurant", 9)).toBe(false);
    });

    it("an expired session becomes a guest with the login invite", async () => {
        axios.put.mockRejectedValue({ response: { status: 401 } });
        await store.dispatch("toggleSaved", { kind: "restaurant", id: 9, name: "Sushi Bar" });
        expect(store.state.user).toBeNull();
        expect(store.state.loginPrompt).toEqual({ name: "Sushi Bar" });
        expect(store.getters.isSaved("restaurant", 9)).toBe(false);
    });

    it("partners never write", async () => {
        store.commit("setUser", OWNER);
        await store.dispatch("toggleSaved", { kind: "restaurant", id: 9 });
        expect(axios.put).not.toHaveBeenCalled();
        expect(store.state.loginPrompt).toBeNull();
    });
});

describe("login links", () => {
    it("come back to the page and can open the test users", () => {
        expect(loginUrl("/")).toBe("/login");
        expect(loginUrl("/saved")).toBe("/login?back=%2Fsaved");
        expect(loginUrl("/", true)).toBe("/login?demo=1");
        expect(loginUrl("/chosen-restaurant-menu-and-details/x?page=2", true)).toBe(
            "/login?back=%2Fchosen-restaurant-menu-and-details%2Fx%3Fpage%3D2&demo=1"
        );
    });
});

describe("SaveButton", () => {
    const mountHeart = () => mount(SaveButton, { props: { kind: "restaurant", id: 7, name: "Pizza Roma" }, global: { plugins: [store] } });

    it("a guest sees the heart and gets the invite", async () => {
        const heart = mountHeart();
        expect(heart.attributes("aria-pressed")).toBe("false");
        expect(heart.attributes("aria-label")).toBe("Save Pizza Roma");
        await heart.trigger("click");
        expect(store.state.loginPrompt).toEqual({ name: "Pizza Roma" });
        expect(axios.put).not.toHaveBeenCalled();
    });

    it("a customer fills it at once", async () => {
        store.commit("setUser", MARIO);
        axios.put.mockResolvedValue({ data: { saved: true } });
        const heart = mountHeart();
        await heart.trigger("click");
        expect(heart.attributes("aria-pressed")).toBe("true");
        expect(heart.attributes("aria-label")).toBe("Remove Pizza Roma from saved");
        expect(heart.classes()).toContain("save-btn--on");
    });

    it("is not there for partners", () => {
        store.commit("setUser", OWNER);
        expect(mountHeart().find("button").exists()).toBe(false);
    });
});

describe("DemoHint", () => {
    it("shows only while the demo accounts are on, and opens them on the login page", async () => {
        const hint = mount(DemoHint, { props: { back: "/saved" }, global: { plugins: [store] } });
        expect(hint.find("a").exists()).toBe(false);

        store.commit("setDemoLogin", true);
        await flushPromises();
        expect(hint.find("a").attributes("href")).toBe("/login?back=%2Fsaved&demo=1");
        expect(hint.text()).toContain("test user");
    });
});

describe("LoginPrompt", () => {
    let wrapper;
    afterEach(() => wrapper?.unmount());

    it("opens on a guest heart with the login and the test users, and closes with Esc", async () => {
        store.commit("setDemoLogin", true);
        wrapper = mount(LoginPrompt, { global: { plugins: [store] }, attachTo: document.body });
        expect(wrapper.find("[role=dialog]").exists()).toBe(false);

        store.commit("openLoginPrompt", { name: "Pizza Roma" });
        await flushPromises();
        expect(wrapper.find("#prompt-title").text()).toBe("Log in to save Pizza Roma");
        expect(wrapper.find("a.ui-btn--primary").attributes("href")).toBe("/login");
        expect(wrapper.find("a.ui-demo").attributes("href")).toBe("/login?demo=1");
        expect(document.activeElement).toBe(wrapper.find("a.ui-btn--primary").element);

        await wrapper.find(".ui-modal-backdrop").trigger("keydown", { key: "Escape" });
        expect(store.state.loginPrompt).toBeNull();
    });

    it("hides the test users when the demo is off", async () => {
        wrapper = mount(LoginPrompt, { global: { plugins: [store] } });
        store.commit("openLoginPrompt", { name: "Sushi Bar" });
        await flushPromises();
        expect(wrapper.find("a.ui-demo").exists()).toBe(false);
        await wrapper.find(".prompt-close").trigger("click");
        expect(store.state.loginPrompt).toBeNull();
    });
});

describe("Saved page", () => {
    const LIST = {
        restaurants: [{ id: 7, name: "Pizza Roma", slug: "pizza-roma", city: "Zürich", img: null, average: 4.5, count: 20 }],
        plates: [
            { id: 41, name: "Margherita", img: null, price: 14.5, orderable: true, restaurant: { name: "Pizza Roma", slug: "pizza-roma" } },
            { id: 42, name: "Chestnut soup", img: null, price: 9, orderable: false, restaurant: { name: "Alpenstube", slug: "alpenstube" } }
        ]
    };
    let wrapper;
    afterEach(() => wrapper?.unmount());

    const mountPage = async () => {
        wrapper = mount(MyFavourites, { global: { plugins: [store], stubs: { RouterLink: RouterLinkStub } } });
        await flushPromises();
        return wrapper;
    };

    it("lists restaurants and dishes with a link to their menu", async () => {
        store.commit("setUser", MARIO);
        axios.get.mockResolvedValue({ data: LIST });
        await mountPage();

        expect(axios.get).toHaveBeenCalledWith("/api/me/saved");
        expect(wrapper.text()).toContain("Pizza Roma");
        expect(wrapper.text()).toContain("€14.50");
        expect(wrapper.text()).toContain("From Alpenstube");
        expect(wrapper.text()).toContain("Not available right now");
        const links = wrapper.findAllComponents(RouterLinkStub).map(l => l.props("to"));
        expect(links).toContainEqual({ name: "restMenu", params: { slug: "alpenstube" } });
        expect(store.getters.isSaved("plate", 42)).toBe(true);
    });

    it("a heart removed on the page hides its card at once", async () => {
        store.commit("setUser", MARIO);
        axios.get.mockResolvedValue({ data: LIST });
        axios.delete.mockResolvedValue({ data: { saved: false } });
        await mountPage();

        await wrapper.find('[aria-label="Remove Margherita from saved"]').trigger("click");
        await flushPromises();
        expect(wrapper.text()).not.toContain("Margherita");
        expect(axios.delete).toHaveBeenCalledWith("/api/me/saved/plates/41");
    });

    it("shows the empty state", async () => {
        store.commit("setUser", MARIO);
        axios.get.mockResolvedValue({ data: { restaurants: [], plates: [] } });
        await mountPage();
        expect(wrapper.text()).toContain("Nothing saved yet");
    });

    it("invites a guest to log in, with the test users", async () => {
        store.commit("setDemoLogin", true);
        axios.get.mockRejectedValue({ response: { status: 401 } });
        await mountPage();

        expect(wrapper.text()).toContain("Log in to see what you saved");
        expect(wrapper.find('a[href="/login?back=%2Fsaved"]').exists()).toBe(true);
        expect(wrapper.find("a.ui-demo").attributes("href")).toBe("/login?back=%2Fsaved&demo=1");
        expect(console.error).not.toHaveBeenCalled();
    });
});
