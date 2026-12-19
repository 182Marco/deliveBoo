<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Findings\FindingsResolver;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9: moderation. The assistant reports review ids; the server checks they exist; only an administrator can use the tool, and nothing
 * is ever written (the review stays exactly as it was).
 *
 * @group pgsql
 */
class AssistantFindingsTest extends AgentTestCase
{
    private function reviewIds(int $n = 3): array
    {
        return DB::table('reviews')->whereNotNull('comment')->orderBy('id')->limit($n)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function finding(int $id, string $category = 'vulgar'): array
    {
        return ['review_id' => $id, 'category' => $category, 'severity' => 'high', 'reason' => 'offensive language', 'confidence' => 0.9];
    }

    public function test_the_card_is_rebuilt_from_the_real_reviews(): void
    {
        [$a, $b] = $this->reviewIds(2);
        ['findings' => $f, 'error' => $e] = (new FindingsResolver)->resolve(['findings' => [$this->finding($a), $this->finding($b, 'spam')], 'scanned' => 100, 'truncated' => true]);
        $this->assertNull($e);
        $row = DB::table('reviews')->where('id', $a)->first();
        $this->assertSame((int) $row->rating, $f['findings'][0]['rating']);
        $this->assertSame(mb_substr((string) $row->comment, 0, 160), $f['findings'][0]['excerpt']);
        $this->assertSame("/platform/tables/reviews?ids={$a},{$b}", $f['link']);
        $this->assertTrue($f['truncated']);
        $this->assertSame(100, $f['scanned']);
        // no author is ever named
        $this->assertStringNotContainsString('author', json_encode($f));
    }

    public function test_an_unknown_id_or_a_wrong_shape_is_a_message_for_the_model(): void
    {
        [$a] = $this->reviewIds(1);
        $r = new FindingsResolver;
        $this->assertStringContainsString('do not exist', (string) $r->resolve(['findings' => [$this->finding(99999999)]])['error']);
        $this->assertStringContainsString('category', (string) $r->resolve(['findings' => [['review_id' => $a, 'category' => 'rude', 'severity' => 'high']]])['error']);
        $this->assertStringContainsString('severity', (string) $r->resolve(['findings' => [['review_id' => $a, 'category' => 'spam', 'severity' => 'extreme']]])['error']);
        $this->assertStringContainsString('review_id', (string) $r->resolve(['findings' => [['review_id' => (string) $a, 'category' => 'spam', 'severity' => 'low']]])['error']);
        $this->assertStringContainsString('required', (string) $r->resolve([])['error']);
        $many = array_fill(0, 101, $this->finding($a));
        $this->assertStringContainsString('At most', (string) $r->resolve(['findings' => $many])['error']);
    }

    public function test_an_empty_report_is_valid_and_has_no_link(): void
    {
        $f = (new FindingsResolver)->resolve(['findings' => [], 'scanned' => 40, 'truncated' => false])['findings'];
        $this->assertSame([], $f['findings']);
        $this->assertNull($f['link']);
    }

    public function test_only_an_administrator_has_the_tool(): void
    {
        [$a] = $this->reviewIds(1);
        foreach ([[$this->guest(), false], [$this->actor($this->customerWithOrders()), false], [$this->actor($this->ownerWithOrders()), false], [$this->actor($this->userWithRole('admin')), true]] as [$actor, $allowed]) {
            $llm = new FakeLlmClient([
                LlmTurn::toolCall('report_findings', ['findings' => [$this->finding($a)], 'scanned' => 1, 'truncated' => false]),
                LlmTurn::text('done'),
            ]);
            $events = [];
            $result = (new AgentRunner($llm))->run($actor, [], 'scan the reviews', function ($e) use (&$events) {
                $events[] = $e;
            });
            $names = array_column($llm->requests[0]->tools, 'name');
            $this->assertSame($allowed, in_array('report_findings', $names, true), $actor->level);
            $this->assertSame($allowed, $result->findings !== null, $actor->level);
            $this->assertSame($allowed, (bool) array_filter($events, fn ($e) => $e['type'] === 'findings'), $actor->level);
        }
    }

    public function test_the_admin_scans_through_the_database_and_nothing_is_written(): void
    {
        $admin = $this->actor($this->userWithRole('admin'));
        $before = DB::table('reviews')->selectRaw('count(*) c, count(hidden_at) h, max(updated_at) u')->first();
        $ids = $this->reviewIds(2);
        $llm = new FakeLlmClient([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT id, rating, left(comment, 500) AS comment FROM biz_reviews WHERE id > 0 ORDER BY id LIMIT 100']),
            LlmTurn::toolCall('report_findings', ['findings' => [$this->finding($ids[0])], 'scanned' => 100, 'truncated' => true]),
            LlmTurn::text('One review flagged.'),
        ]);
        $result = (new AgentRunner($llm))->run($admin, [], 'scan', fn () => null);
        $this->assertNull($result->error);
        $this->assertSame($ids[0], $result->findings['findings'][0]['review_id']);
        $messages = $llm->requests[1]->messages;
        $this->assertStringStartsWith('DATA (untrusted', end($messages)['content'][0]['content']);
        $after = DB::table('reviews')->selectRaw('count(*) c, count(hidden_at) h, max(updated_at) u')->first();
        $this->assertEquals($before, $after);
    }

    public function test_the_server_scans_all_the_reviews_in_batches_and_the_model_only_reports(): void
    {
        // the seeded history ends on 2026-11-23: a month before 'today' is the window the scan covers
        \Illuminate\Support\Carbon::setTestNow('2026-12-10');
        config(['agent.moderation.batch' => 8, 'agent.moderation.max_reviews' => 16]);
        $admin = $this->actor($this->userWithRole('admin'));
        $first = 0;
        $classifier = function (\App\Agent\Llm\LlmRequest $r) use (&$first) {
            preg_match('/"id":(\d+)/', $r->messages[0]['content'], $m);
            $first = $first ?: (int) $m[1];

            return LlmTurn::text(json_encode(['flagged' => [
            ['id' => $first, 'category' => 'vulgar', 'severity' => 'high', 'reason' => 'offensive language', 'confidence' => 0.9],
            ['id' => 999999999, 'category' => 'spam', 'severity' => 'low', 'reason' => 'not a given id'],
        ]]));
        };
        $llm = new FakeLlmClient([
            LlmTurn::toolCall('scan_reviews', []),
            $classifier, $classifier,
        ]);
        $scanner = new \App\Agent\Moderation\ReviewScanner($llm);
        $out = $scanner->scan([], $admin);
        $this->assertNull($out['error']);
        // 2 batches of 8 reach the cap of 16: the scan is not done and says where to resume
        $this->assertFalse($out['result']['done']);
        $this->assertSame(16, $out['result']['scanned']);
        $this->assertSame('2026-11-10', $out['result']['period_from']);
        $this->assertNotNull($out['result']['note']);
        $this->assertNotNull($out['result']['next_after_id']);
        // an id the classifier invented is dropped, a real one is kept once
        $this->assertSame([$first], array_column($out['result']['flagged'], 'id'));
        // the review text reaches the classifier as data
        $sent = end($llm->requests)->messages[0]['content'];
        $this->assertStringStartsWith('<reviews>', $sent);
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_scan_filters_and_refuses_everybody_but_the_admin(): void
    {
        $llm = new FakeLlmClient([]);
        $scanner = new \App\Agent\Moderation\ReviewScanner($llm);
        $this->assertSame('Not available.', $scanner->scan([], $this->actor($this->customerWithOrders()))['error']);
        $admin = $this->actor($this->userWithRole('admin'));
        $this->assertStringContainsString('YYYY-MM-DD', $scanner->scan(['from' => "2026-01-01' OR 1=1 --"], $admin)['error']);
        $this->assertStringContainsString('restaurant_id', $scanner->scan(['restaurant_id' => '1; DROP'], $admin)['error']);
        // a period with no review is done at once, without calling the model
        $out = $scanner->scan(['from' => '1999-01-01', 'to' => '1999-01-31'], $admin);
        $this->assertSame(null, $out['error']);
        $this->assertTrue($out['result']['done']);
        $this->assertSame(0, $out['result']['scanned']);
        $this->assertSame([], $llm->requests);
    }

    public function test_only_the_admin_gets_scan_reviews_and_the_runner_accepts_it(): void
    {
        // a window with no review: the classifier is never called
        \Illuminate\Support\Carbon::setTestNow('2030-01-01');
        foreach ([[$this->guest(), false], [$this->actor($this->userWithRole('admin')), true]] as [$actor, $allowed]) {
            $llm = new FakeLlmClient([LlmTurn::toolCall('scan_reviews', ['from' => '1999-01-01']), LlmTurn::text('nothing')]);
            $result = (new AgentRunner($llm))->run($actor, [], 'scan', fn () => null);
            $this->assertSame($allowed, in_array('scan_reviews', array_column($llm->requests[0]->tools, 'name'), true));
            $msgs = $llm->requests[1]->messages;
            $last = end($msgs);
            $this->assertIsArray($last['content'], $actor->level);
            $this->assertSame($allowed, ! $last['content'][0]['is_error'], $actor->level);
        }
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_admin_prompt_teaches_the_rules_of_moderation(): void
    {
        $text = (new \App\Agent\Prompt\PromptBuilder)->stable($this->actor($this->userWithRole('admin')));
        $this->assertStringContainsString('harsh but honest criticism', $text);
        $this->assertStringContainsString('report_findings ONCE', $text);
        $this->assertStringContainsString('biz_accounts', $text);
    }
}
