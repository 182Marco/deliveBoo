<template>
    <div
        :class="['ui-modal-backdrop', 'ui-modal-backdrop--sheet', { 'ui-modal-backdrop--leaving': leaving }]"
        @click.self="close"
        @keydown.esc="close"
        @keydown.tab="trap"
    >
        <section
            ref="dialog"
            :class="['ui-modal', 'ui-modal--sheet', 'dep-modal', { 'ui-modal--sheet-leaving': leaving }]"
            role="dialog"
            aria-modal="true"
            aria-labelledby="dep-modal-title"
            aria-describedby="dep-modal-lead"
        >
            <p class="ui-eyebrow">{{ t("departure.label") }}</p>
            <h2 id="dep-modal-title" class="ui-subtitle dep-modal-title">{{ t("departure.modalTitle") }}</h2>
            <p id="dep-modal-lead" class="dep-modal-lead">{{ t("departure.modalLead") }}</p>

            <button
                ref="first"
                type="button"
                :class="['ui-chip', 'dep-asap', { 'ui-chip--active': !chosen }]"
                :aria-pressed="!chosen"
                @click="chosen = null"
            >
                <Icon name="clock" :size="18" />
                {{ asapLabel }}
            </button>

            <p id="dep-days-label" class="ui-label dep-group-label">{{ t("departure.days") }}</p>
            <div class="dep-days" role="group" aria-labelledby="dep-days-label">
                <button
                    v-for="day in days"
                    :key="day.date"
                    type="button"
                    :class="['ui-chip', 'dep-day', { 'ui-chip--active': day.date === date }]"
                    :aria-pressed="day.date === date"
                    :disabled="!day.slots.length"
                    @click="date = day.date"
                >
                    <span class="dep-day-name">{{ dayName(day.date) }}</span>
                    <span v-if="!day.slots.length" class="dep-day-closed">{{ t("menu.closed") }}</span>
                </button>
            </div>

            <p id="dep-times-label" class="ui-label dep-group-label">{{ t("departure.times") }}</p>
            <div v-if="slots.length" class="dep-times" role="group" aria-labelledby="dep-times-label">
                <button
                    v-for="slot in slots"
                    :key="slot.at"
                    type="button"
                    :class="['ui-chip', 'dep-time', { 'ui-chip--active': slot.at === chosen }]"
                    :aria-pressed="slot.at === chosen"
                    @click="chosen = slot.at"
                >
                    {{ slot.time }}
                </button>
            </div>
            <p v-else class="ui-muted dep-none">{{ t("departure.noTimes") }}</p>

            <div class="ui-modal-actions">
                <button type="button" class="ui-btn ui-btn--primary ui-btn--block" @click="confirm">
                    {{ t("departure.confirm") }}
                </button>
                <button type="button" class="ui-btn ui-btn--outline ui-btn--block" @click="close">
                    {{ t("departure.cancel") }}
                </button>
            </div>
        </section>
    </div>
</template>

<script>
import { departureModalLogic } from "./DepartureModal.logic.js";

export default departureModalLogic;
</script>

<style scoped src="./DepartureModal.css"></style>
