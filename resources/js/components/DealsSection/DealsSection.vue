<template>
    <section v-if="cards.length" id="deals" class="deals" aria-labelledby="deals-title">
        <div class="ui-container">
            <div class="ui-section-head">
                <div class="ui-section-intro">
                    <p class="ui-eyebrow">{{ t("deals.eyebrow") }}</p>
                    <h2 id="deals-title" class="ui-title">{{ t("deals.title") }}</h2>
                </div>
                <div class="deals-controls">
                    <button type="button" class="ui-btn ui-btn--icon" :aria-label="t('deals.previous')" @click="scrollRail(-1)">
                        <Icon name="arrow-left" />
                    </button>
                    <button type="button" class="ui-btn ui-btn--icon" :aria-label="t('deals.next')" @click="scrollRail(1)">
                        <Icon name="arrow-right" />
                    </button>
                </div>
            </div>
            <ul ref="rail" class="ui-rail deals-rail">
                <li v-for="card in cards" :key="`deal__id${card.deal.id}`" class="ui-rail-item deal-item">
                    <router-link :to="menuRoute(card.restaurant)" class="deal">
                        <div class="deal-media">
                            <FoodImage class="deal-photo" :src="card.restaurant.img" :alt="card.restaurant.name" />
                            <span class="ui-badge ui-badge--deal deal-badge">{{ card.badge }}</span>
                        </div>
                        <div class="deal-head">
                            <h3 class="deal-name">{{ card.restaurant.name }}</h3>
                            <StarsBox v-if="card.restaurant.count" :average="card.restaurant.average" :count="card.restaurant.count" />
                            <span v-else class="ui-badge">{{ t("reviews.noRating") }}</span>
                        </div>
                        <p class="deal-target">{{ card.target }}</p>
                        <p v-if="card.conditions" class="deal-conditions">{{ card.conditions }}</p>
                        <p v-if="card.chip || card.deal.for_you" class="deal-chips">
                            <span v-if="card.deal.for_you" class="ui-badge ui-badge--brand">{{ t("deals.forYou") }}</span>
                            <span v-if="card.chip" class="ui-badge ui-badge--saffron">
                                <Icon name="clock" :size="14" />
                                {{ card.chip }}
                            </span>
                        </p>
                    </router-link>
                    <!-- outside the link (no button inside an <a>), placed over the photo -->
                    <SaveButton class="deal-save" kind="restaurant" :id="card.restaurant.id" :name="card.restaurant.name" />
                </li>
            </ul>
        </div>
    </section>
</template>

<script>
import { dealsSectionLogic } from "./DealsSection.logic.js";

export default dealsSectionLogic;
</script>

<style scoped src="./DealsSection.css"></style>
