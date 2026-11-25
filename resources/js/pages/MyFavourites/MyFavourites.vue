<template>
    <section class="ui-container saved" aria-labelledby="saved-title">
        <div class="ui-section-intro saved-title">
            <p class="ui-eyebrow">{{ t("saved.eyebrow") }}</p>
            <h1 id="saved-title" class="ui-title">{{ t("saved.title") }}</h1>
            <p class="ui-lead">{{ t("saved.lead") }}</p>
        </div>

        <!-- loading: cards of the same shape, so the page does not jump when the list arrives -->
        <div v-if="status === 'loading'" class="saved-grid" role="status">
            <span class="ui-sr-only">{{ t("saved.loading") }}</span>
            <div v-for="n in 3" :key="`skeleton_${n}`" class="saved-skeleton" aria-hidden="true">
                <span class="saved-bone saved-bone--photo"></span>
                <span class="saved-bone saved-bone--title"></span>
                <span class="saved-bone saved-bone--text"></span>
            </div>
        </div>

        <div v-else-if="status === 'guest'" class="ui-empty">
            <span class="saved-mark" aria-hidden="true"><Icon name="heart" :size="28" filled /></span>
            <h2 class="ui-subtitle">{{ t("saved.guestTitle") }}</h2>
            <p class="ui-muted">{{ t("saved.guestText") }}</p>
            <div class="saved-login">
                <a :href="loginHref" class="ui-btn ui-btn--primary ui-btn--block">{{ t("header.login") }}</a>
                <DemoHint :back="back" />
            </div>
        </div>

        <div v-else-if="status === 'error'" class="ui-notice ui-notice--error saved-error" role="alert">
            <span class="saved-error-text">{{ t("saved.error") }}</span>
            <button type="button" class="ui-btn ui-btn--outline ui-btn--sm" @click="load">{{ t("saved.retry") }}</button>
        </div>

        <div v-else-if="empty" class="ui-empty">
            <span class="saved-mark" aria-hidden="true"><Icon name="heart" :size="28" /></span>
            <h2 class="ui-subtitle">{{ t("saved.emptyTitle") }}</h2>
            <p class="ui-muted">{{ t("saved.emptyText") }}</p>
            <router-link :to="{ name: 'home', hash: '#explore' }" class="ui-btn ui-btn--primary saved-cta">
                {{ t("saved.browse") }}
            </router-link>
        </div>

        <template v-else>
            <section class="saved-section" aria-labelledby="saved-restaurants">
                <h2 id="saved-restaurants" class="ui-subtitle saved-heading">
                    {{ t("saved.restaurants") }}
                    <span class="saved-count">{{ shownRestaurants.length }}</span>
                </h2>
                <p v-if="!shownRestaurants.length" class="ui-muted">{{ t("saved.emptyRestaurants") }}</p>
                <ul v-else class="saved-grid">
                    <li v-for="rest in shownRestaurants" :key="`saved_rest_${rest.id}`" class="saved-item">
                        <router-link :to="menuRoute(rest.slug)" class="saved-card">
                            <FoodImage class="saved-photo saved-photo--restaurant" :src="rest.img" :alt="rest.name" />
                            <h3 class="saved-name">{{ rest.name }}</h3>
                            <p class="saved-meta">
                                <span class="saved-city">
                                    <Icon name="pin" :size="16" />
                                    {{ rest.city }}
                                </span>
                                <StarsBox v-if="rest.count" :average="rest.average" :count="rest.count" />
                            </p>
                        </router-link>
                        <SaveButton class="saved-heart" kind="restaurant" :id="rest.id" :name="rest.name" />
                    </li>
                </ul>
            </section>

            <section class="saved-section" aria-labelledby="saved-dishes">
                <h2 id="saved-dishes" class="ui-subtitle saved-heading">
                    {{ t("saved.dishes") }}
                    <span class="saved-count">{{ shownPlates.length }}</span>
                </h2>
                <p v-if="!shownPlates.length" class="ui-muted">{{ t("saved.emptyDishes") }}</p>
                <ul v-else class="saved-grid">
                    <li v-for="plate in shownPlates" :key="`saved_plate_${plate.id}`" class="saved-item">
                        <router-link
                            v-if="plate.restaurant"
                            :to="menuRoute(plate.restaurant.slug)"
                            class="saved-card"
                        >
                            <FoodImage class="saved-photo saved-photo--dish" :src="plate.img" :alt="plate.name" />
                            <span class="saved-head">
                                <span class="saved-name">{{ plate.name }}</span>
                                <span class="ui-price saved-price">€{{ formatPrice(plate.price) }}</span>
                            </span>
                            <span class="saved-meta">
                                <span>{{ t("saved.from", { name: plate.restaurant.name }) }}</span>
                                <span v-if="!plate.orderable" class="ui-badge ui-badge--tomato">{{ t("saved.unavailable") }}</span>
                            </span>
                        </router-link>
                        <SaveButton class="saved-heart" kind="plate" :id="plate.id" :name="plate.name" />
                    </li>
                </ul>
            </section>
        </template>
    </section>
</template>

<script>
import { myFavouritesLogic } from "./MyFavourites.logic.js";

export default myFavouritesLogic;
</script>

<style scoped src="./MyFavourites.css"></style>
