<template>
    <div
        v-if="reorderAsk"
        :class="['ui-modal-backdrop', { 'ui-modal-backdrop--leaving': leaving }]"
        @click.self="cancel"
        @keydown.esc="cancel"
    >
        <section
            ref="dialog"
            :class="['ui-modal', 'reorder', { 'ui-modal--leaving': leaving }]"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="reorder-title"
            aria-describedby="reorder-text"
        >
            <span class="reorder-icon"><Icon name="bag" :size="26" /></span>
            <h2 id="reorder-title" class="ui-subtitle">{{ t("reorder.title") }}</h2>
            <p id="reorder-text" class="reorder-text">{{ text }}</p>
            <div class="ui-modal-actions">
                <button
                    ref="primary"
                    type="button"
                    class="ui-btn ui-btn--primary ui-btn--block"
                    :disabled="working"
                    :aria-busy="working"
                    @click="confirm"
                >
                    {{ t("reorder.confirm") }}
                </button>
                <button type="button" class="ui-btn ui-btn--outline ui-btn--block" :disabled="working" @click="cancel">
                    {{ t("reorder.cancel") }}
                </button>
            </div>
        </section>
    </div>
</template>

<script>
import { reorderConfirmLogic } from "./ReorderConfirm.logic.js";

export default reorderConfirmLogic;
</script>

<style scoped src="./ReorderConfirm.css"></style>
