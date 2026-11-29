<template>
    <div
        v-if="customizing"
        :class="['ui-modal-backdrop', 'ui-modal-backdrop--sheet', { 'ui-modal-backdrop--leaving': leaving }]"
        @click.self="close"
        @keydown.esc="close"
        @keydown.tab="trap"
    >
        <section
            ref="dialog"
            :class="['ui-modal', 'ui-modal--sheet', 'custom-modal', { 'ui-modal--sheet-leaving': leaving }]"
            role="dialog"
            aria-modal="true"
            aria-labelledby="custom-title"
        >
            <div class="custom-head">
                <p class="ui-eyebrow">{{ editing ? t("customize.editEyebrow") : t("customize.eyebrow") }}</p>
                <button
                    ref="closer"
                    type="button"
                    class="ui-btn ui-btn--ghost ui-btn--icon custom-close"
                    :aria-label="t('customize.close')"
                    @click="close"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>

            <FoodImage class="custom-photo" :src="plate.img" :alt="plate.name" />
            <div class="custom-title-row">
                <h2 id="custom-title" class="ui-subtitle custom-name">{{ plate.name }}</h2>
                <span class="custom-base ui-price">€{{ basePrice }}</span>
            </div>
            <p v-if="plate.description" class="custom-description">{{ plate.description }}</p>

            <!-- already MAX_VARIANTS versions of this dish in the bag: no new one in this order -->
            <template v-if="atLimit">
                <div class="ui-notice ui-notice--info custom-limit" role="status">
                    <p>
                        <strong class="custom-limit-title">{{ t("customize.limitTitle") }}</strong>
                        {{ t("customize.limitText", { max: maxVariants }) }}
                    </p>
                </div>
                <div class="ui-modal-actions custom-limit-actions">
                    <router-link :to="{ name: 'cart' }" class="ui-btn ui-btn--primary ui-btn--block">
                        <Icon name="bag" :size="18" />
                        {{ t("customize.viewBag") }}
                    </router-link>
                    <button type="button" class="ui-btn ui-btn--outline ui-btn--block" @click="close">{{ t("customize.close") }}</button>
                </div>
            </template>

            <template v-else>
                <fieldset v-if="removable.length" class="custom-group">
                    <legend class="custom-legend">{{ t("customize.remove") }}</legend>
                    <p class="ui-hint custom-hint">{{ t("customize.removeHint") }}</p>
                    <ul class="custom-list">
                        <li v-for="ingredient in removable" :key="ingredient.id" class="custom-row">
                            <label class="ui-check custom-check">
                                <input
                                    type="checkbox"
                                    class="ui-check-input"
                                    :checked="isRemoved(ingredient.id)"
                                    @change="toggleRemove(ingredient.id)"
                                />
                                {{ t("customize.without", { name: ingredient.name }) }}
                            </label>
                            <span class="custom-free">{{ t("customize.free") }}</span>
                        </li>
                    </ul>
                </fieldset>

                <fieldset v-if="extras.length" class="custom-group">
                    <legend class="custom-legend">{{ t("customize.add") }}</legend>
                    <p class="ui-hint custom-hint">{{ t("customize.addHint") }}</p>
                    <ul class="custom-list">
                        <li v-for="extra in extras" :key="extra.id" class="custom-row">
                            <div class="custom-extra">
                                <span class="custom-extra-name">{{ extra.name }}</span>
                                <span class="custom-extra-price ui-price">{{ t("customize.extraPrice", { price: formatPrice(extra.price) }) }}</span>
                                <span v-if="extra.allergens?.length" class="custom-allergens">
                                    {{ t("customize.contains", { allergens: extra.allergens.join(", ") }) }}
                                </span>
                            </div>
                            <QuantityStepper
                                small
                                light
                                :min="0"
                                :max="extra.max"
                                :count="extraQuantity(extra.id)"
                                :item="extra.name"
                                @increment="changeExtra(extra, 1)"
                                @decrement="changeExtra(extra, -1)"
                            />
                        </li>
                    </ul>
                </fieldset>

                <div class="custom-foot">
                    <QuantityStepper
                        small
                        light
                        :min="1"
                        :max="maxQuantity"
                        :count="quantity"
                        :item="plate.name"
                        @increment="quantity++"
                        @decrement="quantity--"
                    />
                    <button
                        type="button"
                        class="ui-btn ui-btn--primary custom-submit"
                        :disabled="working"
                        :aria-busy="working"
                        @click="submit"
                    >
                        <span>{{ editing ? t("customize.update") : t("customize.addToBag") }}</span>
                        <span class="ui-price">€{{ totalPrice }}</span>
                    </button>
                </div>
            </template>
        </section>
    </div>
</template>

<script>
import { plateCustomizerLogic } from "./PlateCustomizer.logic.js";

export default plateCustomizerLogic;
</script>

<style scoped src="./PlateCustomizer.css"></style>
