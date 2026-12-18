<template>
    <div
        v-if="assistant.open"
        ref="shell"
        class="assistant-shell"
        role="dialog"
        aria-modal="true"
        aria-labelledby="assistant-title"
        @keydown.esc="close"
        @keydown.tab="trap"
    >
        <header class="assistant-head">
            <button
                type="button"
                class="ui-btn ui-btn--ghost ui-btn--icon assistant-head-toggle"
                :aria-label="assistant.sidebar ? t('assistant.hideSidebar') : t('assistant.showSidebar')"
                :aria-expanded="assistant.sidebar ? 'true' : 'false'"
                aria-controls="assistant-sidebar"
                @click="toggleAssistantSidebar()"
            >
                <Icon name="menu" :size="22" />
            </button>
            <h2 id="assistant-title" class="assistant-head-title">{{ t("assistant.title") }}</h2>
            <button
                type="button"
                class="ui-btn ui-btn--ghost assistant-head-trace"
                :aria-pressed="assistant.showTrace ? 'true' : 'false'"
                :aria-label="assistant.showTrace ? t('assistant.hideTrace') : t('assistant.showTrace')"
                @click="setAssistantTrace(!assistant.showTrace)"
            >
                <Icon name="eye" :size="18" />
                <span class="assistant-head-trace-text">{{ assistant.showTrace ? t("assistant.hideTrace") : t("assistant.showTrace") }}</span>
            </button>
            <button type="button" class="ui-btn ui-btn--outline assistant-head-new" @click="newChat">
                <Icon name="plus" :size="18" />
                <span class="assistant-head-new-text">{{ t("assistant.newChat") }}</span>
            </button>
            <button type="button" class="ui-btn ui-btn--ghost assistant-head-close" @click="close">
                {{ t("assistant.close") }}
            </button>
        </header>

        <div class="assistant-body">
            <aside
                id="assistant-sidebar"
                :class="['assistant-side', { 'assistant-side--open': assistant.sidebar }]"
                :aria-label="t('assistant.conversations')"
            >
                <p class="ui-eyebrow assistant-side-title">{{ t("assistant.conversations") }}</p>
                <ul class="assistant-side-list">
                    <li v-for="chat in chats" :key="chat.id" class="assistant-side-row">
                        <button
                            type="button"
                            :class="['assistant-side-item', { 'assistant-side-item--active': chat.id === assistant.activeId }]"
                            :aria-current="chat.id === assistant.activeId ? 'true' : null"
                            @click="select(chat.id)"
                        >
                            {{ chat.title || t("assistant.newChat") }}
                        </button>
                        <button
                            v-if="chat.messages.length || chat.serverId"
                            type="button"
                            class="ui-btn ui-btn--ghost ui-btn--icon assistant-side-delete"
                            :aria-label="t('assistant.delete')"
                            :disabled="assistant.busy && chat.id === assistant.activeId"
                            @click="deleteAssistantChat(chat.id)"
                        >
                            <Icon name="trash" :size="16" />
                        </button>
                    </li>
                </ul>
            </aside>
            <button
                v-if="assistant.sidebar"
                type="button"
                class="assistant-scrim"
                tabindex="-1"
                :aria-label="t('assistant.hideSidebar')"
                @click="toggleAssistantSidebar(false)"
            ></button>

            <section class="assistant-main">
                <div ref="thread" class="assistant-thread" tabindex="-1">
                    <div v-if="!messages.length" class="assistant-empty">
                        <span class="assistant-empty-mark" aria-hidden="true"><Icon name="sparkles" :size="28" /></span>
                        <h3 class="ui-subtitle">{{ t("assistant.empty") }}</h3>
                        <p class="assistant-empty-text">{{ t("assistant.emptyText") }}</p>
                        <ul class="assistant-chips">
                            <li v-for="key in suggestions" :key="key">
                                <button type="button" class="ui-chip assistant-chip" @click="ask(t(`assistant.suggestions.${key}`))">
                                    {{ t(`assistant.suggestions.${key}`) }}
                                </button>
                            </li>
                        </ul>
                    </div>
                    <div v-else class="assistant-messages" aria-live="polite" aria-relevant="additions">
                        <AssistantMessage v-for="message in messages" :key="message.id" :message="message" />
                    </div>
                </div>

                <form class="assistant-composer" @submit.prevent="submit">
                    <label class="ui-sr-only" for="assistant-input">{{ t("assistant.placeholder") }}</label>
                    <textarea
                        id="assistant-input"
                        ref="input"
                        v-model="draft"
                        class="ui-input assistant-input"
                        rows="1"
                        maxlength="2000"
                        :placeholder="t('assistant.placeholder')"
                        @keydown.enter.exact.prevent="submit"
                    ></textarea>
                    <button v-if="assistant.busy" type="button" class="ui-btn ui-btn--outline assistant-send" @click="stopAssistant">
                        {{ t("assistant.stop") }}
                    </button>
                    <button v-else type="submit" class="ui-btn ui-btn--primary assistant-send" :disabled="!draft.trim()">
                        <Icon name="send" :size="18" />
                        <span class="assistant-send-text">{{ t("assistant.send") }}</span>
                    </button>
                </form>
                <p class="assistant-note">{{ t("assistant.note") }}</p>
            </section>
        </div>
    </div>
</template>

<script>
import { assistantShellLogic } from "./AssistantShell.logic.js";

export default assistantShellLogic;
</script>

<style scoped src="./AssistantShell.css"></style>
