<?php

namespace App\Agent\Llm;

/** What the model said in one call. `raw` is what must be sent back as the assistant message (thinking blocks included), opaque to the runner. */
final class LlmTurn
{
    /**
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $toolCalls
     * @param  array{input: int, output: int, cache_read: int, cache_write: int}  $usage
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls,
        public readonly string $stopReason,       // end_turn | tool_use | max_tokens | refusal | other
        public readonly array $usage,
        public readonly mixed $raw,
        public readonly ?string $refusalCategory = null,
    ) {}

    /** reasoning summary the scripted model "writes" before answering (tests) */
    public ?string $thinking = null;

    public function thinking(string $summary): self
    {
        $this->thinking = $summary;

        return $this;
    }

    public static function text(string $text, array $usage = []): self
    {
        return new self($text, [], 'end_turn', self::usage($usage), [['type' => 'text', 'text' => $text]]);
    }

    /** @param array<string, mixed> $input */
    public static function toolCall(string $name, array $input, string $id = 'toolu_test', string $text = ''): self
    {
        $blocks = $text !== '' ? [['type' => 'text', 'text' => $text]] : [];
        $blocks[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];

        return new self($text, [['id' => $id, 'name' => $name, 'input' => $input]], 'tool_use', self::usage([]), $blocks);
    }

    /** @param array<string, int> $usage */
    public static function usage(array $usage): array
    {
        return ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, ...$usage];
    }
}
