<template>
    <div class="ui-container bag">
        <button type="button" class="bag-back" @click="$router.go(-1)">
            <Icon name="arrow-left" :size="18" />
            {{ t("cart.continue") }}
        </button>
        <div class="ui-section-intro bag-title">
            <p class="ui-eyebrow">{{ t("cart.eyebrow") }}</p>
            <h1 class="ui-title">{{ t("cart.title") }}</h1>
        </div>

        <p v-if="!cartReady && !count" class="ui-muted bag-loading" aria-busy="true">{{ t("cart.loading") }}</p>

        <div v-else-if="!count" class="ui-empty">
            <img class="ui-empty-mark" src="/images/foodsy-mark.svg" alt="" />
            <p class="ui-subtitle">{{ t("cart.emptyTitle") }}</p>
            <p class="ui-muted">{{ t("cart.emptyText") }}</p>
            <router-link :to="{ name: 'home', hash: '#explore' }" class="ui-btn ui-btn--primary bag-empty-cta">
                {{ t("cart.browse") }}
            </router-link>
        </div>

        <div v-else class="bag-layout">
            <section class="bag-list" :aria-label="t('cart.list')">
                <ul class="bag-lines">
                    <li v-for="line in lines" :key="line.line" class="bag-line">
                        <FoodImage class="bag-photo" :src="line.plate.img" :alt="line.plate.name" />
                        <div class="bag-info">
                            <h2 class="bag-name">{{ line.plate.name }}</h2>
                            <!-- what was left out and added (.claude/plans/PIANO_PERSONALIZZAZIONE.md) -->
                            <p v-if="labels(line).length" class="bag-options">{{ labels(line).join(" · ") }}</p>
                            <p class="bag-unit">{{ t("summary.each", { price: formatPrice(line.unitPrice) }) }}</p>
                            <button
                                v-if="canEdit(line)"
                                type="button"
                                class="ui-link bag-edit"
                                :aria-label="t('customize.editLine', { name: line.plate.name })"
                                @click="edit(line)"
                            >
                                {{ t("customize.edit") }}
                            </button>
                            <span v-if="line.plate.orderable === false" class="ui-badge ui-badge--tomato bag-unavailable">
                                {{ t("dish.unavailable") }}
                            </span>
                        </div>
                        <QuantityStepper
                            class="bag-stepper"
                            small
                            :count="line.quantity"
                            :item="line.plate.name"
                            @increment="setLineQuantity({ line: line.line, quantity: line.quantity + 1 })"
                            @decrement="setLineQuantity({ line: line.line, quantity: line.quantity - 1 })"
                        />
                        <span class="bag-line-total ui-price">
                            <span v-if="saved(line)" class="ui-price--was bag-was">
                                <span class="ui-sr-only">{{ t("promo.was", { price: `€${formatPrice(line.quantity * line.unitPrice)}` }) }}</span>
                                <span aria-hidden="true">€{{ formatPrice(line.quantity * line.unitPrice) }}</span>
                            </span>
                            €{{ formatPrice(saved(line) ? line.pricing.total : line.quantity * line.unitPrice) }}
                        </span>
                    </li>
                </ul>
                <button type="button" class="ui-btn ui-btn--danger ui-btn--sm bag-clear" @click="clearCart">
                    <Icon name="trash" :size="16" />
                    {{ t("cart.clear") }}
                </button>
            </section>

            <aside class="bag-total" aria-labelledby="total-title">
                <h2 id="total-title" class="ui-subtitle">{{ t("cart.totalTitle") }}</h2>
                <dl class="bag-rows">
                    <div class="bag-row">
                        <dt>{{ t("cart.dishes") }}</dt>
                        <dd class="bag-row-value">{{ count }}</dd>
                    </div>
                    <template v-if="pricing && pricing.discount > 0">
                        <div class="bag-row">
                            <dt>{{ t("summary.subtotal") }}</dt>
                            <dd class="bag-row-value ui-price">€{{ formatPrice(pricing.subtotal) }}</dd>
                        </div>
                        <div v-for="offer in pricing.applied" :key="`offer${offer.id}`" class="bag-row bag-row--saving">
                            <dt>{{ offer.label }}</dt>
                            <dd class="bag-row-value ui-price">−€{{ formatPrice(offer.amount) }}</dd>
                        </div>
                    </template>
                    <div class="bag-row bag-row--total">
                        <dt>{{ t("summary.total") }}</dt>
                        <dd class="bag-row-value bag-row-amount ui-price">€{{ formatPrice(payable) }}</dd>
                    </div>
                </dl>
                <p v-if="hint" class="ui-notice bag-hint" role="status">{{ hint }}</p>
                <!-- for everyone: at once, at the opening of a closed restaurant, or the time chosen here -->
                <DepartureBox v-if="restaurant?.slug" :slug="restaurant.slug" />
                <router-link
                    v-if="!hasUnavailable"
                    :to="{ name: 'payment' }"
                    class="ui-btn ui-btn--primary ui-btn--lg ui-btn--block"
                >
                    {{ t("cart.checkout") }}
                    <Icon name="arrow-right" />
                </router-link>
                <template v-else>
                    <button type="button" class="ui-btn ui-btn--primary ui-btn--lg ui-btn--block" disabled>
                        {{ t("cart.checkout") }}
                        <Icon name="arrow-right" />
                    </button>
                    <p class="ui-notice ui-notice--error bag-blocked">{{ t("cart.unavailableLines") }}</p>
                </template>
                <p class="bag-secure">
                    <Icon name="lock" :size="16" />
                    {{ t("cart.secure") }}
                </p>
            </aside>
        </div>
    </div>
</template>

<script>
import { cartLogic } from "./Cart.logic.js";

export default cartLogic;
</script>

<style scoped src="./Cart.css"></style>
