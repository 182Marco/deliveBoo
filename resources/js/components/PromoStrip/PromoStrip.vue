<template>
    <section v-if="items.length" class="ui-container promos" aria-labelledby="promos-title">
        <h2 id="promos-title" class="promos-title">{{ t("deals.stripTitle") }}</h2>
        <ul class="ui-rail promos-rail">
            <li
                v-for="item in items"
                :key="`promo__id${item.promotion.id}`"
                :class="['ui-rail-item', 'promo', { 'promo--off': item.promotion.locked || !item.promotion.applies }]"
            >
                <p class="promo-top">
                    <span class="ui-badge ui-badge--deal">{{ item.badge }}</span>
                    <span v-if="item.promotion.for_you" class="ui-badge ui-badge--brand">{{ t("deals.forYou") }}</span>
                </p>
                <p class="promo-target">{{ item.target }}</p>
                <p v-if="item.details" class="promo-details">{{ item.details }}</p>
                <button v-if="item.promotion.locked && !user" type="button" class="ui-link promo-unlock" @click="unlock">
                    <Icon name="lock" :size="16" />
                    {{ t("deals.locked") }}
                </button>
                <p v-else-if="item.promotion.locked" class="promo-note">
                    <Icon name="lock" :size="16" />
                    {{ t("deals.reserved") }}
                </p>
                <p v-else-if="!item.promotion.applies" class="promo-note">
                    <Icon name="clock" :size="16" />
                    {{ t("deals.notNow") }}
                </p>
            </li>
        </ul>
    </section>
</template>

<script>
import { promoStripLogic } from "./PromoStrip.logic.js";

export default promoStripLogic;
</script>

<style scoped src="./PromoStrip.css"></style>
