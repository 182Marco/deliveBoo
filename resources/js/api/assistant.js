import axios from "axios";
import { errorCodeFor, parseSse } from "../utils/assistantStream.js";

// the XSRF cookie of Laravel (same origin): fetch does not add it by itself like axios does
const xsrfToken = () => {
    const match = typeof document === "undefined" ? null : document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : "";
};

// one question to the assistant, answered as a stream of events ({ event: "text" | "tool" | "usage" | "error" | "done", data }).
// onEvent gets each one as it arrives. Resolves when the stream ends; rejects with { code } (site.assistant.errors.*)
// when the server refuses before streaming. `signal` stops the answer (the server notices the closed connection).
const streamAssistant = async ({ message, history, conversationId, context, signal, onEvent }) => {
    let response;
    try {
        response = await fetch("/api/assistant/chat", {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json", Accept: "text/event-stream", "X-XSRF-TOKEN": xsrfToken() },
            body: JSON.stringify({ message, history, context, ...(conversationId ? { conversation_id: conversationId } : {}) }),
            signal
        });
    } catch (error) {
        if (error?.name === "AbortError") throw error;
        throw { code: "failed" };
    }
    if (!response.ok) {
        let body = null;
        try {
            body = await response.json();
        } catch {
            // not JSON: the status is enough
        }
        throw { code: errorCodeFor(response.status, body) };
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = "";
    for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });
        const parsed = parseSse(buffer);
        buffer = parsed.rest;
        parsed.events.forEach(onEvent);
    }
};

// saved conversations of a signed-in account (a guest gets 401): newest first, one conversation with its messages, delete
const fetchAssistantChats = async () => (await axios.get("/api/assistant/conversations")).data.conversations;
const fetchAssistantChat = async id => (await axios.get(`/api/assistant/conversations/${id}`)).data;
const removeAssistantChat = async id => (await axios.delete(`/api/assistant/conversations/${id}`)).data;

export { fetchAssistantChat, fetchAssistantChats, removeAssistantChat, streamAssistant };
