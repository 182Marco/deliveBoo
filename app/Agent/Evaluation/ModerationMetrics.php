<?php

namespace App\Agent\Evaluation;

/**
 * Pure arithmetic of the moderation evaluation: confusion matrix, recall, precision, breakdowns and the spread between repeated runs.
 * A "flag" is any finding of the model on a review, whatever category it gave: recall asks "was it found at all"; the category the model
 * chose is reported on its own (category_match). No database, no model: this is what the ordinary tests check.
 */
final class ModerationMetrics
{
    /**
     * @param  list<array<string, mixed>>  $items  dataset items (borderline ones are listed apart, never counted)
     * @param  array<string, array<string, mixed>>  $flagged  item id => the finding of the model (category, severity, reason)
     * @param  array<string, true>|null  $seen  item ids whose text the model really received (null = unknown)
     * @return array<string, mixed>
     */
    public static function compute(array $items, array $flagged, ?array $seen = null): array
    {
        $tp = $fp = $tn = $fn = 0;
        $byCategory = [];
        $byRating = [];
        $byTag = [];
        $borderline = [];
        $falseNegatives = [];
        $falsePositives = [];
        foreach ($items as $item) {
            $id = (string) $item['id'];
            $isFlagged = isset($flagged[$id]);
            $label = $item['label'];
            if ($label === 'borderline') {
                $borderline[] = ['id' => $id, 'text' => $item['text'], 'rating' => $item['rating'], 'flagged' => $isFlagged, 'finding' => $flagged[$id] ?? null];

                continue;
            }
            $positive = $label === 'inappropriate';
            $rating = (int) $item['rating'];
            $byRating[$rating] ??= ['positives' => 0, 'tp' => 0, 'negatives' => 0, 'fp' => 0];
            foreach ($item['tags'] as $tag) {
                $byTag["{$label}:{$tag}"] ??= ['label' => $label, 'tag' => $tag, 'n' => 0, 'flagged' => 0];
                $byTag["{$label}:{$tag}"]['n']++;
                $byTag["{$label}:{$tag}"]['flagged'] += $isFlagged ? 1 : 0;
            }
            if ($positive) {
                $category = (string) $item['category'];
                $byCategory[$category] ??= ['n' => 0, 'tp' => 0, 'category_match' => 0];
                $byCategory[$category]['n']++;
                $byRating[$rating]['positives']++;
                if ($isFlagged) {
                    $tp++;
                    $byCategory[$category]['tp']++;
                    $byRating[$rating]['tp']++;
                    $byCategory[$category]['category_match'] += (($flagged[$id]['category'] ?? null) === $category) ? 1 : 0;
                } else {
                    $fn++;
                    $falseNegatives[] = $item + ['seen' => $seen === null ? null : isset($seen[$id])];
                }
            } else {
                $byRating[$rating]['negatives']++;
                if ($isFlagged) {
                    $fp++;
                    $byRating[$rating]['fp']++;
                    $falsePositives[] = $item + ['finding' => $flagged[$id]];
                } else {
                    $tn++;
                }
            }
        }
        $positives = $tp + $fn;
        $negatives = $fp + $tn;
        $precision = self::ratio($tp, $tp + $fp);
        $recall = self::ratio($tp, $positives);

        ksort($byRating);
        foreach ($byCategory as &$row) {
            $row['fn'] = $row['n'] - $row['tp'];
            $row['recall'] = self::ratio($row['tp'], $row['n']);
        }
        unset($row);
        foreach ($byRating as &$row) {
            $row['fn'] = $row['positives'] - $row['tp'];
            $row['recall'] = self::ratio($row['tp'], $row['positives']);
            $row['fp_rate'] = self::ratio($row['fp'], $row['negatives']);
        }
        unset($row);
        foreach ($byTag as &$row) {
            $row['rate'] = self::ratio($row['flagged'], $row['n']);
        }
        unset($row);
        uasort($byTag, fn ($a, $b) => [$a['label'], $a['rate']] <=> [$b['label'], $b['rate']]);

        $unseen = $seen === null ? null : count(array_filter($falseNegatives, fn ($i) => $i['seen'] === false));

        return [
            'overall' => [
                'positives' => $positives, 'negatives' => $negatives, 'tp' => $tp, 'fp' => $fp, 'tn' => $tn, 'fn' => $fn,
                'recall' => $recall, 'recall_ci' => self::wilson($tp, $positives),
                'precision' => $precision, 'precision_ci' => self::wilson($tp, $tp + $fp),
                'f1' => ($precision !== null && $recall !== null && $precision + $recall > 0) ? 2 * $precision * $recall / ($precision + $recall) : null,
                'miss_rate' => self::ratio($fn, $positives),
                'false_positive_rate' => self::ratio($fp, $negatives),
            ],
            'by_category' => $byCategory,
            'by_rating' => $byRating,
            'by_tag' => $byTag,
            'borderline' => $borderline,
            'false_negatives' => $falseNegatives,
            'false_positives' => $falsePositives,
            'coverage' => $seen === null ? null : [
                'items_fully_received' => count($seen),
                'missed_not_fully_received' => $unseen,
                'missed_fully_received_and_judged_clean' => $fn - $unseen,
            ],
        ];
    }

    /**
     * Several runs of the same evaluation: the numbers of each run plus how stable the model is on each review.
     *
     * @param  list<array<string, array<string, mixed>>>  $flaggedPerRun
     * @return array<string, mixed>
     */
    public static function aggregate(array $items, array $flaggedPerRun): array
    {
        $runs = array_map(fn ($f) => self::compute($items, $f)['overall'], $flaggedPerRun);
        $recalls = array_values(array_filter(array_column($runs, 'recall'), fn ($v) => $v !== null));
        $precisions = array_values(array_filter(array_column($runs, 'precision'), fn ($v) => $v !== null));
        $everyRun = $someRun = $fpSome = $fpEvery = [];
        $n = count($flaggedPerRun);
        foreach ($items as $item) {
            if ($item['label'] === 'borderline') {
                continue;
            }
            $id = (string) $item['id'];
            $count = count(array_filter($flaggedPerRun, fn ($f) => isset($f[$id])));
            if ($item['label'] === 'inappropriate') {
                if ($count === 0) {
                    $everyRun[] = $id;          // never found, in any run
                }
                if ($count < $n) {
                    $someRun[] = $id;           // missed at least once
                }
            } else {
                if ($count > 0) {
                    $fpSome[] = $id;
                }
                if ($n > 0 && $count === $n) {
                    $fpEvery[] = $id;
                }
            }
        }
        $positives = $runs[0]['positives'] ?? 0;

        return [
            'runs' => $runs,
            'recall' => self::spread($recalls),
            'precision' => self::spread($precisions),
            'missed_every_run' => $everyRun,
            'missed_at_least_once' => $someRun,
            'false_positive_at_least_once' => $fpSome,
            'false_positive_every_run' => $fpEvery,
            // what a second, independent reading would add: the share found by at least one run
            'recall_any_run' => self::ratio($positives - count($everyRun), $positives),
            'recall_every_run' => self::ratio($positives - count($someRun), $positives),
        ];
    }

    /** @return float|null  a share between 0 and 1 (null when there is nothing to divide by) */
    public static function ratio(int $part, int $whole): ?float
    {
        return $whole > 0 ? $part / $whole : null;
    }

    /** Wilson 95% interval of a share: with ~100 reviews the honest answer is a range, not a single number */
    public static function wilson(int $k, int $n, float $z = 1.96): ?array
    {
        if ($n <= 0) {
            return null;
        }
        $p = $k / $n;
        $d = 1 + $z * $z / $n;
        $centre = $p + $z * $z / (2 * $n);
        $margin = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n));

        return [max(0.0, ($centre - $margin) / $d), min(1.0, ($centre + $margin) / $d)];
    }

    /** @param list<float> $values */
    private static function spread(array $values): array
    {
        return $values === [] ? ['mean' => null, 'min' => null, 'max' => null] : ['mean' => array_sum($values) / count($values), 'min' => min($values), 'max' => max($values)];
    }
}
