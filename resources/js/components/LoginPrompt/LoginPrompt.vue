<template>
    <div
        v-if="loginPrompt"
        :class="['ui-modal-backdrop', 'ui-modal-backdrop--sheet', { 'ui-modal-backdrop--leaving': leaving }]"
        @click.self="close"
        @keydown.esc="close"
        @keydown.tab="trap"
    >
        <section
            ref="dialog"
            :class="['ui-modal', 'ui-modal--sheet', 'prompt-modal', { 'ui-modal--sheet-leaving': leaving }]"
            role="dialog"
            aria-modal="true"
            aria-labelledby="prompt-title"
            aria-describedby="prompt-text"
        >
            <div class="prompt-head">
                <p class="ui-eyebrow">{{ t("saved.eyebrow") }}</p>
                <button
                    type="button"
                    class="ui-btn ui-btn--ghost ui-btn--icon prompt-close"
                    :aria-label="t('saved.close')"
                    @click="close"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>
            <span class="prompt-mark" aria-hidden="true"><Icon name="heart" :size="28" filled /></span>
            <h2 id="prompt-title" class="ui-subtitle prompt-title">{{ title }}</h2>
            <p id="prompt-text" class="prompt-text">{{ t("saved.promptText") }}</p>

            <div class="ui-modal-actions">
                <a ref="login" :href="loginHref" class="ui-btn ui-btn--primary ui-btn--block">
                    <Icon name="user" :size="18" />
                    {{ t("header.login") }}
                </a>
                <DemoHint :back="back" />
            </div>
        </section>
    </div>
</template>

<script>
import { loginPromptLogic } from "./LoginPrompt.logic.js";

export default loginPromptLogic;
</script>

<style scoped src="./LoginPrompt.css"></style>
