import { fetchAssistantChat, fetchAssistantChats, removeAssistantChat, streamAssistant } from "./api";

// AI assistant (.claude/plans/PIANO_ASSISTENTE_AI.md): one module for the site store and for the small store of the Blade pages
// (jsBack/assistant.js). Never saved in localStorage: a chat lives in this tab only.

// the reasoning boxes can be hidden for good: a preference of this browser (not a chat, so not subject to "never in localStorage")
const TRACE_KEY = "foodsy_assistant_trace";
const readTracePreference = () => {
    try {
        return localStorage.getItem(TRACE_KEY) !== "0";
    } catch {
        return true;
    }
};

const assistantState = () => ({
    // shown only while the server has it on (/api/me assistant); the Blade pages set it from the layout
    assistantEnabled: false,
    assistant: { open: false, sidebar: false, busy: false, activeId: null, chats: [], showTrace: readTracePreference() }
});

const assistantMutations = {
    // conversations saved on the server, added to the list once (a chat already shown keeps its messages)
    addAssistantChats: (state, saved) => {
        for (const item of saved) {
            if (state.assistant.chats.some(chat => chat.serverId === item.id)) continue;
            state.assistant.chats.push({ id: `s${item.id}`, title: item.title, messages: [], serverId: item.id, loaded: false });
        }
    },
    setAssistantChatMessages: (state, { id, messages }) => {
        const chat = state.assistant.chats.find(item => item.id === id);
        if (chat) Object.assign(chat, { messages, loaded: true });
    },
    setAssistantChatServerId: (state, { id, serverId }) => {
        const chat = state.assistant.chats.find(item => item.id === id);
        if (chat) chat.serverId = serverId;
    },
    removeAssistantChat: (state, id) => {
        state.assistant.chats = state.assistant.chats.filter(chat => chat.id !== id);
        if (state.assistant.activeId === id) state.assistant.activeId = null;
    },
    setAssistantEnabled: (state, enabled) => {
        state.assistantEnabled = !!enabled;
    },
    openAssistant: state => {
        state.assistant.open = true;
    },
    closeAssistant: state => {
        state.assistant.open = false;
    },
    toggleAssistantSidebar: (state, value) => {
        state.assistant.sidebar = value ?? !state.assistant.sidebar;
    },
    // a fresh empty conversation (an empty one that already exists is reused)
    newAssistantChat: state => {
        const empty = state.assistant.chats.find(chat => !chat.messages.length);
        if (empty) {
            state.assistant.activeId = empty.id;
            return;
        }
        const id = `c${Date.now().toString(36)}${state.assistant.chats.length}`;
        state.assistant.chats.unshift({ id, title: "", messages: [], serverId: null, loaded: true });
        state.assistant.activeId = id;
    },
    selectAssistantChat: (state, id) => {
        if (state.assistant.chats.some(chat => chat.id === id)) state.assistant.activeId = id;
    },
    // message: { id, role: "user" | "assistant", text, error?, working? }
    pushAssistantMessage: (state, message) => {
        const chat = state.assistant.chats.find(item => item.id === state.assistant.activeId);
        if (!chat) return;
        if (!chat.title && message.role === "user") chat.title = message.text.slice(0, 60);
        chat.messages.push(message);
    },
    patchAssistantMessage: (state, { id, patch }) => {
        for (const chat of state.assistant.chats) {
            const message = chat.messages.find(item => item.id === id);
            if (message) Object.assign(message, patch);
        }
    },
    appendAssistantText: (state, { id, delta }) => {
        for (const chat of state.assistant.chats) {
            const message = chat.messages.find(item => item.id === id);
            if (message) message.text += delta;
        }
    },
    setAssistantTrace: (state, show) => {
        state.assistant.showTrace = !!show;
        try {
            localStorage.setItem(TRACE_KEY, show ? "1" : "0");
        } catch {
            // private mode: the choice lasts until the page is closed
        }
    },
    // the steps of the answer, in the order they happen: reasoning text grows, every query is a step of its own
    addAssistantThought: (state, { id, delta }) => {
        for (const chat of state.assistant.chats) {
            const message = chat.messages.find(item => item.id === id);
            if (!message) continue;
            message.trace ??= [];
            const last = message.trace.at(-1);
            if (last?.type === "thought") last.text += delta;
            else message.trace.push({ type: "thought", text: delta.replace(/^\s+/, "") });
        }
    },
    // text the model wrote before calling a tool is reasoning, not the answer: out of the text, into the box
    demoteAssistantText: (state, { id, text }) => {
        for (const chat of state.assistant.chats) {
            const message = chat.messages.find(item => item.id === id);
            if (!message) continue;
            if (message.text.endsWith(text)) message.text = message.text.slice(0, message.text.length - text.length);
            message.trace ??= [];
            const last = message.trace.at(-1);
            const clean = text.trim();
            if (last?.type === "thought") last.text += `\n\n${clean}`;
            else message.trace.push({ type: "thought", text: clean });
        }
    },
    // one SQL statement that REALLY ran (the server records them, the model does not report them): the whole record is kept
    addAssistantQuery: (state, { id, step }) => {
        for (const chat of state.assistant.chats) {
            const message = chat.messages.find(item => item.id === id);
            if (!message) continue;
            message.trace ??= [];
            message.trace.push({
                type: "query",
                tool: step.tool ?? null,
                source: step.source ?? null,
                sql: step.sql,
                status: step.status ?? null,
                rows: step.rows ?? null,
                ms: step.ms ?? null,
                error: step.error ?? null
            });
        }
    },
    setAssistantBusy: (state, busy) => {
        state.assistant.busy = !!busy;
    }
};

// the answer being streamed can be stopped (one at a time, so one controller is enough)
let assistantAbort = null;
const HISTORY_TURNS = 20;
let messageSeq = 0;

const createAssistantActions = () => ({
    // the saved chats of a signed-in account, once per opening (guests simply have none)
    loadAssistantChats: async ({ state, commit }) => {
        if ("user" in state && !state.user) return;
        try {
            commit("addAssistantChats", await fetchAssistantChats());
        } catch {
            // 401/404: nothing saved to show
        }
    },
    // shows a chat; a saved one that was not opened yet brings its messages first
    openAssistantChat: async ({ state, commit }, id) => {
        commit("selectAssistantChat", id);
        const chat = state.assistant.chats.find(item => item.id === id);
        if (!chat || chat.loaded || !chat.serverId) return;
        try {
            const { messages } = await fetchAssistantChat(chat.serverId);
            commit("setAssistantChatMessages", {
                id,
                messages: messages.map(item => ({ id: `s${item.id}`, role: item.role, text: item.content, masked: item.masked, proposal: item.proposal ?? null, findings: item.findings ?? null, trace: item.trace ?? null }))
            });
        } catch {
            commit("removeAssistantChat", id);
        }
    },
    deleteAssistantChat: async ({ state, commit }, id) => {
        const chat = state.assistant.chats.find(item => item.id === id);
        if (chat?.serverId) {
            try {
                await removeAssistantChat(chat.serverId);
            } catch {
                return;
            }
        }
        commit("removeAssistantChat", id);
        if (!state.assistant.activeId) commit("newAssistantChat");
    },
    // asks the assistant; the answer grows in the last message of the active chat as it streams
    askAssistant: async ({ state, commit }, { message, context }) => {
        const text = String(message ?? "").trim();
        if (!text || state.assistant.busy) return;
        if (!state.assistant.activeId) commit("newAssistantChat");
        const chat = state.assistant.chats.find(item => item.id === state.assistant.activeId);
        // earlier turns, text only: the server treats them as untrusted anyway
        const history = chat.messages
            .filter(item => item.text && !item.error && !item.masked)
            .slice(-HISTORY_TURNS)
            .map(item => ({ role: item.role, content: item.text }));
        const id = `m${Date.now().toString(36)}${messageSeq++}`;
        commit("pushAssistantMessage", { id: `${id}u`, role: "user", text });
        commit("pushAssistantMessage", { id, role: "assistant", text: "", working: true, error: "" });
        commit("setAssistantBusy", true);
        assistantAbort = new AbortController();
        try {
            await streamAssistant({
                message: text,
                history,
                conversationId: chat.serverId,
                context,
                signal: assistantAbort.signal,
                onEvent: ({ event, data }) => {
                    if (event === "text") commit("appendAssistantText", { id, delta: data.delta ?? "" });
                    else if (event === "thinking") commit("addAssistantThought", { id, delta: data.delta ?? "" });
                    else if (event === "demote") commit("demoteAssistantText", { id, text: data.text ?? "" });
                    else if (event === "query" && typeof data.sql === "string") commit("addAssistantQuery", { id, step: data });
                    else if (event === "replace" && typeof data.text === "string") commit("patchAssistantMessage", { id, patch: { text: data.text } });
                    else if (event === "findings") commit("patchAssistantMessage", { id, patch: { findings: data.findings } });
                    else if (event === "proposal") commit("patchAssistantMessage", { id, patch: { proposal: data.proposal } });
                    else if (event === "meta") commit("setAssistantChatServerId", { id: chat.id, serverId: data.conversation_id });
                    else if (event === "error") commit("patchAssistantMessage", { id, patch: { error: data.code ?? "failed" } });
                }
            });
        } catch (error) {
            if (error?.name !== "AbortError") commit("patchAssistantMessage", { id, patch: { error: error?.code ?? "failed" } });
        } finally {
            commit("patchAssistantMessage", { id, patch: { working: false } });
            commit("setAssistantBusy", false);
            assistantAbort = null;
        }
    },
    stopAssistant: () => assistantAbort?.abort()
});

export { assistantMutations, assistantState, createAssistantActions };
