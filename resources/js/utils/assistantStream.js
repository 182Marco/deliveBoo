// Server-Sent Events of POST /api/assistant/chat: pure parsing, no network (tests/js/assistant.spec.js)

// splits what has arrived so far into complete events and the unfinished rest: { events: [{ event, data }], rest }
const parseSse = buffer => {
    const normalized = buffer.replace(/\r\n/g, "\n");
    const blocks = normalized.split("\n\n");
    const rest = blocks.pop() ?? "";
    const events = [];
    for (const block of blocks) {
        let event = "message";
        const data = [];
        for (const line of block.split("\n")) {
            if (line.startsWith(":")) continue;
            if (line.startsWith("event:")) event = line.slice(6).trim();
            else if (line.startsWith("data:")) data.push(line.slice(5).replace(/^ /, ""));
        }
        if (!data.length) continue;
        try {
            events.push({ event, data: JSON.parse(data.join("\n")) });
        } catch {
            // a broken event is skipped, never shown
        }
    }
    return { events, rest };
};

// error code shown to the user (site.assistant.errors.*) for a failed request, from its status and JSON body
const errorCodeFor = (status, body) => {
    const code = body?.error;
    if (["daily_quota", "budget", "busy", "assistant_unavailable"].includes(code)) return code === "assistant_unavailable" ? "unavailable" : code;
    if (status === 429) return "throttled";
    if (status === 404 || status === 503) return "unavailable";
    return "failed";
};

export { errorCodeFor, parseSse };
