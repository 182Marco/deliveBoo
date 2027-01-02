// AI assistant of the site (.claude/plans/PIANO_ASSISTENTE_AI.md): SSE parser, safe text blocks, store, button and shell.
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import axios from "axios";
import { createAppStore } from "../../resources/js/store.js";
import { AssistantFab, AssistantShell } from "../../resources/js/components";
import { errorCodeFor, parseSse, toBlocks } from "../../resources/js/utils";

vi.mock("axios", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

const sse = (...events) => events.map(([event, data]) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join("");

// a fetch whose body streams the given chunks
const streamOf = chunks => {
    const encoder = new TextEncoder();
    let index = 0;
    return {
        getReader: () => ({ read: async () => (index < chunks.length ? { value: encoder.encode(chunks[index++]), done: false } : { done: true }) })
    };
};

let store;
beforeEach(() => {
    localStorage.clear();
    axios.get.mockReset();
    vi.spyOn(console, "error").mockImplementation(() => {});
    store = createAppStore();
});
afterEach(() => vi.restoreAllMocks());

describe("parseSse", () => {
    it("returns complete events and keeps the unfinished rest", () => {
        const text = sse(["text", { delta: "Hel" }], ["text", { delta: "lo" }]);
        const cut = text.slice(0, text.length - 5);
        const first = parseSse(cut);
        expect(first.events).toEqual([{ event: "text", data: { delta: "Hel" } }]);
        const second = parseSse(first.rest + text.slice(cut.length));
        expect(second.events).toEqual([{ event: "text", data: { delta: "lo" } }]);
        expect(second.rest).toBe("");
    });

    it("skips comments and broken events, handles CRLF", () => {
        const { events } = parseSse(": ping\n\nevent: text\r\ndata: {bad\r\n\r\nevent: done\r\ndata: {}\r\n\r\n");
        expect(events).toEqual([{ event: "done", data: {} }]);
    });
});

describe("errorCodeFor", () => {
    it("maps the server answers to messages of the site", () => {
        expect(errorCodeFor(429, { error: "daily_quota" })).toBe("daily_quota");
        expect(errorCodeFor(429, { error: "budget" })).toBe("budget");
        expect(errorCodeFor(429, { error: "busy" })).toBe("busy");
        expect(errorCodeFor(429, {})).toBe("throttled");
        expect(errorCodeFor(503, { error: "assistant_unavailable" })).toBe("unavailable");
        expect(errorCodeFor(404, null)).toBe("unavailable");
        expect(errorCodeFor(500, null)).toBe("failed");
    });
});

describe("toBlocks", () => {
    it("builds paragraphs, bold, lists and tables, and never anything executable", () => {
        const blocks = toBlocks("Hello **world**\n\n- one\n- two\n\n1. a\n2. b\n\n| A | B |\n|---|---|\n| 1 | 2 |\n\n<script>alert(1)</script> [x](http://evil) ![i](http://evil/p.png)");
        expect(blocks.map(block => block.type)).toEqual(["p", "ul", "ol", "table", "p"]);
        expect(blocks[0].parts).toEqual([{ text: "Hello ", bold: false }, { text: "world", bold: true }]);
        expect(blocks[1].items).toHaveLength(2);
        expect(blocks[3].head[0][0].text).toBe("A");
        expect(blocks[3].rows[0][1][0].text).toBe("2");
        // markup stays text: the template interpolates it, so it is escaped
        expect(blocks[4].parts[0].text).toContain("<script>");
    });
});

describe("store", () => {
    it("shows the assistant only when the server has it on", async () => {
        axios.get.mockResolvedValue({ data: { user: null, demo_login: false, assistant: true } });
        await store.dispatch("loadUser");
        expect(store.state.assistantEnabled).toBe(true);
        axios.get.mockResolvedValue({ data: { user: null, demo_login: false } });
        await store.dispatch("loadUser");
        expect(store.state.assistantEnabled).toBe(false);
    });

    it("keeps the chats out of localStorage", () => {
        store.commit("newAssistantChat");
        store.commit("pushAssistantMessage", { id: "m1", role: "user", text: "secret question" });
        store.commit("setAssistantEnabled", true);
        const saved = localStorage.getItem("vuex") ?? "";
        expect(saved).not.toContain("secret question");
        expect(saved).not.toContain("assistantEnabled");
    });

    it("streams an answer into the active chat and sends the earlier turns as plain text", async () => {
        const bodies = [];
        vi.stubGlobal("fetch", vi.fn(async (url, init) => {
            bodies.push(JSON.parse(init.body));
            return { ok: true, body: streamOf([sse(["text", { delta: "Hi " }]), sse(["text", { delta: "there" }], ["done", {}])]) };
        }));
        await store.dispatch("askAssistant", { message: "hello", context: {} });
        const chat = store.state.assistant.chats[0];
        expect(chat.title).toBe("hello");
        expect(chat.messages.map(message => [message.role, message.text])).toEqual([["user", "hello"], ["assistant", "Hi there"]]);
        expect(chat.messages[1].working).toBe(false);
        await store.dispatch("askAssistant", { message: "and now?", context: { restaurant_slug: "x" } });
        expect(bodies[1].history).toEqual([{ role: "user", content: "hello" }, { role: "assistant", content: "Hi there" }]);
        expect(bodies[1].context).toEqual({ restaurant_slug: "x" });
        expect(store.state.assistant.busy).toBe(false);
        vi.unstubAllGlobals();
    });

    it("shows the reason when the server refuses, and when the stream carries an error", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: false, status: 429, json: async () => ({ error: "daily_quota" }) })));
        await store.dispatch("askAssistant", { message: "one" });
        expect(store.state.assistant.chats[0].messages[1].error).toBe("daily_quota");

        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: true, body: streamOf([sse(["error", { code: "too_slow" }], ["done", {}])]) })));
        await store.dispatch("askAssistant", { message: "two" });
        expect(store.state.assistant.chats[0].messages[3].error).toBe("too_slow");
        // failed turns never go back to the model as history
        const bodies = [];
        vi.stubGlobal("fetch", vi.fn(async (url, init) => {
            bodies.push(JSON.parse(init.body));
            return { ok: true, body: streamOf([sse(["done", {}])]) };
        }));
        await store.dispatch("askAssistant", { message: "three" });
        expect(bodies[0].history.map(item => item.content)).toEqual(["one", "two"]);
        vi.unstubAllGlobals();
    });

    it("does not start a second answer while one is running", async () => {
        let release;
        vi.stubGlobal("fetch", vi.fn(() => new Promise(resolve => (release = () => resolve({ ok: true, body: streamOf([sse(["done", {}])]) })))));
        const first = store.dispatch("askAssistant", { message: "a" });
        await store.dispatch("askAssistant", { message: "b" });
        expect(fetch).toHaveBeenCalledTimes(1);
        release();
        await first;
        vi.unstubAllGlobals();
    });
});

describe("components", () => {
    const mountWith = (component, route = { name: "home", params: {} }) =>
        mount(component, { global: { plugins: [store], mocks: { $route: route } }, attachTo: document.body });

    it("shows the button only while enabled, and not on the payment page", async () => {
        const wrapper = mountWith(AssistantFab);
        expect(wrapper.find("button").exists()).toBe(false);
        store.commit("setAssistantEnabled", true);
        await flushPromises();
        expect(wrapper.find("button.assistant-fab").exists()).toBe(true);
        wrapper.unmount();
        const pay = mountWith(AssistantFab, { name: "payment", params: {} });
        expect(pay.find("button").exists()).toBe(false);
        pay.unmount();
    });

    it("opens the chat, sends a question, blocks the page behind it and closes with Escape", async () => {
        store.commit("setAssistantEnabled", true);
        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: true, body: streamOf([sse(["text", { delta: "**Pizza** it is" }], ["done", {}])]) })));
        const host = document.createElement("div");
        host.className = "app";
        host.innerHTML = '<main id="main">page</main>';
        document.body.appendChild(host);
        const wrapper = mount(AssistantShell, { global: { plugins: [store], mocks: { $route: { name: "home", params: {} } } }, attachTo: host });
        expect(wrapper.find(".assistant-shell").exists()).toBe(false);

        store.commit("openAssistant");
        await flushPromises();
        expect(wrapper.find(".assistant-shell").attributes("role")).toBe("dialog");
        expect(document.documentElement.classList.contains("assistant-lock")).toBe(true);
        expect(host.querySelector("#main").hasAttribute("inert")).toBe(true);

        await wrapper.find("textarea").setValue("what's good?");
        await wrapper.find("form").trigger("submit");
        await flushPromises();
        expect(wrapper.text()).toContain("what's good?");
        expect(wrapper.find("strong").text()).toBe("Pizza");

        await wrapper.find(".assistant-shell").trigger("keydown.esc");
        await flushPromises();
        expect(store.state.assistant.open).toBe(false);
        expect(document.documentElement.classList.contains("assistant-lock")).toBe(false);
        expect(host.querySelector("#main").hasAttribute("inert")).toBe(false);
        wrapper.unmount();
        host.remove();
        vi.unstubAllGlobals();
    });
});

describe("saved conversations", () => {
    it("lists the saved chats, opens one with its messages and keeps masked answers out of the history", async () => {
        axios.get.mockImplementation(async url => {
            if (url === "/api/assistant/conversations") return { data: { conversations: [{ id: "u-1", title: "Old chat" }] } };
            if (url === "/api/assistant/conversations/u-1")
                return { data: { messages: [{ id: 1, role: "user", content: "q", masked: false }, { id: 2, role: "assistant", content: "", masked: true }] } };
            throw new Error(`unexpected ${url}`);
        });
        store.commit("setUser", { id: 1 });
        await store.dispatch("loadAssistantChats");
        await store.dispatch("loadAssistantChats");
        expect(store.state.assistant.chats).toHaveLength(1);
        expect(store.state.assistant.chats[0]).toMatchObject({ title: "Old chat", serverId: "u-1", loaded: false });

        await store.dispatch("openAssistantChat", store.state.assistant.chats[0].id);
        const chat = store.state.assistant.chats[0];
        expect(chat.messages.map(message => [message.role, message.masked])).toEqual([["user", false], ["assistant", true]]);

        const bodies = [];
        vi.stubGlobal("fetch", vi.fn(async (url, init) => {
            bodies.push(JSON.parse(init.body));
            return { ok: true, body: streamOf([sse(["meta", { conversation_id: "u-1" }], ["text", { delta: "ok" }], ["done", {}])]) };
        }));
        await store.dispatch("askAssistant", { message: "again" });
        expect(bodies[0].conversation_id).toBe("u-1");
        expect(bodies[0].history.map(item => item.content)).toEqual(["q"]);
        vi.unstubAllGlobals();
    });

    it("remembers the id the server gives to a new chat, and deletes on the server", async () => {
        store.commit("setUser", { id: 1 });
        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: true, body: streamOf([sse(["meta", { conversation_id: "u-9" }], ["done", {}])]) })));
        await store.dispatch("askAssistant", { message: "hello" });
        const chat = store.state.assistant.chats[0];
        expect(chat.serverId).toBe("u-9");
        axios.delete.mockResolvedValue({ data: { deleted: true } });
        await store.dispatch("deleteAssistantChat", chat.id);
        expect(axios.delete).toHaveBeenCalledWith("/api/assistant/conversations/u-9");
        expect(store.state.assistant.chats.some(item => item.serverId === "u-9")).toBe(false);
        vi.unstubAllGlobals();
    });

    it("asks for nothing while logged out", async () => {
        axios.get.mockReset();
        await store.dispatch("loadAssistantChats");
        expect(axios.get).not.toHaveBeenCalled();
    });
});

describe("order proposal", () => {
    const proposal = (extra = {}) => ({
        version: 1,
        restaurant: { id: 12, name: "Trattoria <b>Rosa</b>", slug: "trattoria-rosa", open_now: true },
        lines: [
            { plate_id: 3, name: "Margherita", quantity: 2, unit_price: 9.5, line_total: 19, contains: ["gluten"], undeclared: false },
            { plate_id: 4, name: "Tiramisù", quantity: 1, unit_price: 6, line_total: 6, contains: [], undeclared: true }
        ],
        subtotal: 25, estimated_total: 25, budget_eur: 20, min_order: 30, within_budget: false, indicative: true,
        warnings: [{ code: "min_order_not_reached" }, { code: "allergens_not_declared", plate_id: 4 }, { code: "closed_now" }],
        ...extra
    });

    it("attaches the card the server sent to the answer being written", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: true, body: streamOf([sse(["proposal", { proposal: proposal() }], ["text", { delta: "Here" }], ["done", {}])]) })));
        await store.dispatch("askAssistant", { message: "lunch" });
        expect(store.state.assistant.chats[0].messages[1].proposal.restaurant.id).toBe(12);
        vi.unstubAllGlobals();
    });

    it("shows names, prices and warnings as text, and never as markup", async () => {
        const { AssistantProposal } = await import("../../resources/js/components");
        const wrapper = mount(AssistantProposal, { props: { proposal: proposal() }, global: { plugins: [store] } });
        expect(wrapper.text()).toContain("Trattoria <b>Rosa</b>");
        expect(wrapper.find("h4 b").exists()).toBe(false);
        expect(wrapper.text()).toContain("2×");
        expect(wrapper.text()).toContain("€25.00");
        expect(wrapper.text()).toContain("gluten");
        expect(wrapper.text()).toContain("€20.00");
        expect(wrapper.text()).toContain("€30.00");
        expect(wrapper.findAll(".assistant-prop-warning")).toHaveLength(4);
        expect(wrapper.find("a").attributes("href")).toBe("/chosen-restaurant-menu-and-details/trattoria-rosa");
    });

    it("sends only ids and quantities to the bag, fills an empty one and opens it", async () => {
        const { startFill } = await import("../../resources/js/utils");
        const fake = { state: { cartMode: "server" }, getters: { cartCount: 0 }, commit: vi.fn(), dispatch: vi.fn(async () => ({ ok: true })) };
        const router = { push: vi.fn() };
        await startFill({ store: fake, router }, proposal());
        expect(fake.dispatch).toHaveBeenCalledWith("reorder", {
            fill: { restaurant_id: 12, lines: [{ plate_id: 3, quantity: 2 }, { plate_id: 4, quantity: 1 }] }
        });
        expect(router.push).toHaveBeenCalledWith({ name: "cart" });
    });

    it("asks before replacing a bag with dishes, and goes to the menu while the bag is local", async () => {
        const { startFill } = await import("../../resources/js/utils");
        const full = { state: { cartMode: "server" }, getters: { cartCount: 3 }, commit: vi.fn(), dispatch: vi.fn() };
        await startFill({ store: full, router: { push: vi.fn() } }, proposal());
        expect(full.dispatch).not.toHaveBeenCalled();
        expect(full.commit).toHaveBeenCalledWith("askReorder", expect.objectContaining({ fill: expect.objectContaining({ restaurant_id: 12 }), restaurant: { name: "Trattoria <b>Rosa</b>", slug: "trattoria-rosa" } }));

        const local = { state: { cartMode: "local" }, getters: { cartCount: 0 }, commit: vi.fn(), dispatch: vi.fn() };
        const router = { push: vi.fn() };
        await startFill({ store: local, router }, proposal());
        expect(router.push).toHaveBeenCalledWith({ name: "restMenu", params: { slug: "trattoria-rosa" } });
    });

    it("the store sends the proposal to the fill endpoint, with the replacement flag the person confirmed", async () => {
        axios.get.mockResolvedValue({ data: { cart: null, notices: [] } });
        axios.post.mockResolvedValue({ data: { cart: { owner: "guest", version: 1, restaurant: null, items: [], count: 0, total: 0 }, notices: [] } });
        store.commit("setCartMode", "server");
        const fill = { restaurant_id: 12, lines: [{ plate_id: 3, quantity: 2 }] };
        const result = await store.dispatch("reorder", { fill, replace: true });
        expect(result.ok).toBe(true);
        expect(axios.post.mock.calls[0].slice(0, 2)).toEqual(["/api/cart/fill", { ...fill, replace: true }]);
    });
});

describe("moderation report", () => {
    const report = (extra = {}) => ({
        version: 1,
        findings: [{ review_id: 7, restaurant_id: 1, restaurant_name: "Mc <i>Donald's</i>", rating: 1, excerpt: "<script>x</script> awful", reason: "offensive language", category: "vulgar", severity: "high", hidden: false }],
        scanned: 100, truncated: true, link: "/platform/tables/reviews?ids=7", ...extra
    });

    it("attaches the report to the answer", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => ({ ok: true, body: streamOf([sse(["findings", { findings: report() }], ["done", {}])]) })));
        await store.dispatch("askAssistant", { message: "scan" });
        expect(store.state.assistant.chats[0].messages[1].findings.link).toBe("/platform/tables/reviews?ids=7");
        vi.unstubAllGlobals();
    });

    it("shows the findings as text with the link to the backoffice", async () => {
        const { AssistantFindings } = await import("../../resources/js/components");
        const wrapper = mount(AssistantFindings, { props: { findings: report() } });
        expect(wrapper.text()).toContain("<script>x</script> awful");
        expect(wrapper.find("script").exists()).toBe(false);
        expect(wrapper.text()).toContain("Mc <i>Donald's</i>");
        expect(wrapper.text()).toContain("100");
        expect(wrapper.find("a").attributes("href")).toBe("/platform/tables/reviews?ids=7");
        const empty = mount(AssistantFindings, { props: { findings: report({ findings: [], link: null, truncated: false }) } });
        expect(empty.find("a").exists()).toBe(false);
        expect(empty.text()).toContain("No review looked inappropriate");
    });
});

describe("reasoning and queries", () => {
    const trace = () => [
        { type: "thought", text: "I check the restaurants." },
        { type: "query", sql: "SELECT name FROM restaurants WHERE city = 'Zürich' LIMIT 3", rows: 3, ms: 12, error: null },
        { type: "query", sql: "SELECT * FROM orders", rows: null, ms: null, error: "SQLSTATE[42P01]: relation orders" }
    ];

    it("collects the reasoning and every query while the answer streams", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => ({
            ok: true,
            body: streamOf([sse(
                ["thinking", { delta: "I check " }], ["thinking", { delta: "the restaurants." }],
                ["query", { n: 1, tool: "run_sql", source: "model", sql: "SELECT 1", status: "ok", rows: 1, ms: 5, error: null }],
                ["tool", { name: "run_sql", ok: true }],
                ["query", { n: 2, tool: "simulate_fees", source: "server", sql: "select * from platform_fee_settings", status: "empty", rows: 0, ms: 2, error: null }],
                ["tool", { name: "simulate_fees", ok: true }],
                ["text", { delta: "Done" }], ["done", {}]
            )])
        })));
        await store.dispatch("askAssistant", { message: "hi" });
        const message = store.state.assistant.chats[0].messages[1];
        expect(message.text).toBe("Done");
        expect(message.trace).toEqual([
            { type: "thought", text: "I check the restaurants." },
            { type: "query", tool: "run_sql", source: "model", sql: "SELECT 1", status: "ok", rows: 1, ms: 5, error: null },
            { type: "query", tool: "simulate_fees", source: "server", sql: "select * from platform_fee_settings", status: "empty", rows: 0, ms: 2, error: null }
        ]);
        vi.unstubAllGlobals();
    });

    it("moves the words said before a tool out of the answer and into the reasoning", async () => {
        vi.stubGlobal("fetch", vi.fn(async () => ({
            ok: true,
            body: streamOf([sse(
                ["ready", {}],
                ["thinking", { delta: "Plan." }],
                ["text", { delta: "Let me " }], ["text", { delta: "check." }],
                ["demote", { text: "Let me check." }],
                ["query", { n: 1, tool: "run_sql", source: "model", sql: "SELECT 1", status: "ok", rows: 1, ms: 1, error: null }],
                ["text", { delta: "Answer." }], ["done", {}]
            )])
        })));
        await store.dispatch("askAssistant", { message: "hi" });
        const message = store.state.assistant.chats[0].messages[1];
        expect(message.text).toBe("Answer.");
        expect(message.trace[0]).toEqual({ type: "thought", text: "Plan.\n\nLet me check." });
        expect(message.trace[1].type).toBe("query");
        vi.unstubAllGlobals();
    });

    it("shows a sentence, never a technical code, when an answer fails", async () => {
        store.commit("setAssistantEnabled", true);
        store.commit("newAssistantChat");
        store.commit("pushAssistantMessage", { id: "a1", role: "assistant", text: "", error: "model_unavailable", trace: [{ type: "query", sql: "SELECT 1", rows: null, ms: 9, error: "timeout" }] });
        store.commit("pushAssistantMessage", { id: "a2", role: "assistant", text: "", error: "a_code_of_tomorrow" });
        const wrapper = mount(AssistantShell, { global: { plugins: [store], mocks: { $route: { name: "home", params: {} } } } });
        store.commit("openAssistant");
        await flushPromises();
        const shown = wrapper.findAll(".assistant-msg-error").map(item => item.text());
        expect(shown).toEqual(["The assistant is not available right now.", "Something went wrong. Please try again."]);
        expect(wrapper.find(".assistant-trace-error").text()).toBe("This search took too long.");
    });

    it("remembers the choice to hide the reasoning in this browser", () => {
        expect(store.state.assistant.showTrace).toBe(true);
        store.commit("setAssistantTrace", false);
        expect(localStorage.getItem("foodsy_assistant_trace")).toBe("0");
        expect(createAppStore().state.assistant.showTrace).toBe(false);
    });

    it("shows the box between question and answer as plain text, readable queries, and the toggle button hides it", async () => {
        axios.get.mockResolvedValue({ data: { user: null, assistant: true } });
        store.commit("setAssistantEnabled", true);
        store.commit("newAssistantChat");
        store.commit("pushAssistantMessage", { id: "u1", role: "user", text: "question" });
        store.commit("pushAssistantMessage", { id: "a1", role: "assistant", text: "answer", trace: trace() });
        const wrapper = mount(AssistantShell, { global: { plugins: [store], mocks: { $route: { name: "home", params: {} } } }, attachTo: document.body });
        store.commit("openAssistant");
        await flushPromises();

        const box = wrapper.find(".assistant-trace");
        expect(box.exists()).toBe(true);
        // the box sits before the answer and after the question
        const articles = wrapper.findAll("article.assistant-msg");
        expect(articles[1].find(".assistant-trace").exists()).toBe(true);
        expect(box.text()).toContain("I check the restaurants.");
        expect(box.text()).toContain("2 queries");
        // the counters are the statements that ran: 1 ok, 1 failed, none empty
        expect(box.text()).toContain("1 ok, 1 failed, 0 empty");
        expect(box.findAll(".assistant-trace-state--ok")).toHaveLength(1);
        expect(box.findAll(".assistant-trace-state--error")).toHaveLength(1);
        // a query is split into lines, a refused one shows why and no rows
        expect(box.findAll(".assistant-trace-line").length).toBeGreaterThan(3);
        expect(box.text()).toContain("This search could not be completed.");
        // the text of the database (answers saved before the categories) never reaches the screen
        expect(box.text()).not.toContain("SQLSTATE");
        expect(box.text()).toContain("3 rows");
        // the panel starts closed for a saved answer and opens on click
        const head = box.find(".assistant-trace-head");
        expect(head.attributes("aria-expanded")).toBe("false");
        expect(box.find(".assistant-trace-panel-in").attributes("inert")).toBeDefined();
        await head.trigger("click");
        expect(head.attributes("aria-expanded")).toBe("true");
        expect(box.find(".assistant-trace-panel-in").attributes("inert")).toBeUndefined();

        const toggle = wrapper.find(".assistant-head-trace");
        expect(toggle.text()).toContain("Hide reasoning");
        await toggle.trigger("click");
        await flushPromises();
        expect(store.state.assistant.showTrace).toBe(false);
        expect(wrapper.find(".assistant-head-trace").text()).toContain("Show reasoning");
        wrapper.unmount();
    });

    it("an answer without any step has no box once it is finished", async () => {
        store.commit("newAssistantChat");
        store.commit("pushAssistantMessage", { id: "a1", role: "assistant", text: "plain", trace: null });
        const wrapper = mount(AssistantShell, { global: { plugins: [store], mocks: { $route: { name: "home", params: {} } } }, attachTo: document.body });
        store.commit("openAssistant");
        await flushPromises();
        expect(wrapper.find(".assistant-trace").exists()).toBe(false);
        wrapper.unmount();
    });
});
