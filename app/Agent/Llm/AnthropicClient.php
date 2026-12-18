<?php

namespace App\Agent\Llm;

use Anthropic\Client;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\TextDelta;
use Anthropic\Messages\ToolUseBlock;

/** The Anthropic Messages API through the official PHP SDK (anthropic-ai/sdk). The key comes from ANTHROPIC_API_KEY, never from the code. */
final class AnthropicClient implements LlmClient
{
    public function __construct(private ?Client $client = null) {}

    private function client(): Client
    {
        return $this->client ??= new Client(apiKey: (string) config('agent.llm.api_key'));
    }

    /** the runner speaks neutral snake_case tool results; the SDK takes camelCase keys */
    private function messages(array $messages): array
    {
        return array_map(function (array $m) {
            if (is_array($m['content'])) {
                $m['content'] = array_map(fn ($b) => is_array($b) && ($b['type'] ?? null) === 'tool_result'
                    ? ['type' => 'tool_result', 'toolUseID' => $b['tool_use_id'], 'content' => $b['content'], 'isError' => $b['is_error'] ?? false]
                    : $b, $m['content']);
            }

            return $m;
        }, $messages);
    }

    public function turn(LlmRequest $request, callable $onText, ?callable $onThinking = null): LlmTurn
    {
        $stream = $this->client()->messages->createStream(
            model: $request->model,
            maxTokens: $request->maxTokens,
            system: $request->system,
            tools: array_map(fn (array $t) => ['name' => $t['name'], 'description' => $t['description'], 'inputSchema' => $t['schema'], 'strict' => true], $request->tools),
            messages: $this->messages($request->messages),
            thinking: ['type' => 'adaptive'],
            outputConfig: ['effort' => $request->effort],
        );
        $accumulator = MessageAccumulator::forMessages();
        foreach ($stream as $event) {
            $accumulator->accumulate($event);
            if ($event instanceof RawContentBlockDeltaEvent && $event->delta instanceof TextDelta) {
                $onText($event->delta->text);
            }
        }
        $message = $accumulator->message();

        $text = '';
        $calls = [];
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            } elseif ($block instanceof ToolUseBlock) {
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => (array) $block->input];
            }
        }
        $u = $message->usage;

        return new LlmTurn(
            $text,
            $calls,
            match ($message->stopReason) {
                'end_turn', 'stop_sequence' => 'end_turn',
                'tool_use' => 'tool_use',
                'max_tokens' => 'max_tokens',
                'refusal' => 'refusal',
                default => 'other',
            },
            ['input' => (int) $u->inputTokens, 'output' => (int) $u->outputTokens, 'cache_read' => (int) ($u->cacheReadInputTokens ?? 0), 'cache_write' => (int) ($u->cacheCreationInputTokens ?? 0)],
            $message->content,
            $message->stopDetails->category ?? null,
        );
    }
}
