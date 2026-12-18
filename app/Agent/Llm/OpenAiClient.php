<?php

namespace App\Agent\Llm;

use Illuminate\Http\Client\Factory;

/**
 * OpenAI Responses API (streamed, function calling with reasoning; the chat completions endpoint refuses tools together with reasoning on the newest models) over plain HTTP: no SDK. The key comes from OPENAI_API_KEY, never from the code.
 * The runner keeps the conversation as neutral blocks (text / tool_use / tool_result); this class converts them to and from the OpenAI shapes.
 */
final class OpenAiClient implements LlmClient
{
    public function __construct(private ?Factory $http = null) {}

    /** @return list<array<string, mixed>> the conversation as Responses items; reasoning items travel back encrypted (store=false) */
    private function input(LlmRequest $request): array
    {
        $out = [];
        foreach ($request->messages as $m) {
            if (! is_array($m['content'])) {
                $out[] = ['role' => $m['role'], 'content' => (string) $m['content']];

                continue;
            }
            foreach ($m['content'] as $b) {
                switch ($b['type'] ?? null) {
                    case 'text':
                        $out[] = ['role' => $m['role'], 'content' => (string) $b['text']];
                        break;
                    case 'openai_item':
                        $out[] = $b['item'];
                        break;
                    case 'tool_use':
                        $out[] = ['type' => 'function_call', 'call_id' => $b['id'], 'name' => $b['name'], 'arguments' => json_encode((object) $b['input'])];
                        break;
                    case 'tool_result':
                        $out[] = ['type' => 'function_call_output', 'call_id' => $b['tool_use_id'], 'output' => ($b['is_error'] ?? false) ? 'ERROR: '.$b['content'] : (string) $b['content']];
                        break;
                }
            }
        }

        return $out;
    }

    public function turn(LlmRequest $request, callable $onText, ?callable $onThinking = null): LlmTurn
    {
        $body = [
            'model' => $request->model,
            'store' => false,
            'stream' => true,
            'instructions' => implode("\n\n", array_map(fn ($b) => (string) ($b['text'] ?? ''), $request->system)),
            'input' => $this->input($request),
            'max_output_tokens' => $request->maxTokens,
            'include' => ['reasoning.encrypted_content'],
        ];
        $effort = config('agent.llm.openai_reasoning_effort') ?: 'auto';
        $body['reasoning'] = ['effort' => $effort === 'auto' ? $request->effort : $effort, 'summary' => 'auto'];
        if ($request->tools) {
            $body['tools'] = array_map(fn (array $t) => ['type' => 'function', 'name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema']], $request->tools);
        }

        $response = ($this->http ?? new Factory)
            ->withToken((string) config('agent.llm.openai_key'))
            ->timeout((int) config('agent.llm.timeout_seconds'))
            ->withOptions(['stream' => true])
            ->post(rtrim((string) config('agent.llm.openai_base_url'), '/').'/responses', $body);
        if ($response->failed()) {
            // never the body: it may echo the request
            throw new \RuntimeException('OpenAI answered HTTP '.$response->status().' '.(string) data_get($response->json(), 'error.code', ''));
        }

        $text = '';
        $blocks = [];
        $toolCalls = [];
        $usage = ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];
        $status = 'completed';
        $incomplete = null;
        $refusal = false;
        $summaryParts = 0;
        $psr = $response->toPsrResponse()->getBody();
        $buffer = '';
        while (! $psr->eof()) {
            $buffer .= $psr->read(2048);
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $event = json_decode(trim(substr($line, 5)), true);
                if (! is_array($event)) {
                    continue;
                }
                switch ($event['type'] ?? '') {
                    case 'response.output_text.delta':
                        $text .= (string) $event['delta'];
                        $onText((string) $event['delta']);
                        break;
                    case 'response.reasoning_summary_part.added':
                        // a new paragraph of the summary
                        if ($summaryParts++ > 0 && $onThinking) {
                            $onThinking("\n\n");
                        }
                        break;
                    case 'response.reasoning_summary_text.delta':
                        if ($onThinking && ($event['delta'] ?? '') !== '') {
                            $onThinking((string) $event['delta']);
                        }
                        break;
                    case 'response.output_item.done':
                        $item = $event['item'];
                        if (($item['type'] ?? '') === 'function_call') {
                            $input = json_decode($item['arguments'] ?: '{}', true);
                            $input = is_array($input) ? $input : [];
                            $toolCalls[] = ['id' => $item['call_id'], 'name' => $item['name'], 'input' => $input];
                            $blocks[] = ['type' => 'tool_use', 'id' => $item['call_id'], 'name' => $item['name'], 'input' => $input];
                        } elseif (($item['type'] ?? '') === 'reasoning') {
                            $blocks[] = ['type' => 'openai_item', 'item' => $item];
                        } elseif (($item['type'] ?? '') === 'message') {
                            $blocks[] = ['type' => 'text', 'text' => implode('', array_map(fn ($c) => (string) ($c['text'] ?? ''), array_filter($item['content'] ?? [], fn ($c) => ($c['type'] ?? '') === 'output_text'))) ];
                            $refusal = $refusal || (bool) array_filter($item['content'] ?? [], fn ($c) => ($c['type'] ?? '') === 'refusal');
                        }
                        break;
                    case 'response.completed':
                    case 'response.incomplete':
                    case 'response.failed':
                        $r = $event['response'];
                        $status = (string) ($r['status'] ?? $status);
                        $incomplete = $r['incomplete_details']['reason'] ?? null;
                        if (isset($r['usage'])) {
                            $cached = (int) data_get($r, 'usage.input_tokens_details.cached_tokens', 0);
                            $usage = ['input' => max(0, (int) $r['usage']['input_tokens'] - $cached), 'output' => (int) $r['usage']['output_tokens'], 'cache_read' => $cached, 'cache_write' => 0];
                        }
                        if ($status === 'failed') {
                            throw new \RuntimeException('OpenAI response failed '.(string) data_get($r, 'error.code', ''));
                        }
                        break;
                }
            }
        }

        return new LlmTurn(
            $text,
            $toolCalls,
            match (true) {
                $refusal => 'refusal',
                $toolCalls !== [] => 'tool_use',
                $status === 'incomplete' && $incomplete === 'max_output_tokens' => 'max_tokens',
                $status === 'incomplete' && $incomplete === 'content_filter' => 'refusal',
                $status === 'completed' => 'end_turn',
                default => 'other',
            },
            $usage,
            $blocks,
            $refusal || $incomplete === 'content_filter' ? 'content_filter' : null,
        );
    }
}
