<?php

namespace App\Agent\Llm;

/**
 * One call to the language model, streamed: the text arrives through $onText as it is written, the call returns when the model stops.
 * The only things the rest of the agent knows about a provider (.claude/plans/PIANO_ASSISTENTE_AI.md, F): switching provider = a new class here.
 */
interface LlmClient
{
    /**
     * @param  callable(string): void  $onText
     * @param  (callable(string): void)|null  $onThinking  a readable summary of the reasoning as it is written (providers that give none never call it)
     */
    public function turn(LlmRequest $request, callable $onText, ?callable $onThinking = null): LlmTurn;
}
