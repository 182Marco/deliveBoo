<template>
    <a v-if="demoLogin" :href="href" class="ui-demo demo-hint">
        <Icon name="users" :size="20" class="ui-demo-icon" />
        <span class="demo-hint-text">
            <span class="demo-hint-lead">{{ t("demoHint.lead") }}</span>
            <span>{{ t("demoHint.action") }}</span>
        </span>
    </a>
</template>

<script>
import { demoHintLogic } from "./DemoHint.logic.js";

export default demoHintLogic;
</script>

<style scoped src="./DemoHint.css"></style>
