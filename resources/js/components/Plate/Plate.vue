<template>
    <article class="dish">
        <div class="dish-media">
            <FoodImage class="dish-photo" :src="plate.img" :alt="plate.name" />
            <span v-if="!orderable" class="dish-flag">{{ unavailableLabel }}</span>
            <span v-else-if="promoBadge" class="ui-badge ui-badge--deal dish-flag dish-flag--deal">{{ promoBadge }}</span>
            <SaveButton class="dish-save" kind="plate" :id="plate.id" :name="plate.name" />
            <!-- customisation, top right (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the pencil for a new version stays on top,
                 the versions in the bag come down below it, each with its pencil (change it) and a white stepper -->
            <div v-if="customizable || variants.length" class="dish-custom" :class="{ 'dish-custom--compact': compact }">
                <button
                    v-if="customizable && orderable"
                    type="button"
                    class="dish-edit"
                    :class="{ 'dish-edit--compact': compact }"
                    :aria-label="t('customize.open', { name: plate.name })"
                    :title="t('customize.customise')"
                    @click="customize"
                >
                    <Icon name="edit" :size="compact ? 16 : 18" />
                </button>
                <div v-for="variant in variants" :key="variant.line" class="dish-row">
                    <button
                        v-if="orderable"
                        type="button"
                        class="dish-edit dish-edit--compact"
                        :aria-label="t('customize.editVariant', { name: plate.name, options: variant.label })"
                        :title="variant.label"
                        @click="editVariant(variant)"
                    >
                        <Icon name="edit" :size="16" />
                    </button>
                    <QuantityStepper
                        small
                        light
                        fit
                        :count="variant.quantity"
                        :item="`${plate.name} · ${variant.label}`"
                        @increment="changeVariant(variant, 1)"
                        @decrement="changeVariant(variant, -1)"
                    />
                </div>
            </div>
            <!-- the dish as on the menu, bottom right: + adds it at once (no dialog) and becomes its green stepper there -->
            <div class="dish-action" :class="{ 'dish-action--compact': compact }">
                <QuantityStepper
                    v-if="portionsInCart"
                    :small="compact"
                    :fit="compact"
                    :count="portionsInCart"
                    :item="plate.name"
                    @increment="addToCart"
                    @decrement="removeOne"
                />
                <button
                    v-else-if="orderable"
                    type="button"
                    class="dish-add"
                    :class="{ 'dish-add--compact': compact }"
                    :aria-label="t('dish.add', { name: plate.name })"
                    @click="addToCart"
                >
                    <Icon name="plus" :size="compact ? 18 : 22" />
                </button>
            </div>
        </div>
        <div class="dish-body">
            <div class="dish-head">
                <h3 class="dish-name">{{ plate.name }}</h3>
                <!-- the menu price with the offer comes from the API (PromotionEngine), never from here -->
                <span v-if="promo" class="dish-prices">
                    <span class="ui-sr-only">{{ t("deals.wasNow", { was: `€${price}`, now: `€${promoPrice}` }) }}</span>
                    <s class="ui-price ui-price--was" aria-hidden="true">€{{ price }}</s>
                    <span class="dish-price ui-price" aria-hidden="true">€{{ promoPrice }}</span>
                </span>
                <span v-else class="dish-price ui-price">€{{ price }}</span>
            </div>
            <p v-if="promo?.conditional" class="dish-conditional">{{ t("deals.conditional") }}</p>
            <p class="dish-description">{{ plate.description }}</p>
            <p class="dish-ingredients">
                <span class="ui-sr-only">{{ t("dish.ingredients") }}</span>
                {{ plate.ingredients }}
            </p>
        </div>
    </article>
</template>

<script>
import { plateLogic } from "./Plate.logic.js";

export default plateLogic;
</script>

<style scoped src="./Plate.css"></style>
