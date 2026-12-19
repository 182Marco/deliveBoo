<?php

namespace App\Console\Commands\Agent;

use App\Agent\Evaluation\ModerationDataset;
use App\Agent\Evaluation\ModerationEvaluator;
use App\Agent\Evaluation\ModerationMetrics;
use App\Agent\Evaluation\ModerationReport;
use App\Agent\Llm\LlmClient;
use App\Agent\Prompt\PromptBuilder;
use App\Agent\Quota\UsageMeter;
use App\Agent\Sql\Actor;
use App\Agent\Tools\ReportFindingsTool;
use App\Agent\Tools\RunSqlTool;
use App\User;
use Illuminate\Console\Command;

// How many inappropriate reviews does the real model miss? Runs the production moderation path with the real model over the labelled
// reviews of tests/fixtures/moderation-eval.json. It costs money and is not part of the test suite: without --execute it only validates the
// labels and prints the plan. It writes test reviews, so it only runs on a disposable database named foodsy_eval*.
class AgentEvalModeration extends Command
{
    protected $signature = 'foodsy:agent:eval-moderation
        {--execute : really call the model (costs money); without it only the dataset is validated and the plan shown}
        {--runs=3 : repetitions of the whole scan (the model is not deterministic)}
        {--max-turns=4 : answers per scan: after an incomplete answer the administrator asks to continue}
        {--max-cost=3 : stop before starting a turn when the estimated spend reaches this many USD}
        {--dataset= : path of the labelled dataset (default tests/fixtures/moderation-eval.json)}
        {--reset-reviews : delete the reviews that are not part of the dataset (only ever in a foodsy_eval* database)}
        {--keep : leave the test reviews in the database}
        {--out= : directory for the report (default storage/app/evals)}';

    protected $description = 'Measure with the real model how many inappropriate reviews the moderation scan finds and misses (paid, never in CI)';

    public function handle(): int
    {
        $dataset = ModerationDataset::load($this->option('dataset') ?: null);
        $problems = $dataset->problems((int) config('reviews.comment_max', 1000));
        if ($problems) {
            foreach ($problems as $p) {
                $this->error($p);
            }
            $this->error('The labels cannot be trusted: nothing was run.');

            return self::FAILURE;
        }
        $scored = $dataset->scored();
        $positives = count(array_filter($scored, fn ($i) => $i['label'] === 'inappropriate'));
        $negatives = count($scored) - $positives;
        $runs = max(1, (int) $this->option('runs'));
        $this->info(sprintf('Dataset valid: %d reviews (%d inappropriate, %d appropriate, %d borderline kept apart), sha256 %s.',
            count($dataset->items), $positives, $negatives, count($dataset->items) - count($scored), substr($dataset->hash, 0, 12)));

        $model = (string) config('agent.llm.model');
        $driver = (string) config('agent.llm.driver');
        $this->line("Plan: {$runs} run(s) with model {$model} ({$driver}), up to ".(int) $this->option('max-turns').' answers each, stop at '.$this->option('max-cost').' USD.');
        if (! $this->option('execute')) {
            $this->warn('Dry run: the model was not called. Add --execute to run the evaluation for real.');

            return self::SUCCESS;
        }

        if ($why = ModerationEvaluator::refusal()) {
            $this->error($why);

            return self::FAILURE;
        }
        $key = $driver === 'openai' ? config('agent.llm.openai_key') : config('agent.llm.api_key');
        if (! $key) {
            $this->error("No API key for the driver \"{$driver}\".");

            return self::FAILURE;
        }
        $admin = User::where('role', User::ADMIN)->whereNull('banned_at')->orderBy('id')->first();
        if (! $admin) {
            $this->error('The database has no administrator to run the scan as.');

            return self::FAILURE;
        }
        $actor = Actor::forUser($admin);

        $evaluator = new ModerationEvaluator(app(LlmClient::class));
        $started = now();
        $texts = [];
        foreach ($dataset->items as $item) {
            $texts[(string) $item['id']] = $item['text'];
        }
        $budget = (float) $this->option('max-cost');
        $results = [];
        try {
            $reviewIds = $evaluator->load($dataset->items, (bool) $this->option('reset-reviews'));
            $this->line(count($reviewIds).' test reviews loaded.');
            if ($why = $evaluator->preflight($actor, count($reviewIds))) {
                $this->error("Preflight failed, no model call was made: {$why}");
                $this->error('Run `php artisan foodsy:agent:roles` and `foodsy:agent:install` on this database, then try again.');

                return self::FAILURE;
            }
            $this->line('Preflight ok: two consecutive statements read the loaded reviews.');
            for ($run = 1; $run <= $runs; $run++) {
                if ($evaluator->spentUsd() >= $budget) {
                    $this->warn("Budget reached: run {$run} and the following were not started.");
                    break;
                }
                $this->line("Run {$run} of {$runs}");
                $one = $evaluator->runOnce($actor, $reviewIds, $texts, (int) $this->option('max-turns'), $budget, fn ($l) => $this->line($l));
                $seenFull = array_fill_keys(array_keys(array_filter($one['seen'], fn ($v) => $v === 'full')), true);
                $one['metrics'] = ModerationMetrics::compute($dataset->items, $one['flagged'], $seenFull);
                $o = $one['metrics']['overall'];
                $this->line(sprintf('  recall %s, precision %s (TP %d, FN %d, FP %d, TN %d), %.4f USD', self::pct($o['recall']), self::pct($o['precision']), $o['tp'], $o['fn'], $o['fp'], $o['tn'], $one['cost_usd']));
                $results[] = $one;
            }
        } finally {
            if (! $this->option('keep')) {
                $this->line($evaluator->cleanup().' test reviews removed.');
            }
        }
        if ($results === []) {
            $this->error('No run completed.');

            return self::FAILURE;
        }

        $record = [
            'meta' => [
                'started_at' => $started->toDateTimeString().' UTC', 'runs' => count($results), 'reviews' => count($dataset->items),
                'positives' => $positives, 'negatives' => $negatives, 'borderline' => count($dataset->items) - count($scored),
                'model' => $model, 'driver' => $driver, 'effort' => (string) config('agent.llm.effort.admin').($driver === 'openai' && config('agent.llm.openai_reasoning_effort') !== 'auto' ? ' (forced '.config('agent.llm.openai_reasoning_effort').')' : ''),
                'prompt_version' => substr(hash('sha256', (new PromptBuilder)->stable($actor)), 0, 12),
                'tools_version' => substr(hash('sha256', json_encode([RunSqlTool::definition(), ReportFindingsTool::definition()])), 0, 12),
                'message' => ModerationEvaluator::FIRST_MESSAGE,
                'limits' => sprintf('%d rows and %d bytes per statement, %d statements, %d model rounds and %d s per answer, at most %d findings per report',
                    config('agent.sql.max_rows.admin'), config('agent.sql.max_result_bytes'), config('agent.sql.max_calls.admin'), config('agent.llm.max_rounds.admin'), config('agent.llm.max_seconds'), \App\Agent\Findings\FindingsResolver::MAX),
                'dataset' => ModerationDataset::PATH, 'dataset_hash' => $dataset->hash, 'git' => getenv('EVAL_GIT_SHA') ?: null,
                'pricing_note' => config("agent.pricing.{$model}") ? "Priced with the table row of {$model}." : "The model \"{$model}\" has no row in config/agent.php pricing: the dearest row (\"default\") is used, so this is an upper estimate, not the invoice. Tokens are exact.",
            ],
            'runs' => $results,
            'aggregate' => ModerationMetrics::aggregate($dataset->items, array_column($results, 'flagged')),
        ];
        $markdown = ModerationReport::markdown($record, $dataset->items);
        $dir = $this->option('out') ?: storage_path('app/evals');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stamp = $started->format('Ymd-His');
        file_put_contents("{$dir}/moderation-{$stamp}.md", $markdown);
        file_put_contents("{$dir}/moderation-{$stamp}.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->line('');
        $this->line($markdown);
        $this->info("Report: {$dir}/moderation-{$stamp}.md (and .json)");

        return self::SUCCESS;
    }

    private static function pct(?float $v): string
    {
        return $v === null ? 'n/a' : number_format($v * 100, 1).'%';
    }
}
