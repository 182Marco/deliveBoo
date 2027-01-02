import { mapState } from "vuex";
import { AssistantFindings } from "../AssistantFindings";
import { AssistantProposal } from "../AssistantProposal";
import { AssistantTrace } from "../AssistantTrace";
import { t, toBlocks } from "../../utils";

// one message of the chat: the text of the person as typed, the answer of the assistant as safe blocks (utils/assistantText.js)
const assistantMessageLogic = {
    name: "AssistantMessage",
    components: { AssistantFindings, AssistantProposal, AssistantTrace },
    props: { message: { type: Object, required: true } },
    computed: {
        ...mapState(["assistant"]),
        // the reasoning and queries of an answer, when the person wants them and there is something to show (or it is still being written)
        showTrace() {
            return this.message.role === "assistant" && this.assistant.showTrace && !this.message.masked && (!!this.message.trace?.length || !!this.message.working);
        },
        // a code without a sentence of its own never reaches the screen
        errorText() {
            const key = `assistant.errors.${this.message.error}`;
            const text = t(key);
            return text === key ? t("assistant.errors.failed") : text;
        },
        blocks() {
            return toBlocks(this.message.text);
        }
    },
    methods: { t }
};

export { assistantMessageLogic };
