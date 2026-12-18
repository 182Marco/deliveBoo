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

    public function test_the_admin_prompt_teaches_the_rules_of_moderation(): void
    {
        $text = (new \App\Agent\Prompt\PromptBuilder)->stable($this->actor($this->userWithRole('admin')));
        $this->assertStringContainsString('harsh but honest criticism', $text);
        $this->assertStringContainsString('report_findings ONCE', $text);
        $this->assertStringContainsString('biz_accounts', $text);
    }
}
