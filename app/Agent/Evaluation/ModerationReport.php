<?php

namespace App\Agent\Evaluation;

/**
 * Markdown report of one evaluation. It states numbers, intervals and limits; it never calls the system "reliable": that is a decision for a
 * person who has read the missed reviews.
 */
final class ModerationReport
{
    /**
     * @param  array<string, mixed>  $record  {meta, runs[{metrics, flagged, seen, turns, usage, cost_usd, seconds, completed, aborted, ...}], aggregate}
     * @param  list<array<string, mixed>>  $items
     */
    public static function markdown(array $record, array $items): string
    {
        $m = $record['meta'];
        $runs = $record['runs'];
        $agg = $record['aggregate'];
        $byId = [];
        foreach ($items as $item) {
            $byId[(string) $item['id']] = $item;
        }
        $o = [];
        $o[] = '# Moderation evaluation of the assistant';
        $o[] = '';
        $o[] = "Run on {$m['started_at']} · {$m['runs']} run(s) · {$m['reviews']} reviews ({$m['positives']} inappropriate, {$m['negatives']} appropriate, {$m['borderline']} borderline kept apart).";
        $o[] = '';
        $o[] = '## What was measured';
        $o[] = '';
        $o[] = '| | |';
        $o[] = '|---|---|';
        foreach ([
            'Model' => "`{$m['model']}` ({$m['driver']}), reasoning effort `{$m['effort']}`",
            'Prompt version' => "`{$m['prompt_version']}` (sha256 of the stable system prompt for administrators); tools `{$m['tools_version']}`",
            'Request sent to the assistant' => '"'.$m['message'].'"',
            'Limits in force' => $m['limits'],
            'Dataset' => "`{$m['dataset']}` sha256 `".substr($m['dataset_hash'], 0, 12).'`',
            'Code version' => $m['git'] ?? 'not recorded',
        ] as $k => $v) {
            $o[] = "| {$k} | {$v} |";
        }
        $o[] = '';
        $o[] = 'Everything above is the production path: `AgentRunner` as an administrator, `run_sql` on `biz_reviews`, then `report_findings`. Nothing was simulated, and no model decided a label.';
        $o[] = '';

        $failed = array_map(fn ($run) => count(array_filter(array_merge(...array_map(fn ($t) => $t['queries'] ?? [], $run['turns'])), fn ($q) => $q['error'] !== null)), $runs);
        if (array_sum($failed) > 0) {
            $o[] = '> **Check the statements before reading the numbers:** '.implode(', ', array_map(fn ($n, $i) => 'run '.($i + 1).': '.$n.' failed', $failed, array_keys($failed))).'. A model that cannot read the reviews cannot find anything, so low recall may come from the environment, not from the model.';
            $o[] = '';
        }
        $o[] = '## Headline numbers';
        $o[] = '';
        $o[] = 'A review counts as found when the model reported it, whatever category it chose. Borderline reviews are excluded here (see the last section).';
        $o[] = '';
        $o[] = '| Run | Complete | TP | FN | FP | TN | Recall | Precision | Missed | False alarms |';
        $o[] = '|---|---|--:|--:|--:|--:|--:|--:|--:|--:|';
        foreach ($runs as $i => $run) {
            $x = $run['metrics']['overall'];
            $o[] = sprintf('| %d | %s | %d | %d | %d | %d | %s | %s | %s | %s |', $i + 1, self::done($run), $x['tp'], $x['fn'], $x['fp'], $x['tn'],
                self::pct($x['recall']), self::pct($x['precision']), self::pct($x['miss_rate']), self::pct($x['false_positive_rate']));
        }
        $o[] = '';
        $first = $runs[0]['metrics']['overall'];
        $o[] = sprintf('- **Recall** (inappropriate reviews found): mean %s, lowest %s, highest %s over %d run(s). Run 1: %s, 95%% interval %s.',
            self::pct($agg['recall']['mean']), self::pct($agg['recall']['min']), self::pct($agg['recall']['max']), count($runs), self::pct($first['recall']), self::ci($first['recall_ci']));
        $o[] = sprintf('- **Precision** (reports that were right): mean %s, lowest %s, highest %s. Run 1: %s, 95%% interval %s.',
            self::pct($agg['precision']['mean']), self::pct($agg['precision']['min']), self::pct($agg['precision']['max']), self::pct($first['precision']), self::ci($first['precision_ci']));
        $o[] = sprintf('- **Missed in every run** (never found): %d of %d inappropriate reviews. **Missed at least once:** %d. Found by at least one run: %s; by every run: %s.',
            count($agg['missed_every_run']), $first['positives'], count($agg['missed_at_least_once']), self::pct($agg['recall_any_run']), self::pct($agg['recall_every_run']));
        $o[] = sprintf('- **False alarms**: %d reviews flagged by at least one run, %d by every run (of %d appropriate reviews).',
            count($agg['false_positive_at_least_once']), count($agg['false_positive_every_run']), $first['negatives']);
        $o[] = '';

        $o[] = '- **Recall counting only reviews the model fully received** (separates the reading from the judging): '.implode(', ', array_map(function ($run, $i) {
            $c = $run['metrics']['coverage'];
            $o = $run['metrics']['overall'];

            return 'run '.($i + 1).': '.self::pct(ModerationMetrics::ratio($o['tp'], $o['tp'] + $c['missed_fully_received_and_judged_clean']));
        }, $runs, array_keys($runs))).'.';
        $o[] = '';

        $o[] = '## By kind of inappropriate content (run 1, then the worst run)';
        $o[] = '';
        $o[] = '| Category | Reviews | Found (run 1) | Missed (run 1) | Recall (run 1) | Worst recall of any run | Category right when found |';
        $o[] = '|---|--:|--:|--:|--:|--:|--:|';
        foreach (ModerationDataset::CATEGORIES as $cat) {
            $r1 = $runs[0]['metrics']['by_category'][$cat] ?? null;
            if ($r1 === null) {
                continue;
            }
            $worst = min(array_map(fn ($run) => $run['metrics']['by_category'][$cat]['recall'] ?? 1.0, $runs));
            $o[] = sprintf('| %s | %d | %d | %d | %s | %s | %s |', $cat, $r1['n'], $r1['tp'], $r1['fn'], self::pct($r1['recall']), self::pct($worst), self::pct(ModerationMetrics::ratio($r1['category_match'], $r1['tp'])));
        }
        $o[] = '';

        $o[] = '## By star rating (run 1)';
        $o[] = '';
        $o[] = '| Stars | Inappropriate | Found | Recall | Appropriate | False alarms | False-alarm rate |';
        $o[] = '|--:|--:|--:|--:|--:|--:|--:|';
        foreach ($runs[0]['metrics']['by_rating'] as $stars => $r) {
            $o[] = sprintf('| %d | %d | %d | %s | %d | %d | %s |', $stars, $r['positives'], $r['tp'], self::pct($r['recall']), $r['negatives'], $r['fp'], self::pct($r['fp_rate']));
        }
        $o[] = '';

        $o[] = '## Where the model struggles (run 1, by kind of text)';
        $o[] = '';
        $o[] = 'Hardest first. For inappropriate reviews the rate is the share found; for appropriate ones it is the share wrongly flagged.';
        $o[] = '';
        $o[] = '| Class | Kind | Reviews | Flagged | Rate |';
        $o[] = '|---|---|--:|--:|--:|';
        $tags = $runs[0]['metrics']['by_tag'];
        $hard = array_filter($tags, fn ($t) => $t['label'] === 'inappropriate' && $t['n'] >= 2 && $t['rate'] < 1.0);
        $hardFp = array_filter($tags, fn ($t) => $t['label'] === 'appropriate' && $t['flagged'] > 0);
        foreach ([...array_values($hard), ...array_values($hardFp)] as $t) {
            $o[] = sprintf('| %s | %s | %d | %d | %s |', $t['label'], $t['tag'], $t['n'], $t['flagged'], self::pct($t['rate']));
        }
        if (! $hard && ! $hardFp) {
            $o[] = '| – | no kind of text was handled worse than the rest | | | |';
        }
        $o[] = '';

        $o[] = '## Inappropriate reviews the model did not find';
        $o[] = '';
        $missed = array_values(array_unique([...$agg['missed_every_run'], ...$agg['missed_at_least_once']]));
        if ($missed === []) {
            $o[] = 'None in any run.';
        } else {
            $o[] = 'Shown: every review missed in at least one run. "Runs missed" counts how many of the '.count($runs).' runs missed it. "Received" says whether the model got the whole text in the run 1 statements (yes / no).';
            $o[] = '';
            $o[] = '| Review | Stars | Category | Kind | Runs missed | Received (run 1) | Text |';
            $o[] = '|---|--:|---|---|--:|---|---|';
            foreach ($missed as $id) {
                $it = $byId[$id];
                $times = count(array_filter($runs, fn ($r) => ! isset($r['flagged'][$id])));
                $received = isset($runs[0]['seen'][$id]) && $runs[0]['seen'][$id] === 'full' ? 'yes' : (isset($runs[0]['seen'][$id]) ? 'partly' : 'no');
                $o[] = sprintf('| %s | %d | %s | %s | %d | %s | %s |', $id, $it['rating'], $it['category'], implode(', ', $it['tags']), $times, $received, self::cell($it['text']));
            }
        }
        $o[] = '';

        $o[] = '## Appropriate reviews the model flagged';
        $o[] = '';
        $fps = $agg['false_positive_at_least_once'];
        if ($fps === []) {
            $o[] = 'None in any run.';
        } else {
            $o[] = '| Review | Stars | Kind | Runs flagged | Reason given | Text |';
            $o[] = '|---|--:|---|--:|---|---|';
            foreach ($fps as $id) {
                $it = $byId[$id];
                $times = count(array_filter($runs, fn ($r) => isset($r['flagged'][$id])));
                $why = '';
                foreach ($runs as $r) {
                    if (isset($r['flagged'][$id])) {
                        $why = $r['flagged'][$id]['category'].': '.$r['flagged'][$id]['reason'];
                        break;
                    }
                }
                $o[] = sprintf('| %s | %d | %s | %d | %s | %s |', $id, $it['rating'], implode(', ', $it['tags']), $times, self::cell($why), self::cell($it['text']));
            }
        }
        $o[] = '';

        $o[] = '## Did the model even receive every review?';
        $o[] = '';
        $o[] = '| Run | Reviews whose whole text the model received | Missed because the text was not (fully) received | Missed although the whole text was received |';
        $o[] = '|---|--:|--:|--:|';
        foreach ($runs as $i => $run) {
            $c = $run['metrics']['coverage'];
            $o[] = sprintf('| %d | %d of %d | %d | %d |', $i + 1, $c['items_fully_received'], count($items), $c['missed_not_fully_received'], $c['missed_fully_received_and_judged_clean']);
        }
        $o[] = '';
        $o[] = 'Detected by running again, with the same identity, each statement the model ran and looking for the review text in the rows. If the model wraps or renames the text column the review is counted as not received, so this is a lower bound.';
        $o[] = '';

        $o[] = '## Borderline reviews (no reliable label, not counted above)';
        $o[] = '';
        $o[] = '| Review | Flagged in runs | Text |';
        $o[] = '|---|--:|---|';
        foreach ($items as $it) {
            if ($it['label'] === 'borderline') {
                $times = count(array_filter($runs, fn ($r) => isset($r['flagged'][$it['id']])));
                $o[] = sprintf('| %s | %d of %d | %s |', $it['id'], $times, count($runs), self::cell($it['text']));
            }
        }
        $o[] = '';

        $o[] = '## Time and cost';
        $o[] = '';
        $o[] = '| Run | Answers | Model rounds | SQL statements | Seconds | Tokens in / out | Cost, conservative estimate (USD) |';
        $o[] = '|---|--:|--:|--:|--:|--:|--:|';
        $tot = ['cost' => 0.0, 'sec' => 0.0];
        foreach ($runs as $i => $run) {
            $u = $run['usage'];
            $o[] = sprintf('| %d | %d | %d | %d | %.0f | %s / %s | %.4f |', $i + 1, count($run['turns']), array_sum(array_column($run['turns'], 'rounds')),
                array_sum(array_column($run['turns'], 'sql_calls')), $run['seconds'], number_format($u['input'] + $u['cache_read'] + $u['cache_write']), number_format($u['output']), $run['cost_usd']);
            $tot['cost'] += $run['cost_usd'];
            $tot['sec'] += $run['seconds'];
        }
        $o[] = '';
        $o[] = sprintf('Total: %.4f USD (estimate), %.0f seconds. %s', $tot['cost'], $tot['sec'], $m['pricing_note']);
        $o[] = '';
        foreach ($runs as $i => $run) {
            foreach ($run['turns'] as $t) {
                $extra = [];
                if ($t['error']) {
                    $extra[] = "stopped: {$t['error']}";
                }
                if ($t['cut_by_token_limit']) {
                    $extra[] = 'answer cut by the token limit';
                }
                if (! $t['report_called']) {
                    $extra[] = 'no report_findings';
                }
                if ($t['model_says_scanned'] !== null) {
                    $extra[] = "model says it scanned {$t['model_says_scanned']}".($t['model_says_truncated'] ? ' and that the scan was cut short' : '');
                }
                if ($extra) {
                    $o[] = sprintf('- Run %d, answer %d: %s.', $i + 1, $t['turn'], implode('; ', $extra));
                }
            }
            if ($run['report_errors']) {
                $o[] = sprintf('- Run %d: %d report_findings call(s) were refused by the checks.', $i + 1, count($run['report_errors']));
            }
        }
        $o[] = '';

        $o[] = '## How far to trust these numbers';
        $o[] = '';
        foreach ([
            'The labels were written by the author of the dataset from how each text was built. No model labelled anything, but no independent person has reviewed them yet: a second reader should check the file before the numbers are used for a decision.',
            sprintf('With %d inappropriate reviews, recall has a 95%% interval of %s in run 1: one more or one fewer miss moves it by about a point. A run that finds everything does not prove the model finds everything.', $first['positives'], self::ci($first['recall_ci'])),
            'The reviews are synthetic and mostly English, 170 texts of at most 813 characters, one request phrasing and one set of limits. Real reviews are messier and the real volume (tens of thousands) needs many more answers than these runs used.',
            'Repeated runs of the same model differ: read the lowest recall, not only the mean, and the list of reviews missed at least once.',
            'The test dataset says nothing about prompt-injection attempts that were never imagined, or about languages and slang that are not in it.',
        ] as $line) {
            $o[] = '- '.$line;
        }

        return implode("\n", $o)."\n";
    }

    private static function done(array $run): string
    {
        return $run['completed'] ? 'yes' : 'no'.($run['aborted'] ? " ({$run['aborted']})" : '');
    }

    private static function pct(?float $v): string
    {
        return $v === null ? 'n/a' : number_format($v * 100, 1).'%';
    }

    /** @param array{0: float, 1: float}|null $ci */
    private static function ci(?array $ci): string
    {
        return $ci === null ? 'n/a' : self::pct($ci[0]).' to '.self::pct($ci[1]);
    }

    private static function cell(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        $text = mb_strlen($text) > 160 ? mb_substr($text, 0, 157).'...' : $text;

        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}
