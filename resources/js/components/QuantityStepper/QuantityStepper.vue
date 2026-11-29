<template>
    <div class="stepper" :class="{ 'stepper--small': small, 'stepper--light': light, 'stepper--fit': fit }">
        <button
            type="button"
            class="stepper-btn"
            :class="{ 'stepper-btn--small': small, 'stepper-btn--light': light, 'stepper-btn--fit': fit }"
            :aria-label="t('stepper.remove', { item: itemLabel })"
            :disabled="atMin"
            @click="$emit('decrement')"
        >
            <Icon :name="count > 1 || min !== null ? 'minus' : 'trash'" :size="small ? 16 : 18" />
        </button>
        <span class="stepper-count" :class="{ 'stepper-count--fit': fit }" aria-live="polite">{{ count }}</span>
        <button
            type="button"
            class="stepper-btn"
            :class="{ 'stepper-btn--small': small, 'stepper-btn--light': light, 'stepper-btn--fit': fit }"
            :aria-label="t('stepper.add', { item: itemLabel })"
            :disabled="atMax"
            @click="$emit('increment')"
        >
            <Icon name="plus" :size="small ? 16 : 18" />
        </button>
    </div>
</template>

<script>
import { quantityStepperLogic } from "./QuantityStepper.logic.js";

export default quantityStepperLogic;
</script>

<style scoped src="./QuantityStepper.css"></style>
