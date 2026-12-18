// partner area, account pages and backoffice (Blade): the same assistant button and full-screen chat as the site,
// with a small store of its own (the pages have no Vuex app). The layout renders <div id="assistant-root"> only while
// AGENT_ENABLED is on. Chats live in this page only.
import { createApp, h } from "vue";
import { createStore } from "vuex";
import { AssistantFab, AssistantShell } from "../components";
import { assistantMutations, assistantState, createAssistantActions } from "../assistantModule.js";

const mountAssistant = (root = document.getElementById("assistant-root")) => {
    if (!root) return null;
    const store = createStore({
        state: () => ({ ...assistantState(), assistantEnabled: true }),
        mutations: assistantMutations,
        actions: createAssistantActions()
    });
    // the components read the route of the site: here there is none
    const app = createApp({ render: () => [h(AssistantShell), h(AssistantFab)] });
    app.config.globalProperties.$route = { name: null, params: {} };
    app.use(store).mount(root);
    return app;
};

mountAssistant();

export { mountAssistant };
