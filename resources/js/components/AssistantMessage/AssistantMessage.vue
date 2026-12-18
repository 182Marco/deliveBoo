<template>
    <article :class="['assistant-msg', `assistant-msg--${message.role}`]" :aria-busy="message.working ? 'true' : 'false'">
        <Transition name="assistant-trace" appear>
            <AssistantTrace v-if="showTrace" :trace="message.trace ?? []" :working="!!message.working" />
        </Transition>
        <p class="assistant-msg-who ui-eyebrow">{{ message.role === "user" ? t("assistant.you") : t("assistant.assistant") }}</p>
        <div class="assistant-msg-body">
            <template v-for="(block, index) in blocks" :key="index">
                <p v-if="block.type === 'p'" class="assistant-msg-p">
                    <component :is="part.bold ? 'strong' : 'span'" v-for="(part, i) in block.parts" :key="i">{{ part.text }}</component>
                </p>
                <ul v-else-if="block.type === 'ul'" class="assistant-msg-list">
                    <li v-for="(item, i) in block.items" :key="i">
                        <component :is="part.bold ? 'strong' : 'span'" v-for="(part, j) in item" :key="j">{{ part.text }}</component>
                    </li>
                </ul>
                <ol v-else-if="block.type === 'ol'" class="assistant-msg-list">
                    <li v-for="(item, i) in block.items" :key="i">
                        <component :is="part.bold ? 'strong' : 'span'" v-for="(part, j) in item" :key="j">{{ part.text }}</component>
                    </li>
                </ol>
                <div v-else class="ui-table-wrap assistant-msg-table">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th v-for="(cell, i) in block.head" :key="i" scope="col">
                                    <component :is="part.bold ? 'strong' : 'span'" v-for="(part, j) in cell" :key="j">{{ part.text }}</component>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, r) in block.rows" :key="r">
                                <td v-for="(cell, i) in row" :key="i">
                                    <component :is="part.bold ? 'strong' : 'span'" v-for="(part, j) in cell" :key="j">{{ part.text }}</component>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
            <AssistantFindings v-if="message.findings && !message.masked" :findings="message.findings" />
            <AssistantProposal v-if="message.proposal && !message.masked" :proposal="message.proposal" />
            <p v-if="message.masked" class="assistant-msg-wait">{{ t("assistant.masked") }}</p>
            <p v-if="message.working && !message.text" class="assistant-msg-wait">{{ t("assistant.working") }}</p>
            <p v-if="message.error" class="ui-notice ui-notice--error assistant-msg-error" role="alert">
                {{ t(`assistant.errors.${message.error}`) }}
            </p>
        </div>
    </article>
</template>

<script>
import { assistantMessageLogic } from "./AssistantMessage.logic.js";

export default assistantMessageLogic;
</script>

<style scoped src="./AssistantMessage.css"></style>
