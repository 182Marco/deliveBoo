<template>
    <section class="ui-card assistant-find" :aria-label="t('assistant.findings.title')">
        <p class="ui-eyebrow">{{ t("assistant.findings.title") }}</p>
        <p class="assistant-find-meta">
            {{ t("assistant.findings.scanned", { count: findings.scanned }) }}
            <span v-if="findings.truncated" class="ui-badge ui-badge--saffron">{{ t("assistant.findings.truncated") }}</span>
        </p>
        <p v-if="!findings.findings.length" class="assistant-find-none">{{ t("assistant.findings.none") }}</p>
        <ul v-else class="assistant-find-list">
            <li v-for="item in findings.findings" :key="item.review_id" class="assistant-find-item">
                <p class="assistant-find-head">
                    <span class="ui-badge ui-badge--tomato">{{ t(`assistant.findings.${item.category}`) }}</span>
                    <span class="assistant-find-severity">{{ t(`assistant.findings.${item.severity}`) }}</span>
                    <span v-if="item.hidden" class="ui-badge">{{ t("assistant.findings.hidden") }}</span>
                </p>
                <p class="assistant-find-where">{{ item.restaurant_name }} · {{ item.rating }}/5</p>
                <p class="assistant-find-excerpt">{{ item.excerpt }}</p>
                <p class="assistant-find-reason">{{ item.reason }}</p>
            </li>
        </ul>
        <a v-if="findings.link" :href="findings.link" class="ui-btn ui-btn--primary assistant-find-open">{{ t("assistant.findings.open") }}</a>
    </section>
</template>

<script>
import { assistantFindingsLogic } from "./AssistantFindings.logic.js";

export default assistantFindingsLogic;
</script>

<style scoped src="./AssistantFindings.css"></style>
