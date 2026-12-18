<template>
    <section class="ui-card assistant-prop" :aria-label="t('assistant.proposal.title')">
        <p class="ui-eyebrow">{{ t("assistant.proposal.title") }}</p>
        <h4 class="assistant-prop-name">{{ proposal.restaurant.name }}</h4>
        <ul class="assistant-prop-lines">
            <li v-for="line in proposal.lines" :key="line.plate_id" class="assistant-prop-line">
                <span class="assistant-prop-qty ui-price">{{ line.quantity }}×</span>
                <span class="assistant-prop-dish">
                    {{ line.name }}
                    <span v-if="line.contains.length" class="assistant-prop-declared">{{ t("assistant.proposal.contains", { list: line.contains.join(", ") }) }}</span>
                </span>
                <span class="assistant-prop-price ui-price">€{{ money(line.line_total) }}</span>
            </li>
        </ul>
        <p class="assistant-prop-total">
            <span>{{ t("assistant.proposal.subtotal") }}</span>
            <span class="ui-price">€{{ money(proposal.estimated_total) }}</span>
        </p>
        <p class="assistant-prop-note">{{ t("assistant.proposal.indicative") }}</p>
        <ul v-if="notes.length" class="assistant-prop-notes">
            <li v-for="note in notes" :key="note" class="ui-badge ui-badge--saffron assistant-prop-warning">{{ note }}</li>
        </ul>
        <p v-if="failed" class="ui-notice ui-notice--error" role="alert">{{ t("assistant.proposal.failed") }}</p>
        <div class="assistant-prop-actions">
            <button type="button" class="ui-btn ui-btn--primary" :disabled="working" :aria-busy="working" @click="goBag">
                <Icon name="bag" :size="18" />
                {{ t("assistant.proposal.goBag") }}
            </button>
            <a :href="url" class="ui-btn ui-btn--outline" @click.prevent="viewRestaurant">{{ t("assistant.proposal.viewRestaurant") }}</a>
        </div>
    </section>
</template>

<script>
import { assistantProposalLogic } from "./AssistantProposal.logic.js";

export default assistantProposalLogic;
</script>

<style scoped src="./AssistantProposal.css"></style>
