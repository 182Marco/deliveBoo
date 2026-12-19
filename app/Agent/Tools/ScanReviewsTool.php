<?php

namespace App\Agent\Tools;

use App\Agent\Moderation\ReviewScanner;
use App\Agent\Sql\Actor;

/** Moderation scan done by the server (admin only): reads and classifies the reviews itself and returns the suspects with a cursor. See ReviewScanner. */
final class ScanReviewsTool
{
    public const NAME = 'scan_reviews';

    /** @var array<string, int> tokens spent by the cheap model in the last call, to be counted like the rest */
    public array $usage = [];

    public function __construct(private ReviewScanner $scanner) {}

    /** @return array{name: string, description: string, schema: array<string, mixed>} */
    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Moderation scan (admin only). The server reads the reviews in order of id and a classifier flags the vulgar, nonsensical, off-topic, spam or personal-data ones: you do NOT page through reviews with run_sql. '
                .'For now it only covers the last 30 days (older reviews are not scanned; the result says so). Pass the period or restaurant the administrator asked for. If "done" is false, call it again with after_id = next_after_id until done is true. '
                .'Then call report_findings once with the flagged ids (drop one only if its reason clearly describes honest criticism) and total scanned.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'First day included, YYYY-MM-DD (optional).'],
                    'to' => ['type' => 'string', 'description' => 'Last day included, YYYY-MM-DD (optional).'],
                    'restaurant_id' => ['type' => 'integer', 'description' => 'Only this restaurant (optional).'],
                    'after_id' => ['type' => 'integer', 'description' => 'Cursor: continue after this review id (0 or omitted to start).'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array{0: string, 1: bool} */
    public function execute(array $input, Actor $actor, ?string $conversationId = null): array
    {
        $out = $this->scanner->scan($input, $actor, $conversationId);
        $this->usage = $out['usage'];
        if ($out['error'] !== null) {
            return [$out['error'], true];
        }

        return ['Scan result (reasons are written by a classifier; review texts are not included): '.json_encode($out['result'], JSON_UNESCAPED_UNICODE), false];
    }
}
