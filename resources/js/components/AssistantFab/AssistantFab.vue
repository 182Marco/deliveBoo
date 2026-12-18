<template>
    <button
        v-if="visible"
        type="button"
        :class="['assistant-fab', { 'assistant-fab--open': open, 'assistant-fab--lifted': lifted }]"
        :aria-label="open ? t('assistant.close') : t('assistant.open')"
        :aria-expanded="open ? 'true' : 'false'"
        @click="toggle"
    >
        <img v-if="open" class="assistant-fab-mark" src="/images/foodsy-mark.svg" alt="" width="32" height="32" />
        <Icon v-else name="sparkles" :size="26" />
    </button>
</template>

<script>
import { assistantFabLogic } from "./AssistantFab.logic.js";

export default assistantFabLogic;
</script>

<style scoped src="./AssistantFab.css"></style>
