<template>
    <!-- guest: one login for every account (the role decides where it lands) -->
    <a v-if="!user" href="/login" class="account-login">
        <Icon name="user" :size="18" />
        {{ t("header.login") }}
    </a>

    <details v-else ref="menu" class="account">
        <summary
            ref="trigger"
            class="account-trigger"
            :aria-label="t('account.menu', { name: user.name })"
            @click.prevent="toggle"
        >
            <img
                v-if="showPhoto"
                class="account-photo"
                :src="user.avatar_url"
                alt=""
                width="34"
                height="34"
                referrerpolicy="no-referrer"
                @error="onPhotoError"
            />
            <Avatar v-else :seed="user.avatar_seed" :overrides="user.avatar_overrides" :size="34" />
            <span class="account-name">{{ user.name }}</span>
        </summary>
        <div ref="panel" class="account-panel">
            <p class="account-who">
                <span class="account-label">{{ t("account.signedIn") }}</span>
                <span class="account-full">{{ fullName }}</span>
                <span class="account-email">{{ user.email }}</span>
            </p>
            <router-link v-if="user.role === 'customer'" class="account-item" :to="{ name: 'myOrders' }" @click="close">
                <Icon name="receipt" :size="18" />
                {{ t("account.orders") }}
            </router-link>
            <!-- one click: the bag becomes the last order (.claude/plans/PIANO_RIORDINO.md) -->
            <button
                v-if="lastOrder"
                type="button"
                class="account-item"
                :aria-label="t('account.orderAgainFrom', { restaurant: lastOrder.restaurant.name })"
                @click="orderAgain"
            >
                <Icon name="repeat" :size="18" />
                <span class="account-item-text">
                    {{ t("account.orderAgain") }}
                    <span class="account-item-sub">{{ lastOrder.restaurant.name }}</span>
                </span>
            </button>
            <router-link v-if="user.role === 'customer'" class="account-item" :to="{ name: 'saved' }" @click="close">
                <Icon name="heart" :size="18" />
                {{ t("account.saved") }}
            </router-link>
            <a class="account-item" href="/account">
                <Icon name="user" :size="18" />
                {{ t("account.settings") }}
            </a>
            <!-- every role: the editor page is served by Laravel (/account/avatar) -->
            <a class="account-item" href="/account/avatar">
                <Icon name="edit" :size="18" />
                {{ t("account.avatar") }}
            </a>
            <a v-if="areaLink" class="account-item" :href="user.home">
                <Icon :name="areaLink.icon" :size="18" />
                {{ t(areaLink.text) }}
            </a>
            <button type="button" class="account-item" @click="onLogout">
                <Icon name="logout" :size="18" />
                {{ t("account.logout") }}
            </button>
        </div>
    </details>
</template>

<script>
import { accountMenuLogic } from "./AccountMenu.logic.js";

export default accountMenuLogic;
</script>

<style scoped src="./AccountMenu.css"></style>
