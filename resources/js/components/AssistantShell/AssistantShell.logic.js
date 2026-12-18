import { mapActions, mapMutations, mapState } from "vuex";
import { AssistantMessage } from "../AssistantMessage";
import { Icon } from "../Icon";
import { FOCUSABLE, t, trapTarget } from "../../utils";

// full-screen chat over the page (.claude/plans/PIANO_ASSISTENTE_AI.md, G.1). The page underneath stays mounted (same state, same scroll)
// and becomes inert; the browser Back button closes the chat; Esc closes it; focus goes back to the round button.
const SUGGESTIONS = ["one", "two", "three"];

const assistantShellLogic = {
    name: "AssistantShell",
    components: { AssistantMessage, Icon },
    data: () => ({ draft: "", suggestions: SUGGESTIONS, opener: null, inerted: [] }),
    computed: {
        ...mapState(["assistant"]),
        chats() {
            return this.assistant.chats;
        },
        messages() {
            return this.chats.find(chat => chat.id === this.assistant.activeId)?.messages ?? [];
        },
        // the restaurant page the person is looking at is only a hint for the answer
        context() {
            const slug = this.$route?.name === "restMenu" ? this.$route.params.slug : null;
            return slug ? { restaurant_slug: slug } : {};
        }
    },
    watch: {
        "assistant.open": {
            async handler(open) {
                if (open) await this.onOpen();
                else this.onClose();
            }
        },
        // a new piece of the answer keeps the end of the conversation in view
        "assistant.chats": {
            deep: true,
            async handler() {
                await this.$nextTick();
                const thread = this.$refs.thread;
                if (thread) thread.scrollTop = thread.scrollHeight;
            }
        }
    },
    mounted() {
        window.addEventListener("popstate", this.onPop);
    },
    beforeUnmount() {
        window.removeEventListener("popstate", this.onPop);
        this.release();
    },
    methods: {
        ...mapActions(["askAssistant", "stopAssistant", "loadAssistantChats", "openAssistantChat", "deleteAssistantChat"]),
        ...mapMutations(["closeAssistant", "newAssistantChat", "setAssistantTrace", "toggleAssistantSidebar"]),
        t,
        async onOpen() {
            this.opener = document.activeElement;
            if (!this.assistant.activeId) this.newAssistantChat();
            this.loadAssistantChats();
            // wide screens start with the conversations visible
            if (window.matchMedia?.("(min-width: 900px)").matches) this.toggleAssistantSidebar(true);
            history.pushState({ ...(history.state ?? {}), assistant: true }, "");
            document.documentElement.classList.add("assistant-lock");
            // the chat exists in the page only after the next render
            await this.$nextTick();
            this.lock();
            this.$refs.input?.focus();
        },
        onClose() {
            this.release();
            // the entry we pushed is taken away unless Back already did
            if (history.state?.assistant) history.back();
            this.opener?.focus?.();
            this.opener = null;
        },
        // everything behind the chat is out of reach of keyboard and screen readers
        lock() {
            // walking up from the chat to <body>, every sibling on the way (except the round button) is put out of reach
            const out = [];
            for (let node = this.$refs.shell; node && node !== document.body; node = node.parentElement) {
                for (const sibling of node.parentElement?.children ?? []) {
                    if (sibling === node || sibling.classList.contains("assistant-fab") || ["SCRIPT", "STYLE", "LINK"].includes(sibling.tagName)) continue;
                    if (!sibling.hasAttribute("inert")) out.push(sibling);
                }
            }
            this.inerted = out;
            out.forEach(element => element.setAttribute("inert", ""));
        },
        release() {
            this.inerted.forEach(element => element.removeAttribute("inert"));
            this.inerted = [];
            document.documentElement.classList.remove("assistant-lock");
        },
        onPop() {
            if (this.assistant.open) this.closeAssistant();
        },
        close() {
            this.closeAssistant();
        },
        newChat() {
            this.newAssistantChat();
            this.toggleAssistantSidebar(false);
            this.$refs.input?.focus();
        },
        select(id) {
            this.openAssistantChat(id);
            if (!window.matchMedia?.("(min-width: 900px)").matches) this.toggleAssistantSidebar(false);
        },
        submit() {
            this.ask(this.draft);
        },
        async ask(text) {
            const message = String(text ?? "").trim();
            if (!message || this.assistant.busy) return;
            this.draft = "";
            await this.askAssistant({ message, context: this.context });
        },
        // Tab never leaves the chat
        trap(event) {
            const elements = [...this.$refs.shell.querySelectorAll(FOCUSABLE)];
            const target = trapTarget(elements, document.activeElement, event.shiftKey);
            if (!target) return;
            event.preventDefault();
            target.focus();
        }
    }
};

export { assistantShellLogic };
