<?php

namespace Tests\Feature\Agent;

use App\Agent\Answer\AnswerPolicy;
use App\Agent\Answer\LanguageDetector;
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
 * The final answer: at most 130 tokens, in the language of the latest question, and for a fee decision ONE recommendation in the fixed three-part
 * structure; with a scripted model, so that what is checked is the server's policy (check, rewrite, replace), not the mood of a real model.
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

    private const LONG = 'The restaurant with the highest revenue is Burger Station Seefeld with 3305 euros, followed by the garage with 3202 euros and many other restaurants that together make the platform. '
        .'I could also tell you about all the cities, the cuisines, the months, the hours of the day and every single order of the platform in great detail, with many repeated figures, a second summary of the same figures, and a long closing remark that adds nothing new to the answer, and then yet another sentence that only repeats what was already said before.';

    // ---------------------------------------------------------------- language

    public function test_the_language_of_a_question_is_detected_for_each_site_language(): void
    {
        $this->assertSame('it', LanguageDetector::detect('Quanto fatturato portano i ristoranti più grandi della piattaforma?'));
        $this->assertSame('en', LanguageDetector::detect('How much revenue do the biggest restaurants bring to the platform?'));
        $this->assertSame('de', LanguageDetector::detect('Wie viel Umsatz bringen die größten Restaurants auf der Plattform?'));
        $this->assertSame('fr', LanguageDetector::detect('Combien de chiffre d\'affaires les plus grands restaurants apportent-ils à la plateforme ?'));
        $this->assertSame('es', LanguageDetector::detect('¿Cuánto ingreso aportan los restaurantes más grandes de la plataforma?'));
        $this->assertNull(LanguageDetector::detect('ok'), 'too short to be sure');
        $this->assertNull(LanguageDetector::detect('Burger King 2026'));
    }

    public function test_each_question_is_detected_on_its_own_and_the_model_is_told_the_language(): void
    {
        foreach ([['Quanti ordini abbiamo avuto ieri nei ristoranti?', 'Italian'], ['How many orders did we have yesterday in the restaurants?', 'English'], ['Wie viele Bestellungen hatten wir gestern in den Restaurants?', 'German']] as [$question, $name]) {
            [, , $llm] = $this->converse([LlmTurn::text('ok')], $this->admin(), $question);
            $this->assertStringContainsString("The latest question is written in {$name}", $llm->requests[0]->system[1]['text']);
        }
        // the interface language never decides it
        $volatile = (new PromptBuilder)->system($this->admin(), 'de', null, ['answer_language' => 'it'])[1]['text'];
        $this->assertStringContainsString('written in Italian', $volatile);
        $this->assertStringContainsString('says nothing about the language of the answer', $volatile);
        // the history of another language does not count: only the latest message is looked at
        $llm = new FakeLlmClient([LlmTurn::text('ok')]);
        (new AgentRunner($llm))->run($this->admin(), [['role' => 'user', 'content' => 'Wie viele Bestellungen hatten wir gestern in den Restaurants?'], ['role' => 'assistant', 'content' => 'Es waren 12 Bestellungen im System gestern.']], 'How many restaurants do we have in total?', fn () => null);
        $this->assertStringContainsString('written in English', $llm->requests[0]->system[1]['text']);
    }

    public function test_an_answer_in_the_wrong_language_is_rewritten_in_the_language_of_the_question(): void
    {
        [$r, $events, $llm] = $this->converse([
            LlmTurn::text('There are three restaurants in the city of Zurich that are open right now.'),
            LlmTurn::text('Ci sono tre ristoranti a Zurigo aperti in questo momento.'),
        ], $this->admin(), 'Quanti ristoranti sono aperti adesso a Zurigo nella piattaforma?');
        $this->assertSame('Ci sono tre ristoranti a Zurigo aperti in questo momento.', $r->text);
        $this->assertSame(1, $r->revisions);
        $this->assertSame([], $r->answerProblems);
        $this->assertContains('replace', array_column($events, 'type'));
        $rewrite = $llm->requests[1];
        $this->assertSame([], $rewrite->tools, 'the rewrite has no tools and no data access');
        $this->assertStringContainsString('Write the whole answer in Italian', $rewrite->system[0]['text']);
    }

    public function test_an_answer_already_in_the_right_language_is_left_alone(): void
    {
        [$r, , $llm] = $this->converse([LlmTurn::text('Ci sono tre ristoranti a Zurigo aperti in questo momento.')], $this->admin(), 'Quanti ristoranti sono aperti adesso a Zurigo nella piattaforma?');
        $this->assertSame(0, $r->revisions);
        $this->assertCount(1, $llm->requests);
    }

    public function test_the_refusals_and_notes_use_the_language_of_the_question(): void
    {
        [$r] = $this->converse([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1 FROM orders'], 't1'), LlmTurn::text('Non ho potuto leggere i dati.')], $this->admin(), 'Quanti ordini abbiamo avuto ieri nei ristoranti della piattaforma?');
        $this->assertStringContainsString('non sono riuscito a recuperare i dati', $r->text);
    }

    // ---------------------------------------------------------------- length

    public function test_the_length_is_estimated_the_same_way_in_every_language(): void
    {
        $this->assertSame(0, AnswerPolicy::tokens(''));
        $this->assertLessThanOrEqual(130, AnswerPolicy::tokens(str_repeat('a', 400)));
        $this->assertGreaterThan(130, AnswerPolicy::tokens(str_repeat('a', 500)));
        $this->assertSame(['too_long'], AnswerPolicy::problems(str_repeat('word ', 120), null, false));
    }

    public function test_a_long_final_answer_is_rewritten_not_cut(): void
    {
        $this->assertGreaterThan(130, AnswerPolicy::tokens(self::LONG));
        $short = 'Burger Station Seefeld leads with 3305 euros, then the garage with 3202 euros.';
        [$r, $events, $llm] = $this->converse([LlmTurn::text(self::LONG), LlmTurn::text($short)], $this->admin(), 'Which restaurants have the highest revenue on the platform?');
        $this->assertSame($short, $r->text);
        $this->assertLessThanOrEqual(130, AnswerPolicy::tokens($r->text));
        $this->assertSame(1, $r->revisions);
        $replace = array_values(array_filter($events, fn ($e) => $e['type'] === 'replace'));
        $this->assertSame($short, $replace[0]['text']);
        $this->assertStringContainsString('Never cut a sentence in the middle', $llm->requests[1]->system[0]['text']);
        $this->assertStringContainsString('3305 euros', $llm->requests[1]->messages[0]['content'], 'the rewrite works from the draft');
    }

    public function test_the_rewrite_is_tried_twice_at_most_and_a_stubborn_answer_is_kept_as_it_is(): void
    {
        [$r, , $llm] = $this->converse([LlmTurn::text(self::LONG), LlmTurn::text(self::LONG.' more'), LlmTurn::text(self::LONG.' more and more')], $this->admin(), 'Which restaurants have the highest revenue on the platform?');
        $this->assertCount(3, $llm->requests);
        $this->assertSame(2, $r->revisions);
        $this->assertSame(['too_long'], $r->answerProblems);
        $this->assertNotSame('', $r->text);
    }

    public function test_a_model_failure_in_the_rewrite_keeps_the_original_answer(): void
    {
        [$r] = $this->converse([LlmTurn::text(self::LONG), fn () => throw new \RuntimeException('down')], $this->admin(), 'Which restaurants have the highest revenue on the platform?');
        $this->assertSame(self::LONG, $r->text);
        $this->assertSame(0, $r->revisions);
    }

    public function test_the_prompt_asks_for_the_short_answer_and_the_long_analysis(): void
    {
        $rules = (new PromptBuilder)->stable($this->admin());
        $this->assertStringContainsString('at most 130 tokens', $rules);
        $this->assertStringContainsString('Do all the analysis you need first', $rules);
    }

    // ---------------------------------------------------------------- one clear recommendation

    private function phrases(string $lang): array
    {
        return AnswerPolicy::phrases($lang);
    }

    private function good(string $lang): string
    {
        $p = $this->phrases($lang);

        return "{$p['recommend']} X.\n\n{$p['why']}\n- A\n- B\n\n{$p['evidence']}\n- GMV 16586 EUR (recorded)\n- Fee 4147 EUR (simulated)";
    }

    public function test_the_three_part_structure_is_checked_for_every_language(): void
    {
        foreach (['en', 'it', 'de', 'fr', 'es'] as $lang) {
            $this->assertTrue(AnswerPolicy::structured($this->good($lang), $lang), $lang);
            $this->assertSame([], array_diff(AnswerPolicy::problems($this->good($lang), $lang, true), ['too_long']), $lang);
        }
        $p = $this->phrases('en');
        $this->assertFalse(AnswerPolicy::structured("Option A is good. {$p['why']}\n- x\n{$p['evidence']}\n- 12", 'en'), 'does not start with the recommendation');
        $this->assertFalse(AnswerPolicy::structured("{$p['recommend']} A. {$p['recommend']} B instead.\n{$p['why']}\n- x\n{$p['evidence']}\n- 12", 'en'), 'two recommendations');
        $this->assertFalse(AnswerPolicy::structured("{$p['recommend']} A.\n{$p['evidence']}\n- 12\n{$p['why']}\n- x", 'en'), 'sections out of order');
        $this->assertFalse(AnswerPolicy::structured("{$p['recommend']} A.\n{$p['why']}\n- x\n{$p['evidence']}\n- no figures", 'en'), 'evidence without figures');
    }

    public function test_a_fee_decision_that_lists_options_is_rewritten_into_one_recommendation(): void
    {
        $from = now()->subDays(900)->toDateString();
        $p = $this->phrases('it');
        $good = "{$p['recommend']} una fee mista: fissa 1,00 € sotto 15 € e progressiva sopra.\n\n{$p['why']}\n- protegge i piccoli\n- limita la dipendenza dai grandi\n\n{$p['evidence']}\n- GMV 16586 € (registrato)\n- fee simulata 4147 € (simulazione, non incassata)";
        [$r, $events, $llm] = $this->converse([
            LlmTurn::toolCall('simulate_fees', ['from' => $from], 't1'),
            LlmTurn::text('Ecco tre opzioni: A) fee fissa per i piccoli, B) fee proporzionale, C) mista. Dipende da cosa preferisci, tutte hanno pro e contro.'),
            LlmTurn::text($good),
        ], $this->admin(), 'Conviene una fee fissa per i piccoli ristoranti o una progressiva per i grandi della piattaforma?');
        $this->assertSame($good, $r->text);
        $this->assertTrue(AnswerPolicy::structured($r->text, 'it'));
        $this->assertSame(1, mb_substr_count($r->text, 'Raccomando'));
        $this->assertSame(1, $r->revisions);
        $this->assertStringContainsString('ONE preferred strategy and no alternatives', $llm->requests[2]->system[0]['text']);
        $this->assertStringContainsString('Raccomando', $llm->requests[2]->system[0]['text']);
        $this->assertStringContainsString('never call a simulated fee collected revenue', $llm->requests[2]->system[0]['text']);
    }

    public function test_a_conforming_decision_is_not_rewritten_and_a_question_without_simulation_is_not_forced_into_the_structure(): void
    {
        $p = $this->phrases('en');
        $good = "{$p['recommend']} the mixed model.\n\n{$p['why']}\n- small partners\n\n{$p['evidence']}\n- GMV 100";
        [$r] = $this->converse([LlmTurn::toolCall('simulate_fees', ['from' => now()->subDays(900)->toDateString()], 't1'), LlmTurn::text($good)], $this->admin(), 'Which fee model should we choose for our restaurants on the platform?');
        $this->assertSame(0, $r->revisions);

        [$r2] = $this->converse([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM biz_restaurants'], 't1'), LlmTurn::text('There are 21 restaurants.')], $this->admin(), 'How many restaurants do we have on the platform in total?');
        $this->assertSame(0, $r2->revisions);
    }

    public function test_when_the_fee_simulation_fails_no_recommendation_is_forced(): void
    {
        [$r] = $this->converse([LlmTurn::toolCall('simulate_fees', ['from' => '2040-01-01', 'to' => '2040-02-01', 'max_effective_rate' => 5], 't1'), LlmTurn::text('The simulation could not run, so I cannot recommend anything.')], $this->admin(), 'Which fee model should we choose for our restaurants on the platform?');
        $this->assertSame(0, $r->revisions);
    }

    public function test_the_prompt_defines_the_structure_with_the_phrases_of_every_language(): void
    {
        $admin = (new PromptBuilder)->stable($this->admin());
        foreach (['en', 'it', 'de', 'fr', 'es'] as $lang) {
            foreach ($this->phrases($lang) as $phrase) {
                $this->assertStringContainsString($phrase, $admin, $lang);
            }
        }
        foreach (['ONE strategy', 'do NOT list options of equal weight', 'RECORDED', 'SIMULATED', "never 'collected'"] as $needle) {
            $this->assertStringContainsString($needle, $admin);
        }
        $owner = (new PromptBuilder)->stable($this->actor($this->ownerWithOrders()));
        $this->assertStringNotContainsString('Perché questa scelta', $owner, 'the decision structure is for the administrator');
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
        $this->assertStringContainsString('not evidence', strtolower($s['disclosure']));
    }
}
