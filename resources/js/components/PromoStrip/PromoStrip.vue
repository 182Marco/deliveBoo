<template>
    <!-- the promotions of the restaurant page: what they give, to whom, when; a locked one asks to log in -->
    <section v-if="promotions.length" class="promos" aria-labelledby="promos-title">
        <div class="ui-container">
            <h2 id="promos-title" class="ui-eyebrow">{{ t("promo.title") }}</h2>
            <ul class="promos-list">
                <li v-for="promotion in promotions" :key="`promo${promotion.id}`" class="promo">
                    <span class="ui-badge ui-badge--deal promo-badge">{{ promotion.label }}</span>
                    <span class="promo-text">
                        <span class="promo-summary">{{ promotion.summary }}</span>
                        <span v-if="!promotion.valid_now" class="ui-badge ui-badge--saffron">
                            {{ t("promo.later", { when: whenOf(promotion) }) }}
                        </span>
                    </span>
                    <a v-if="promotion.locked" class="ui-btn ui-btn--outline ui-btn--sm promo-unlock" :href="loginHref">
                        <Icon name="lock" :size="16" />
                        {{ t("promo.unlock") }}
                    </a>
                </li>
            </ul>
        </div>
    </section>
</template>

<script>
import { promoStripLogic } from "./PromoStrip.logic.js";

export default promoStripLogic;
</script>

<style scoped src="./PromoStrip.css"></style>
