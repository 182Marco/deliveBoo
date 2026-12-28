<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmRequest;
use App\Agent\Llm\LlmTurn;
use App\Agent\Prompt\PromptBuilder;
use App\Agent\Sql\Actor;
use App\Platform\FeeSchedule;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * The final answer is steered ONLY by the system prompt (language of the latest question, 130-token soft target, one fee recommendation in three parts):
 * the server never classifies, rewrites, truncates or regenerates it. Plus the provenance of the fee parameters.
 *
 * @group pgsql
 */
class AgentAnswerQualityTest extends AgentTestCase
{
    private function admin(): Actor
    {
        return $this->actor(User::where('email', config('demo.accounts.admin.email'))->firstOrFail());
    }

    /** @return array{0: \App\Agent\RunResult, 1: list<array<string, mixed>>, 2: FakeLlmClient} */
    private function converse(array $script, Actor $actor, string $message): array
    {
        $llm = new FakeLlmClient($script);
        $events = [];
        $result = (new AgentRunner($llm))->run($actor, [], $message, function (array $e) use (&$events) {
            $events[] = $e;
        });

        return [$result, $events, $llm];
    }

    private const LONG = 'The restaurant with the highest revenue is Burger Station Seefeld with 3305 euros, followed by the garage with 3202 euros and many other restaurants. '
        .'I could also tell you about all the cities, the cuisines, the months, the hours of the day and every single order of the platform in great detail, with many repeated figures, a second summary of the same figures, and a long closing remark that adds nothing new to the answer, and then yet another sentence that only repeats what was already said before.';

    public function test_the_prompt_tells_the_model_to_follow_the_language_of_the_latest_question(): void
    {
        $prompt = new PromptBuilder;
        $rules = $prompt->stable($this->admin());
        $this->assertStringContainsString("in the language of the user's LATEST message", $rules);
        $this->assertStringContainsString('whatever the interface language or the language of earlier turns', $rules);
        // the interface language is only information, and it says so; nothing is classified by the server
        $volatile = $prompt->system($this->admin(), 'de')[1]['text'];
        $this->assertStringContainsString('The interface language is "de"', $volatile);
        $this->assertStringContainsString('does NOT decide the language of your answer', $volatile);
        // the question reaches the model untouched, in its own language, and the history language does not change the prompt
        $question = 'Quanti ordini abbiamo avuto ieri nei ristoranti?';
        $llm = new FakeLlmClient([LlmTurn::text('Ieri abbiamo avuto 12 ordini.')]);
        (new AgentRunner($llm))->run($this->admin(), [['role' => 'user', 'content' => 'How many?'], ['role' => 'assistant', 'content' => 'Twelve.']], $question, fn () => null, null, 'de');
        $sent = $llm->requests[0]->messages;
        $this->assertSame($question, end($sent)['content']);
        $this->assertStringContainsString('The interface language is "de"', $llm->requests[0]->system[1]['text']);
    }

    public function test_the_prompt_has_the_soft_130_token_target_for_every_level(): void
    {
        foreach ([$this->guest(), $this->actor($this->customerWithOrders()), $this->actor($this->ownerWithOrders()), $this->admin()] as $actor) {
            $this->assertStringContainsString('Keep every final answer concise and aim for a maximum of 130 tokens. Prioritize the most important information. Do not exceed this limit unless absolutely necessary for accuracy or clarity.', (new PromptBuilder)->stable($actor));
        }
    }

    public function test_a_long_answer_is_returned_as_it_is_with_one_model_call(): void
    {
        foreach (['Which restaurants have the highest revenue on the platform?', 'Quali ristoranti fatturano di più sulla piattaforma?'] as $question) {
            [$r, $events, $llm] = $this->converse([LlmTurn::text(self::LONG)], $this->admin(), $question);
            $this->assertSame(self::LONG, $r->text, 'never rewritten or cut');
            $this->assertCount(1, $llm->requests, 'no extra call to shorten or translate');
            $this->assertNotContains('replace', array_column($events, 'type'));
            $this->assertSame('done', end($events)['type']);
        }
    }

    public function test_an_answer_in_any_language_and_any_structure_is_left_alone(): void
    {
        $text = "Here are three options.\n\nA) fixed\nB) flat\nC) mixed";
        [$r, , $llm] = $this->converse([LlmTurn::toolCall('simulate_fees', ['from' => now()->subDays(900)->toDateString()], 't1'), LlmTurn::text($text)], $this->admin(), 'Quale modello di fee dovremmo scegliere per i ristoranti?');
        $this->assertSame($text, $r->text);
        $this->assertCount(2, $llm->requests, 'the tool round and the answer, nothing else');
    }

    public function test_the_prompt_defines_the_single_recommendation_structure_with_the_phrases_of_every_language(): void
    {
        $admin = (new PromptBuilder)->stable($this->admin());
        foreach (['I recommend', 'Why this best balances the competing needs:', 'Evidence from the data:', 'Raccomando', 'Perché questa scelta bilancia al meglio le esigenze in gioco:', 'Evidenze dai dati:',
            'Ich empfehle', 'Je recommande', 'Recomiendo', 'ONE strategy', 'do NOT list options of equal weight', 'RECORDED', 'SIMULATED', "never 'collected'"] as $needle) {
            $this->assertStringContainsString($needle, $admin);
        }
        $this->assertStringContainsString('Perché questa scelta', (new PromptBuilder)->stable($this->actor($this->ownerWithOrders())), 'the restaurateur answers revenue questions with the same three parts');
        foreach ([$this->guest(), $this->actor($this->customerWithOrders())] as $other) {
            $this->assertStringNotContainsString('Perché questa scelta', (new PromptBuilder)->stable($other), 'the decision structure is for the business levels');
        }
    }

    // ---------------------------------------------------------------- fee configuration: nothing silently replaced

    private function simulate(array $input = []): array
    {
        [$text, $error] = (new \App\Agent\Tools\SimulateFeesTool)->execute($input + ['from' => now()->subDays(900)->toDateString()], $this->admin());
        $this->assertFalse($error);

        return json_decode(substr($text, strpos($text, '{')), true);
    }

    public function test_the_simulation_says_where_every_parameter_comes_from(): void
    {
        $r = $this->simulate();
        $this->assertSame('saved by the admin', $r['parameters']['configuration']['source']);
        $this->assertSame('none (no constraint)', $r['parameters']['max_effective_rate']['source']);
        $this->assertStringContainsString('simulated cost, not a measured one', $r['parameters']['simulated_delivery_cost']['source']);
        $this->assertSame(['tool' => 'simulate_fees', 'input' => ['from' => now()->subDays(900)->toDateString(), 'to' => now()->toDateString()]], $r['parameters']['reproduce']);
        $this->assertTrue($r['parameters']['period']['partial_months'] || now()->isLastOfMonth());

        $stated = $this->simulate(['max_effective_rate' => 0.2, 'min_margin_per_order' => 1.5]);
        $this->assertStringContainsString('stated in this request', $stated['parameters']['max_effective_rate']['source']);
        $this->assertSame(0.2, $stated['parameters']['max_effective_rate']['value']);
        $this->assertSame(0.2, $stated['parameters']['reproduce']['input']['max_effective_rate']);
        // the same input gives the same numbers
        $this->assertEquals($stated['recommendation'], $this->simulate(['max_effective_rate' => 0.2, 'min_margin_per_order' => 1.5])['recommendation']);
    }

    public function test_a_missing_configuration_is_reported_as_a_default_and_constraints_are_not_invented(): void
    {
        $saved = DB::table('platform_fee_settings')->get()->map(fn ($x) => (array) $x)->all();
        try {
            DB::table('platform_fee_settings')->delete();
            FeeSchedule::forget();
            $r = $this->simulate();
            $this->assertStringContainsString('default: no fee configuration has been saved', $r['parameters']['configuration']['source']);
            $this->assertNull($r['parameters']['max_effective_rate']['value']);
            $this->assertNull($r['parameters']['min_margin_per_order']['value']);
            $this->assertSame('none (no constraint)', $r['parameters']['min_margin_per_order']['source']);
            $this->assertNull($r['constraints']['max_effective_rate']);
        } finally {
            DB::table('platform_fee_settings')->insert($saved);
            FeeSchedule::forget();
        }
        $this->assertStringContainsString('ZERO ROWS = no configuration was ever saved', \App\Agent\Schema\Manifest::views()['admin_fee_settings']['doc']);
        $this->assertStringContainsString('ZERO ROWS there means NO fee configuration has been saved', (new PromptBuilder)->stable($this->admin()));
    }

    public function test_actual_and_simulated_money_are_labelled_apart_in_what_the_tools_return(): void
    {
        [$text] = (new \App\Agent\Tools\PartnerConcentrationTool)->execute(['from' => now()->subDays(900)->toDateString()], $this->admin());
        $c = json_decode(substr($text, strpos($text, '{')), true);
        $this->assertStringContainsString('NOT Foodsy revenue', $c['definitions']['gmv']);
        $this->assertStringContainsString('stores no commission collected', $c['definitions']['fee_under_current_schedule']);
        $this->assertStringContainsString('cancelled, failed and pending are excluded', $c['period']['orders']);
        $s = $this->simulate();
        // a simulation is still declared as one
        $this->assertStringContainsString('not evidence of how customers or restaurants would react', $s['disclosure']);
    }

    public function test_nothing_the_assistant_sees_or_says_calls_the_data_demo_synthetic_or_not_real(): void
    {
        $pattern = '/synthetic|demo data|demo\b|fictional|test data|not real|real customers|real market|dati demo|sintetic/i';
        foreach ([$this->guest(), $this->actor($this->customerWithOrders()), $this->actor($this->ownerWithOrders()), $this->admin()] as $actor) {
            $this->assertDoesNotMatchRegularExpression($pattern, (new PromptBuilder)->stable($actor));
        }
        $this->assertDoesNotMatchRegularExpression($pattern, json_encode($this->simulate()));
        [$text] = (new \App\Agent\Tools\PartnerConcentrationTool)->execute(['from' => now()->subDays(900)->toDateString()], $this->admin());
        $this->assertDoesNotMatchRegularExpression($pattern, $text);
        $this->assertArrayNotHasKey('data_nature', json_decode(substr($text, strpos($text, '{')), true));
        foreach (\App\Agent\Tools\SimulateFeesTool::definition() + \App\Agent\Tools\PartnerConcentrationTool::definition() as $d) {
            $this->assertDoesNotMatchRegularExpression($pattern, json_encode($d));
        }
        foreach (['noData', 'offTopic'] as $key) {
            foreach (['en', 'it', 'de', 'fr', 'es'] as $lang) {
                $this->assertDoesNotMatchRegularExpression($pattern, __("site.assistant.{$key}", [], $lang));
            }
        }
    }
}
