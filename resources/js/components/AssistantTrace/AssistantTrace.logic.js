import { Icon } from "../Icon";
import { formatSql, t } from "../../utils";

let traceSeq = 0;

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
            return this.trace.map(step => (step.type === "query" ? { ...step, n: ++n, lines: formatSql(step.sql) } : step));
        },
        queries() {
            return this.trace.filter(step => step.type === "query").length;
        }
    },
    methods: { t }
};

export { assistantTraceLogic };
