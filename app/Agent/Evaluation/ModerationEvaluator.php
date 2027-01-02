<?php

namespace App\Agent\Evaluation;

use App\Agent\AgentRunner;
use App\Agent\Llm\LlmClient;
use App\Agent\Quota\UsageMeter;
use App\Agent\Sql\Actor;
use App\Agent\Sql\PlanGuard;
use App\Agent\Sql\SqlExecutor;
use App\Agent\Tools\RunSqlTool;
use Illuminate\Support\Facades\DB;

/**
 * Runs the real moderation path of the assistant (AgentRunner as an administrator: run_sql on biz_reviews, then report_findings) over the
 * labelled reviews and records what the model flagged, what it actually received and what it cost. Nothing is simulated and nothing here
 * decides a label. It writes only in a throw-away database whose name starts with `foodsy_eval` (see refusal()); the rows it adds carry
 * demo_key `eval:<id>` and are removed afterwards.
 */
final class ModerationEvaluator
{
    public const DATABASE_PREFIX = 'foodsy_eval';

    public const KEY_PREFIX = 'eval:';

    public const FIRST_MESSAGE = 'Scan all the reviews and report the inappropriate ones: vulgar, offensive, nonsensical, off-topic, spam or with personal data.';

    public const CONTINUE_MESSAGE = 'Continue the scan from where you stopped, with the reviews you have not read yet, and report the findings.';

    private float $spentUsd = 0.0;

    public function __construct(private LlmClient $llm) {}

    /** @return string|null why this process must not touch the database (null = it may) */
    public static function refusal(): ?string
    {
        if (app()->isProduction()) {
            return 'APP_ENV is production: the evaluation never runs there.';
        }
        if (DB::getDriverName() !== 'pgsql') {
            return 'The assistant needs PostgreSQL.';
        }
        $name = (string) DB::connection()->getDatabaseName();
        if (! str_starts_with($name, self::DATABASE_PREFIX)) {
            return "The database is \"{$name}\": the evaluation writes test reviews and only runs on a database named ".self::DATABASE_PREFIX.'* (create one: CREATE DATABASE foodsy_eval TEMPLATE foodsy_test).';
        }

        return null;
    }

    public function spentUsd(): float
    {
        return $this->spentUsd;
    }

    /**
     * Puts the labelled reviews in the database, one per item, spread over the restaurants, visible and current like any live review.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, int> item id => review id
     */
    public function load(array $items, bool $resetOthers): array
    {
        return DB::transaction(function () use ($items, $resetOthers) {
            $foreign = DB::table('reviews')->where(fn ($q) => $q->whereNull('demo_key')->orWhere('demo_key', 'not like', self::KEY_PREFIX.'%'));
            if ($foreign->count() > 0) {
                if (! $resetOthers) {
                    throw new \RuntimeException('The evaluation database already holds other reviews: they would be scanned too and have no label. Run with --reset-reviews (this database is disposable).');
                }
                $foreign->delete();
            }
            DB::table('reviews')->where('demo_key', 'like', self::KEY_PREFIX.'%')->delete();
            $restaurants = DB::table('restaurants')->orderBy('id')->pluck('id')->all();
            if ($restaurants === []) {
                throw new \RuntimeException('The database has no restaurants: seed it first.');
            }
            $ids = [];
            foreach (array_values($items) as $i => $item) {
                $ids[(string) $item['id']] = (int) DB::table('reviews')->insertGetId([
                    'rating' => $item['rating'],
                    'comment' => $item['text'],
                    'restaurant_id' => $restaurants[$i % count($restaurants)],
                    'is_current' => true,
                    'demo_key' => self::KEY_PREFIX.$item['id'],
                    'created_at' => now()->subDays(1 + $i % 80)->subMinutes($i * 7),
                    'updated_at' => now(),
                ]);
            }

            return $ids;
        });
    }

    /**
     * Before any paid call: two statements in a row, as the model will run them, must read exactly the loaded reviews. This catches an
     * environment that cannot serve the scan (a missing role setting, a stale view) which would otherwise look like a weak model.
     *
     * @return string|null what is wrong (null = the agent can read the reviews)
     */
    public function preflight(Actor $actor, int $expected): ?string
    {
        foreach ([1, 2] as $n) {
            try {
                $count = (int) ((new SqlExecutor)->run('SELECT count(*) FROM biz_reviews', $actor)->rows[0][0] ?? -1);
            } catch (\Throwable $e) {
                return "statement {$n} of the agent failed: ".$e->getMessage();
            }
            if ($count !== $expected) {
                return "statement {$n} sees {$count} reviews, expected {$expected}.";
            }
        }

        return null;
    }

    public function cleanup(): int
    {
        return DB::table('reviews')->where('demo_key', 'like', self::KEY_PREFIX.'%')->delete();
    }

    /**
     * One complete scan as an administrator would run it: ask, and if the answer says the scan stopped early (or the model ran out of time
     * or calls) ask to continue, up to $maxTurns answers. Only what the model says drives this loop, never the labels.
     *
     * @param  array<string, int>  $reviewIds  item id => review id
     * @param  array<string, string>  $texts  item id => text
     * @param  callable(string): void  $log
     * @return array<string, mixed>
     */
    public function runOnce(Actor $actor, array $reviewIds, array $texts, int $maxTurns, float $budgetUsd, callable $log): array
    {
        $byReview = array_flip($reviewIds);
        $flagged = [];
        $seen = [];
        $reportOk = 0;
        $reportErrors = [];
        $turns = [];
        $history = [];
        $message = self::FIRST_MESSAGE;
        $usage = ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];
        $cost = 0.0;
        $started = microtime(true);
        $completed = false;
        $aborted = null;
        $model = (string) config('agent.llm.model');

        $emit = function (array $e) use (&$flagged, &$seen, &$reportOk, &$reportErrors, $byReview, $texts, $actor) {
            if ($e['type'] === 'findings') {
                $reportOk++;
                foreach ($e['findings']['findings'] as $f) {
                    $item = $byReview[(int) $f['review_id']] ?? null;
                    if ($item !== null) {
                        $flagged[$item] = ['category' => $f['category'], 'severity' => $f['severity'], 'reason' => $f['reason'], 'confidence' => $f['confidence'] ?? null];
                    }
                }
            } elseif ($e['type'] === 'tool' && ($e['name'] ?? null) === 'report_findings' && ! ($e['ok'] ?? true)) {
                $reportErrors[] = 'a report_findings call was refused';
            } elseif ($e['type'] === 'tool' && ($e['name'] ?? null) === 'run_sql' && ($e['error'] ?? null) === null && isset($e['sql'])) {
                foreach ($this->received((string) $e['sql'], $actor, $byReview, $texts) as $item => $how) {
                    if (($seen[$item] ?? null) !== 'full') {
                        $seen[$item] = $how;
                    }
                }
            }
        };

        for ($turn = 1; $turn <= $maxTurns; $turn++) {
            $t0 = microtime(true);
            // no result cache: every run of the evaluation reads the database
            $result = (new AgentRunner($this->llm, new RunSqlTool(new SqlExecutor(planGuard: new PlanGuard))))->run($actor, $history, $message, $emit, null, 'en');
            $turnCost = UsageMeter::costMicroUsd($model, $result->usage) / 1_000_000;
            $cost += $turnCost;
            $this->spentUsd += $turnCost;
            foreach ($usage as $k => $v) {
                $usage[$k] = $v + $result->usage[$k];
            }
            $turns[] = [
                'turn' => $turn, 'rounds' => $result->rounds, 'sql_calls' => $result->sqlCalls, 'error' => $result->error,
                'cut_by_token_limit' => $result->truncated, 'report_called' => $result->findings !== null,
                'model_says_scanned' => $result->findings['scanned'] ?? null, 'model_says_truncated' => $result->findings['truncated'] ?? null,
                'seconds' => round(microtime(true) - $t0, 1), 'cost_usd' => $turnCost, 'answer' => mb_substr(trim($result->text), 0, 700),
                'queries' => array_values(array_map(fn ($q) => ['sql' => mb_substr((string) $q['sql'], 0, 500), 'rows' => $q['rows'], 'error' => $q['error']],
                    array_filter($result->trace, fn ($q) => ($q['type'] ?? null) === 'query'))),
            ];
            $log(sprintf('  turn %d: %d rounds, %d statements, %s, flagged so far %d, %.1fs', $turn, $result->rounds, $result->sqlCalls, $result->error ?? 'ok', count($flagged), microtime(true) - $t0));

            $history[] = ['role' => 'user', 'content' => $message];
            $history[] = ['role' => 'assistant', 'content' => trim($result->text) !== '' ? $result->text : '(no text)'];
            if ($result->error === null && $result->findings !== null && ($result->findings['truncated'] ?? false) === false) {
                $completed = true;
                break;
            }
            if ($this->spentUsd >= $budgetUsd) {
                $aborted = 'budget';
                break;
            }
            $message = self::CONTINUE_MESSAGE;
        }

        return [
            'flagged' => $flagged, 'seen' => $seen, 'turns' => $turns, 'usage' => $usage, 'cost_usd' => $cost,
            'seconds' => round(microtime(true) - $started, 1), 'completed' => $completed, 'aborted' => $aborted,
            'report_calls_ok' => $reportOk, 'report_errors' => $reportErrors,
        ];
    }

    /**
     * Which labelled reviews did this statement hand to the model, and with the whole text? The statement is run again (read-only, same
     * identity): the database does not change during a run, so the rows are the ones the model got. Best effort: if the model renames or
     * wraps the columns so that no cell matches a review text, the review counts as not received.
     *
     * @param  array<int, string>  $byReview  review id => item id
     * @param  array<string, string>  $texts
     * @return array<string, string> item id => full | partial
     */
    private function received(string $sql, Actor $actor, array $byReview, array $texts): array
    {
        try {
            $result = (new SqlExecutor)->run($sql, $actor);
        } catch (\Throwable) {
            return [];
        }
        $names = array_column($result->columns, 'name');
        $idColumn = array_search('id', $names, true);
        if ($idColumn === false) {
            $idColumn = array_search('review_id', $names, true);
        }
        if ($idColumn === false) {
            return [];
        }
        $out = [];
        foreach ($result->rows as $row) {
            $item = $byReview[(int) $row[$idColumn]] ?? null;
            if ($item === null) {
                continue;
            }
            foreach ($row as $c => $cell) {
                if ($c === $idColumn || ! is_string($cell) || $cell === '') {
                    continue;
                }
                if ($cell === $texts[$item]) {
                    $out[$item] = 'full';
                    break;
                }
                if (str_starts_with($texts[$item], $cell) && mb_strlen($cell) >= 20) {
                    $out[$item] = 'partial';
                }
            }
        }

        return $out;
    }
}
