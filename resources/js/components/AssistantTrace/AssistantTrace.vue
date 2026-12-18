<template>
    <section class="assistant-trace" :aria-label="t('assistant.trace.title')">
        <div class="assistant-trace-clip">
            <div class="assistant-trace-box">
                <button
                    type="button"
                    class="assistant-trace-head"
                    :aria-expanded="open ? 'true' : 'false'"
                    :aria-controls="panelId"
                    @click="open = !open"
                >
                    <Icon name="chevron-down" :size="16" :class="['assistant-trace-chevron', { 'assistant-trace-chevron--open': open }]" />
                    <span class="assistant-trace-title">{{ t("assistant.trace.title") }}</span>
                    <span v-if="queries" class="assistant-trace-count">{{ t("assistant.trace.summary", { count: queries }) }}</span>
                    <span v-else-if="working" class="assistant-trace-count">{{ t("assistant.trace.thinking") }}</span>
                </button>
                <div :class="['assistant-trace-panel', { 'assistant-trace-panel--open': open }]">
                    <div :id="panelId" class="assistant-trace-panel-in" :inert="open ? null : ''">
                        <ol class="assistant-trace-steps">
                            <template v-for="(step, index) in steps" :key="index">
                                <li v-if="step.type === 'thought'" class="assistant-trace-step">
                                    <p class="assistant-trace-label">{{ t("assistant.trace.thought") }}</p>
                                    <p class="assistant-trace-thought">{{ step.text }}</p>
                                </li>
                                <li v-else class="assistant-trace-step">
                                    <p class="assistant-trace-label">
                                        {{ t("assistant.trace.query", { n: step.n }) }}
                                        <span v-if="step.error" class="assistant-trace-bad">· {{ t("assistant.trace.failed") }}</span>
                                        <span v-else-if="step.rows !== null">· {{ t("assistant.trace.rows", { count: step.rows }) }}</span>
                                        <span v-if="step.ms !== null && !step.error">· {{ step.ms }} ms</span>
                                    </p>
                                    <pre class="assistant-trace-sql" tabindex="0"><code><span
                                        v-for="(line, l) in step.lines"
                                        :key="l"
                                        class="assistant-trace-line"
                                        :style="{ paddingInlineStart: line.indent + 'ch' }"
                                    ><span
                                        v-for="(token, k) in line.tokens"
                                        :key="k"
                                        :class="['assistant-trace-tok', `assistant-trace-tok--${token.kind}`]"
                                    >{{ token.space ? " " : "" }}{{ token.text }}</span></span></code></pre>
                                    <p v-if="step.error" class="assistant-trace-error">{{ step.error }}</p>
                                </li>
                            </template>
                            <li v-if="working && !steps.length" class="assistant-trace-step">
                                <p class="assistant-trace-thought">{{ t("assistant.trace.thinking") }}</p>
                            </li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>

<script>
import { assistantTraceLogic } from "./AssistantTrace.logic.js";

export default assistantTraceLogic;
</script>

<style scoped src="./AssistantTrace.css"></style>
