import { Icon } from "../Icon";
import { formatSql, t } from "../../utils";

let traceSeq = 0;

// a saved answer from before the status existed is read from its rows and error
const queryState = step => step.status ?? (step.error ? "error" : step.rows === 0 ? "empty" : "ok");

// the server sends a category; anything else (answers saved before the categories held the text of the database) gets the general sentence
const queryError = error => {
    if (!error) return null;
    const key = `assistant.trace.errors.${error}`;
    const text = t(key);
    return text === key ? t("assistant.trace.errors.internal_error") : text;
};

// the box between the question and the answer (demo project: it shows how the assistant got there): the reasoning summary of the model and
// every SELECT it ran, arranged for a person to read. Text only: the SQL is drawn token by token with plain interpolation, never as HTML.
// Open while the answer is being written (and stays as the person leaves it); a saved chat opens closed.
const assistantTraceLogic = {
    name: "AssistantTrace",
    components: { Icon },
    props: { trace: { type: Array, default: () => [] }, working: { type: Boolean, default: false } },
    data() {
        return { open: this.working, panelId: `assistant-trace-${traceSeq++}` };
    },
    computed: {
        steps() {
            let n = 0;
            return this.trace.map(step => (step.type === "query" ? { ...step, n: ++n, state: queryState(step), errorText: queryError(step.error), lines: formatSql(step.sql) } : step));
        },
        // the counters are the statements that ran, not the tool calls and not what the model said it did
        queries() {
            return this.trace.filter(step => step.type === "query").length;
        },
        counts() {
            const states = this.trace.filter(step => step.type === "query").map(queryState);
            return { ok: states.filter(state => state === "ok").length, failed: states.filter(state => state === "error").length, empty: states.filter(state => state === "empty").length };
        }
    },
    methods: { t }
};

export { assistantTraceLogic, queryError, queryState };
