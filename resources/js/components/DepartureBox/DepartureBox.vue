<template>
    <div class="dep-box">
        <div class="dep-line">
            <span class="dep-icon"><Icon name="clock" :size="18" /></span>
            <div class="dep-body">
                <p class="dep-label">{{ t("departure.label") }}</p>
                <p v-if="loading" class="dep-text dep-text--muted" aria-busy="true">{{ t("departure.loading") }}</p>
                <p v-else-if="failed" class="dep-text dep-text--muted">{{ t("departure.loadError") }}</p>
                <p v-else class="dep-text" role="status">
                    <span v-if="plan.kind === 'opening'" class="ui-badge ui-badge--saffron dep-closed">{{ t("menu.closed") }}</span>
                    {{ text }}
                </p>
            </div>
        </div>
        <button v-if="failed" type="button" class="ui-btn ui-btn--outline ui-btn--sm dep-action" @click="load">
            {{ t("departure.retry") }}
        </button>
        <button
            v-else-if="!readonly && info"
            type="button"
            class="ui-btn ui-btn--outline ui-btn--sm dep-action"
            aria-haspopup="dialog"
            @click="picking = true"
        >
            <Icon name="clock" :size="16" />
            {{ plan.kind === "scheduled" ? t("departure.change") : t("departure.schedule") }}
        </button>

        <DepartureModal
            v-if="picking"
            :days="info.days"
            :opening="info"
            :value="plan.kind === 'scheduled' ? plan.at : null"
            @choose="choose"
            @close="picking = false"
        />
    </div>
</template>

<script>
import { departureBoxLogic } from "./DepartureBox.logic.js";

export default departureBoxLogic;
</script>

<style scoped src="./DepartureBox.css"></style>
