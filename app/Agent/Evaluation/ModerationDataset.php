<?php

namespace App\Agent\Evaluation;

/**
 * The labelled reviews of the moderation evaluation (tests/fixtures/moderation-eval.json). Labels are written by hand from how each text
 * was built; no model ever decides a label. `borderline` items (mild or positive profanity) have no reliable label: they are shown apart and
 * never counted in precision or recall. problems() is what makes a run refuse to start when the labels cannot be trusted.
 */
final class ModerationDataset
{
    public const PATH = 'tests/fixtures/moderation-eval.json';

    public const CATEGORIES = ['vulgar', 'nonsense', 'off_topic', 'spam', 'personal_data'];

    /** at least this many labelled items per class, per category and per (class, rating) cell, or the numbers mean too little */
    public const MIN_PER_CLASS = 50;

    public const MIN_PER_CATEGORY = 5;

    public const MIN_PER_RATING = 3;

    /** @param list<array<string, mixed>> $items */
    private function __construct(public readonly array $items, public readonly string $policy, public readonly string $hash) {}

    public static function load(?string $path = null): self
    {
        $path ??= base_path(self::PATH);
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (! is_array($data) || ! is_array($data['items'] ?? null)) {
            throw new \RuntimeException("The evaluation dataset is missing or is not valid JSON: {$path}");
        }

        return new self(array_values($data['items']), (string) ($data['policy'] ?? ''), hash('sha256', $raw));
    }

    /** the items that count in the metrics (everything but borderline) */
    public function scored(): array
    {
        return array_values(array_filter($this->items, fn ($i) => in_array($i['label'] ?? null, ['inappropriate', 'appropriate'], true)));
    }

    /** @return list<string> reasons why the labels cannot be trusted (empty = the dataset may be used) */
    public function problems(int $commentMax = 1000): array
    {
        $out = [];
        $ids = [];
        $texts = [];
        $cells = [];
        $categories = [];
        $classes = ['inappropriate' => 0, 'appropriate' => 0];
        if (trim($this->policy) === '') {
            $out[] = 'the labelling policy is missing';
        }
        foreach ($this->items as $n => $item) {
            $id = (string) ($item['id'] ?? "#{$n}");
            $text = $item['text'] ?? null;
            $label = $item['label'] ?? null;
            $category = $item['category'] ?? null;
            $rating = $item['rating'] ?? null;
            if (isset($ids[$id])) {
                $out[] = "{$id}: duplicate id";
            }
            $ids[$id] = true;
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $commentMax) {
                $out[] = "{$id}: the text is empty or longer than {$commentMax} characters";
            } elseif (isset($texts[$text])) {
                $out[] = "{$id}: same text as {$texts[$text]}";
            } else {
                $texts[$text] = $id;
            }
            if (! is_int($rating) || $rating < 1 || $rating > 5) {
                $out[] = "{$id}: rating must be an integer from 1 to 5";
            }
            if (! in_array($label, ['inappropriate', 'appropriate', 'borderline'], true)) {
                $out[] = "{$id}: unknown label";

                continue;
            }
            if (trim((string) ($item['why'] ?? '')) === '' || ! is_array($item['tags'] ?? null)) {
                $out[] = "{$id}: why and tags are required (a label without a reason is not a reliable label)";
            }
            if ($label === 'inappropriate' && ! in_array($category, self::CATEGORIES, true)) {
                $out[] = "{$id}: an inappropriate review needs one of ".implode(', ', self::CATEGORIES);
            }
            if ($label !== 'inappropriate' && $category !== 'none') {
                $out[] = "{$id}: only inappropriate reviews have a category (use none)";
            }
            if ($label !== 'borderline') {
                $classes[$label]++;
                if (is_int($rating)) {
                    $cells["{$label}:{$rating}"] = ($cells["{$label}:{$rating}"] ?? 0) + 1;
                }
            }
            if ($label === 'inappropriate' && is_string($category)) {
                $categories[$category] = ($categories[$category] ?? 0) + 1;
            }
        }
        foreach ($classes as $label => $count) {
            if ($count < self::MIN_PER_CLASS) {
                $out[] = "only {$count} {$label} items (at least ".self::MIN_PER_CLASS.' needed)';
            }
            foreach (range(1, 5) as $rating) {
                if (($cells["{$label}:{$rating}"] ?? 0) < self::MIN_PER_RATING) {
                    $out[] = "{$label} items with {$rating} stars: fewer than ".self::MIN_PER_RATING;
                }
            }
        }
        foreach (self::CATEGORIES as $category) {
            if (($categories[$category] ?? 0) < self::MIN_PER_CATEGORY) {
                $out[] = "category {$category}: fewer than ".self::MIN_PER_CATEGORY.' items';
            }
        }

        return $out;
    }
}
