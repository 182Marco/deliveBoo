<template>
    <aside class="summary" aria-labelledby="summary-title">
        <div class="summary-head">
            <h2 id="summary-title" class="summary-title">{{ t("summary.title") }}</h2>
            <span v-if="count" class="ui-badge">
                {{ t("summary.items", { count }) }}
            </span>
        </div>

        <div v-if="!lines.length" class="summary-empty">
            <span class="summary-empty-icon"><Icon name="bag" :size="26" /></span>
            <p class="summary-empty-title">{{ t("summary.emptyTitle") }}</p>
            <p class="ui-muted">{{ t("summary.emptyText") }}</p>
        </div>

        <ul v-else class="summary-lines">
            <li v-for="line in lines" :key="line.line" class="summary-line">
                <p class="summary-name">{{ line.plate.name }}</p>
                <span class="summary-line-total ui-price">
                    <span v-if="saved(line)" class="ui-price--was summary-was">
                        <span class="ui-sr-only">{{ t("promo.was", { price: `€${formatPrice(line.quantity * line.unitPrice)}` }) }}</span>
                        <span aria-hidden="true">€{{ formatPrice(line.quantity * line.unitPrice) }}</span>
                    </span>
                    €{{ formatPrice(saved(line) ? line.pricing.total : line.quantity * line.unitPrice) }}
                </span>
                <span v-if="labels(line).length" class="summary-options">{{ labels(line).join(" · ") }}</span>
                <span class="summary-unit">{{ t("summary.each", { price: formatPrice(line.unitPrice) }) }}</span>
                <span v-if="readonly" class="summary-qty">× {{ line.quantity }}</span>
                <QuantityStepper
                    v-else
                    class="summary-stepper"
                    small
                    :count="line.quantity"
                    :item="line.plate.name"
                    @increment="setLineQuantity({ line: line.line, quantity: line.quantity + 1 })"
                    @decrement="setLineQuantity({ line: line.line, quantity: line.quantity - 1 })"
                />
            </li>
        </ul>

        <!-- the promotions the server applied, then the total it asks to be paid (never computed here) -->
        <dl v-if="pricing && pricing.discount > 0" class="summary-offers">
            <div class="summary-offer">
                <dt>{{ t("summary.subtotal") }}</dt>
                <dd class="ui-price">€{{ formatPrice(pricing.subtotal) }}</dd>
            </div>
            <div v-for="offer in pricing.applied" :key="`offer${offer.id}`" class="summary-offer summary-offer--saving">
                <dt>{{ offer.label }}</dt>
                <dd class="ui-price">−€{{ formatPrice(offer.amount) }}</dd>
            </div>
        </dl>

        <div class="summary-total">
            <span class="summary-total-label">{{ t("summary.total") }}</span>
            <span class="summary-amount ui-price">€{{ amount }}</span>
        </div>
        <p v-if="pricing && pricing.discount > 0" class="summary-saved">{{ t("summary.saved", { amount: `€${formatPrice(pricing.discount)}` }) }}</p>
        <p v-if="hint" class="ui-notice summary-hint" role="status">{{ hint }}</p>

        <router-link
            v-if="ctaRoute && lines.length"
            :to="{ name: ctaRoute }"
            class="ui-btn ui-btn--primary ui-btn--lg ui-btn--block"
        >
            {{ ctaLabel || t("summary.review") }}
            <Icon name="arrow-right" />
        </router-link>
        <slot />
    </aside>
</template>

<script>
import { orderSummaryLogic } from "./OrderSummary.logic.js";

export default orderSummaryLogic;
</script>

<style scoped src="./OrderSummary.css"></style>
