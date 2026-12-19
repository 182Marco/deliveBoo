<?php

namespace App\Agent;

final class RunResult
{
    public string $text = '';

    public int $rounds = 0;

    public int $sqlCalls = 0;

    public bool $truncated = false;

    /** the last order proposal that passed ProposalResolver (null = none) */
    public ?array $proposal = null;

    /** the moderation report that passed FindingsResolver (admin only) */
    public ?array $findings = null;

    /** what the model did on the way, in order: {type: thought, text} and {type: query, sql, rows, ms, error} (shown to the person, kept with the message) */
    public array $trace = [];

    /** results of the statements that worked, compact (Recall::compact): the short-term memory of the conversation, never sent to the browser */
    public array $recall = [];

    /** true when the scope gate refused the question: the agent never ran */
    public bool $blocked = false;

    /** too_slow | too_many_rounds | model_unavailable | refused (null = the model answered) */
    public ?string $error = null;

    /** @var array{input: int, output: int, cache_read: int, cache_write: int} */
    public array $usage = ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];

    /** @param array<string, int> $usage */
    public function addUsage(array $usage): void
    {
        foreach ($this->usage as $k => $v) {
            $this->usage[$k] = $v + (int) ($usage[$k] ?? 0);
        }
    }
}
