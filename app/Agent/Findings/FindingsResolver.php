<?php

namespace App\Agent\Findings;

use Illuminate\Support\Facades\DB;

/**
 * Moderation findings of the assistant (admin only). The model names review ids and why; this class checks that every id is a real review
 * and rebuilds restaurant, stars and a short excerpt from the database. The assistant never hides anything: the card only links to the
 * backoffice, where a person decides (and the action is audited as usual).
 */
final class FindingsResolver
{
    public const CATEGORIES = ['vulgar', 'nonsense', 'off_topic', 'spam', 'personal_data', 'other'];

    public const SEVERITIES = ['low', 'medium', 'high'];

    public const MAX = 100;

    /**
     * @param  array<string, mixed>  $input  untrusted tool input
     * @return array{findings: array<string, mixed>|null, error: string|null}
     */
    public function resolve(array $input): array
    {
        $items = $input['findings'] ?? null;
        if (! is_array($items)) {
            return $this->fail('findings (a list, possibly empty) is required.');
        }
        if (count($items) > self::MAX) {
            return $this->fail('At most '.self::MAX.' findings per report: keep the clearest ones and say the scan was truncated.');
        }
        $clean = [];
        foreach ($items as $item) {
            $id = is_array($item) ? ($item['review_id'] ?? null) : null;
            $category = is_array($item) ? ($item['category'] ?? null) : null;
            $severity = is_array($item) ? ($item['severity'] ?? null) : null;
            if (! is_int($id) || ! in_array($category, self::CATEGORIES, true) || ! in_array($severity, self::SEVERITIES, true)) {
                return $this->fail('Each finding needs an integer review_id, a category ('.implode(', ', self::CATEGORIES).') and a severity ('.implode(', ', self::SEVERITIES).').');
            }
            $confidence = isset($item['confidence']) && is_numeric($item['confidence']) ? max(0.0, min(1.0, (float) $item['confidence'])) : null;
            $clean[$id] = ['review_id' => $id, 'category' => $category, 'severity' => $severity, 'confidence' => $confidence,
                'reason' => mb_substr(trim((string) ($item['reason'] ?? '')), 0, 160)];
        }

        $rows = DB::table('reviews as v')->leftJoin('restaurants as r', 'r.id', '=', 'v.restaurant_id')
            ->whereIn('v.id', array_keys($clean))->get(['v.id', 'v.restaurant_id', 'v.rating', 'v.comment', 'v.hidden_at', 'r.name as restaurant_name'])->keyBy('id');
        $unknown = array_values(array_diff(array_keys($clean), $rows->keys()->map(fn ($k) => (int) $k)->all()));
        if ($unknown !== []) {
            return $this->fail('These review ids do not exist: '.implode(', ', array_slice($unknown, 0, 10)).'. Use ids returned by run_sql.');
        }

        $findings = [];
        foreach ($clean as $id => $finding) {
            $row = $rows[$id];
            $findings[] = $finding + [
                'restaurant_id' => (int) $row->restaurant_id, 'restaurant_name' => $row->restaurant_name, 'rating' => (int) $row->rating,
                'excerpt' => mb_substr((string) $row->comment, 0, 160), 'hidden' => $row->hidden_at !== null,
            ];
        }
        $ids = array_keys($clean);

        return ['error' => null, 'findings' => [
            'version' => 1,
            'findings' => $findings,
            'scanned' => max(0, (int) ($input['scanned'] ?? 0)),
            'truncated' => (bool) ($input['truncated'] ?? false),
            // the backoffice filtered on exactly these reviews (a person decides there)
            'link' => $ids === [] ? null : '/platform/tables/reviews?ids='.implode(',', $ids),
        ]];
    }

    /** @return array{findings: null, error: string} */
    private function fail(string $message): array
    {
        return ['findings' => null, 'error' => $message];
    }
}
