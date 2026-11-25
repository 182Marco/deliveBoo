<template>
    <button
        v-if="canSave"
        type="button"
        :class="['save-btn', { 'save-btn--on': saved, 'save-btn--pop': pop }]"
        :aria-pressed="String(saved)"
        :aria-label="t(saved ? 'saved.remove' : 'saved.save', { name })"
        :title="t(saved ? 'saved.remove' : 'saved.save', { name })"
        @click.stop.prevent="toggle"
        @animationend="pop = false"
    >
        <Icon name="heart" :size="size" :filled="saved" />
    </button>
</template>

<script>
import { saveButtonLogic } from "./SaveButton.logic.js";

export default saveButtonLogic;
</script>

<style scoped src="./SaveButton.css"></style>
