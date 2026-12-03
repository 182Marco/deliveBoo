<template>
    <Transition name="drawer-fade">
        <div v-if="menuMobile" class="drawer-backdrop" @click="toggleMenuMobile"></div>
    </Transition>
    <Transition name="drawer-slide">
        <section
            v-if="menuMobile"
            id="mobile-menu"
            class="drawer"
            role="dialog"
            aria-modal="true"
            :aria-label="t('drawer.label')"
            @keydown.esc="toggleMenuMobile"
        >
            <div class="drawer-head">
                <Logo />
                <button
                    ref="close"
                    type="button"
                    class="ui-btn ui-btn--ghost ui-btn--icon"
                    :aria-label="t('drawer.close')"
                    @click="toggleMenuMobile"
                >
                    <Icon name="close" />
                </button>
            </div>

            <!-- logged in: the account first, then the links shared with guests -->
            <nav v-if="user" class="drawer-nav drawer-account" :aria-label="t('account.menu', { name: user.name })">
                <p class="drawer-who">
                    <span class="drawer-who-label">{{ t("account.signedIn") }}</span>
                    <span class="drawer-who-name">{{ fullName }}</span>
                </p>
                <router-link
                    v-if="user.role === 'customer'"
                    :to="{ name: 'myOrders' }"
                    class="drawer-link"
                    @click="toggleMenuMobile"
                >
                    <span class="drawer-link-icon"><Icon name="receipt" /></span>
                    {{ t("account.orders") }}
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </router-link>
                <!-- one click: the bag becomes the last order (.claude/plans/PIANO_RIORDINO.md) -->
                <button
                    v-if="lastOrder"
                    type="button"
                    class="drawer-link drawer-button"
                    :aria-label="t('account.orderAgainFrom', { restaurant: lastOrder.restaurant.name })"
                    @click="orderAgain"
                >
                    <span class="drawer-link-icon"><Icon name="repeat" /></span>
                    <span class="drawer-link-text">
                        {{ t("account.orderAgain") }}
                        <span class="drawer-link-sub">{{ lastOrder.restaurant.name }}</span>
                    </span>
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </button>
                <router-link
                    v-if="user.role === 'customer'"
                    :to="{ name: 'saved' }"
                    class="drawer-link"
                    @click="toggleMenuMobile"
                >
                    <span class="drawer-link-icon"><Icon name="heart" /></span>
                    {{ t("account.saved") }}
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </router-link>
                <a v-for="link in accountLinks" :key="link.text" :href="link.href" class="drawer-link">
                    <span class="drawer-link-icon"><Icon :name="link.icon" /></span>
                    {{ t(link.text) }}
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </a>
                <button type="button" class="drawer-link drawer-button drawer-logout" @click="onLogout">
                    <span class="drawer-link-icon"><Icon name="logout" /></span>
                    {{ t("account.logout") }}
                </button>
            </nav>

            <nav class="drawer-nav" :aria-label="t('nav.mobile')">
                <router-link
                    v-for="link in routeLinks"
                    :key="link.text"
                    :to="link.to"
                    class="drawer-link"
                    @click="toggleMenuMobile"
                >
                    <span class="drawer-link-icon"><Icon :name="link.icon" /></span>
                    {{ t(link.text) }}
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </router-link>
                <a v-for="link in pageLinks" :key="link.text" :href="link.href" class="drawer-link">
                    <span class="drawer-link-icon"><Icon :name="link.icon" /></span>
                    {{ t(link.text) }}
                    <Icon class="drawer-link-arrow" name="chevron-right" :size="18" />
                </a>
            </nav>

            <div class="drawer-foot">
                <p class="drawer-note">{{ t("drawer.note") }}</p>
                <a class="ui-btn ui-btn--primary ui-btn--block" href="/register?role=restaurateur">{{ t("drawer.cta") }}</a>
            </div>
        </section>
    </Transition>
</template>

<script>
import { menuMobileLogic } from "./MenuMobile.logic.js";

export default menuMobileLogic;
</script>

<style scoped src="./MenuMobile.css"></style>
