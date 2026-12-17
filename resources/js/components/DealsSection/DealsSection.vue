<template>
    <!-- hidden when there is nothing on offer (GET /api/deals) -->
    <section v-if="deals.length" id="deals" class="deals" aria-labelledby="deals-title">
        <div class="ui-container">
            <div class="ui-section-head">
                <div class="ui-section-intro">
                    <p class="ui-eyebrow">{{ t("deals.eyebrow") }}</p>
                    <h2 id="deals-title" class="ui-title">{{ t("deals.title") }}</h2>
                </div>
            </div>
            <ul class="ui-rail deals-rail">
                <li v-for="item in deals" :key="`deal${item.deal.id}`" class="ui-rail-item deals-item">
                    <router-link :to="menuRoute(item.restaurant)" class="deal">
                        <div class="deal-media">
                            <FoodImage class="deal-photo" :src="item.restaurant.img" :alt="item.restaurant.name" />
                            <span class="ui-badge ui-badge--deal deal-badge">{{ item.deal.label }}</span>
                            <span v-if="item.deal.for_you" class="ui-badge ui-badge--light deal-chip">{{ t("deals.forYou") }}</span>
                        </div>
                        <h3 class="deal-name">{{ item.restaurant.name }}</h3>
                        <p class="deal-meta">
                            <span class="deal-city">
                                <Icon name="pin" :size="16" />
                                {{ item.restaurant.city }}
                            </span>
                            <StarsBox :average="item.restaurant.rating_avg" :count="item.restaurant.rating_count" />
                        </p>
                        <p class="deal-summary">{{ item.deal.summary }}</p>
                        <p v-if="!item.deal.valid_now" class="deal-later">
                            <span class="ui-badge ui-badge--saffron">{{ t("deals.later", { when: whenOf(item.deal) }) }}</span>
                        </p>
                    </router-link>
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
