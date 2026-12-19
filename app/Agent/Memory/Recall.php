<?php

namespace App\Agent\Memory;

use App\Agent\Conversations\Visibility;
use App\AgentMessage;

/**
 * Short-term memory of a saved conversation: what the statements of earlier answers already read (ids, names, figures), kept compact
 * with the assistant message and handed back to the model as DATA in the next turn, so it does not query the same things again.
 * It goes only into the system prompt, never to the browser, and only for messages the account may still see (Visibility).
 */
final class Recall
{
    public const ROWS = 25;
    public const CELL = 120;
    public const SQL = 600;
    public const PER_ANSWER_BYTES = 6000;
    public const BLOCK_BYTES = 8000;
    public const MESSAGES = 3;

    /**
     * @param  array{columns: list<string>, rows: list<list<mixed>>, truncated: bool}  $data
     * @return array{sql: string, columns: list<string>, rows: list<list<mixed>>, truncated: bool, at: string}
     */
    public static function compact(string $sql, array $data): array
    {
        $rows = array_map(fn ($row) => array_map(fn ($cell) => is_string($cell) ? mb_substr($cell, 0, self::CELL) : $cell, array_values((array) $row)), array_slice($data['rows'], 0, self::ROWS));

        return [
            'sql' => mb_substr(trim(preg_replace('/\s+/', ' ', $sql)), 0, self::SQL),
            'columns' => $data['columns'],
            'rows' => $rows,
            'truncated' => $data['truncated'] || count($data['rows']) > self::ROWS,
            'at' => now()->format('Y-m-d H:i'),
        ];
    }

    /** keeps the entries of one answer inside the byte cap: the later statements win, they usually refine the earlier ones */
    public static function cap(array $entries): array
    {
        $kept = [];
        $bytes = 0;
        foreach (array_reverse($entries) as $entry) {
            $size = strlen(json_encode($entry, JSON_UNESCAPED_UNICODE));
            if ($bytes + $size > self::PER_ANSWER_BYTES) {
                continue;
            }
            $bytes += $size;
            array_unshift($kept, $entry);
        }

        return $kept;
    }

    /**
     * The text for the system prompt: the newest results first, inside BLOCK_BYTES. Empty when there is nothing to remember.
     *
     * @param  iterable<AgentMessage>  $messages  the stored messages of the conversation, oldest first
     */
    public static function block(iterable $messages, Visibility $visibility): string
    {
        $list = is_array($messages) ? $messages : iterator_to_array($messages, false);
        $lines = [];
        $bytes = 0;
        $used = 0;
        foreach (array_reverse($list) as $m) {
            if ($m->role !== 'assistant' || empty($m->recall) || ! $visibility->allows($m)) {
                continue;
            }
            if (++$used > self::MESSAGES) {
                break;
            }
            foreach (array_reverse($m->recall) as $entry) {
                $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                if ($bytes + strlen($line) > self::BLOCK_BYTES) {
                    break 2;
                }
                $bytes += strlen($line);
                $lines[] = $line;
            }
        }

        return implode("\n", array_reverse($lines));
    }
}
