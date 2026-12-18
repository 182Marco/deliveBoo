<?php

namespace Tests\Feature\Agent;

use App\Agent\Llm\LlmRequest;
use App\Agent\Llm\OpenAiClient;
use Illuminate\Http\Client\Factory;
use Tests\TestCase;

/** The OpenAI adapter against a scripted HTTP answer (no network, no key): conversion of messages out and of the stream back. */
class OpenAiClientTest extends TestCase
{
    protected $seed = false;

    private function sse(array ...$events): string
    {
        return implode('', array_map(fn ($e) => 'event: '.$e['type']."\ndata: ".json_encode($e)."\n\n", $events));
    }

    public function test_it_streams_text_and_returns_usage(): void
    {
        config(['agent.llm.openai_key' => 'k']);
        $http = new Factory;
        $http->fake(['*' => $http->response($this->sse(
            ['type' => 'response.output_text.delta', 'delta' => 'Hel'],
            ['type' => 'response.output_text.delta', 'delta' => 'lo'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]],
            ['type' => 'response.completed', 'response' => ['status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 7, 'input_tokens_details' => ['cached_tokens' => 40]]]],
        ), 200, ['Content-Type' => 'text/event-stream'])]);
        $seen = '';
        $turn = (new OpenAiClient($http))->turn(new LlmRequest('gpt-6-luna', [['type' => 'text', 'text' => 'rules']], [], [['role' => 'user', 'content' => 'hi']], 100), function ($t) use (&$seen) {
            $seen .= $t;
        });
        $this->assertSame('Hello', $seen);
        $this->assertSame('end_turn', $turn->stopReason);
        $this->assertSame(['input' => 60, 'output' => 7, 'cache_read' => 40, 'cache_write' => 0], $turn->usage);
        $http->assertSent(fn ($r) => $r['model'] === 'gpt-6-luna' && $r['store'] === false && $r['instructions'] === 'rules' && $r['input'] === [['role' => 'user', 'content' => 'hi']]
            && $r->hasHeader('Authorization', 'Bearer k'));
    }

    public function test_a_tool_call_comes_back_and_its_result_goes_out_as_a_function_output(): void
    {
        config(['agent.llm.openai_key' => 'k']);
        $http = new Factory;
        $http->fake(['*' => $http->response($this->sse(
            ['type' => 'response.output_item.done', 'item' => ['type' => 'reasoning', 'id' => 'rs_1', 'encrypted_content' => 'x']],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'call_id' => 'c1', 'name' => 'run_sql', 'arguments' => '{"sql":"SELECT 1"}']],
            ['type' => 'response.completed', 'response' => ['status' => 'completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]],
        ), 200)]);
        $client = new OpenAiClient($http);
        $tools = [['name' => 'run_sql', 'description' => 'd', 'schema' => ['type' => 'object', 'properties' => ['sql' => ['type' => 'string']], 'required' => ['sql']]]];
        $turn = $client->turn(new LlmRequest('m', [], $tools, [['role' => 'user', 'content' => 'q']], 100), fn () => null);
        $this->assertSame('tool_use', $turn->stopReason);
        $this->assertSame([['id' => 'c1', 'name' => 'run_sql', 'input' => ['sql' => 'SELECT 1']]], $turn->toolCalls);

        $messages = [['role' => 'user', 'content' => 'q'], ['role' => 'assistant', 'content' => $turn->raw], ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'c1', 'content' => 'rows', 'is_error' => true]]]];
        $client->turn(new LlmRequest('m', [], $tools, $messages, 100), fn () => null);
        $http->assertSent(fn ($r) => ($r['input'][1]['type'] ?? '') === 'reasoning' && ($r['input'][2]['type'] ?? '') === 'function_call'
            && $r['input'][3] === ['type' => 'function_call_output', 'call_id' => 'c1', 'output' => 'ERROR: rows'] && $r['tools'][0]['name'] === 'run_sql');
    }

    public function test_an_http_error_never_carries_the_body(): void
    {
        config(['agent.llm.openai_key' => 'k']);
        $http = new Factory;
        $http->fake(['*' => $http->response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'secret prompt echo']], 429)]);
        try {
            (new OpenAiClient($http))->turn(new LlmRequest('m', [], [], [['role' => 'user', 'content' => 'q']], 10), fn () => null);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('429', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }
}
