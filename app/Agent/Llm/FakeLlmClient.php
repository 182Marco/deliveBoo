<?php

namespace App\Agent\Llm;

/** A scripted model for the tests: each call takes the next turn (or runs the closure with the request) and records the request. */
final class FakeLlmClient implements LlmClient
{
    /** @var list<LlmRequest> */
    public array $requests = [];

    /** @param list<LlmTurn|callable(LlmRequest): LlmTurn> $script */
    public function __construct(private array $script) {}

    public function turn(LlmRequest $request, callable $onText, ?callable $onThinking = null): LlmTurn
    {
        $this->requests[] = $request;
        $next = array_shift($this->script) ?? throw new \RuntimeException('The scripted model has nothing left to say.');
        $turn = $next instanceof LlmTurn ? $next : $next($request);
        if ($turn->thinking !== null && $onThinking) {
            $onThinking($turn->thinking);
        }
        if ($turn->text !== '') {
            foreach (mb_str_split($turn->text, 12) as $piece) {
                $onText($piece);
            }
        }

        return $turn;
    }
}
