<?php

namespace App\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;

/**
 * The one validator of the platform fee brackets and constraints (.claude/plans/PIANO_FEE_PIATTAFORMA.md, demo rationalisation).
 * Shared by the backoffice controller, the atomic save of a whole set, the preview and the assistant's simulations.
 *
 * Semantics (one for both kinds): a bracket is [from, to): the lower limit is INCLUDED, the upper limit is EXCLUDED and is the
 * lower limit of the next bracket. So "0–20 €" then "20–50 €" leaves no gap: an order of exactly 20 € pays the second bracket.
 * The last bracket has no upper limit. Amounts are euros (fixed) or the turnover of the restaurant in the month (progressive).
 *
 * Every error is structured: kind, row (1-based, in order of the amounts), code, message (translated, with the row and the value
 * to change) and blocks: "save" (the set cannot be stored) or "activate" (stored, but the model cannot be switched to it).
 * Warnings never block: they say what to check (monotonicity, a rate above the cap, a fee disproportionate to small orders).
 */
final class FeeConfigValidator
{
    public const BLOCKS_SAVE = 'save';

    public const BLOCKS_ACTIVATE = 'activate';

    public const BLOCKS_NONE = 'none';

    /**
     * Brackets of one kind: [['from' => float, 'to' => ?float, 'value' => float], …] in any order.
     *
     * @return list<array{kind: string, row: int, code: string, message: string, blocks: string}>
     */
    public static function bracketErrors(string $kind, array $brackets, bool $percent, bool $translate = true): array
    {
        if ($brackets === []) {
            return [self::error($kind, 1, 'empty', [], self::BLOCKS_SAVE, $translate)];
        }
        $brackets = self::sorted($brackets);
        $last = count($brackets) - 1;
        $errors = [];
        if ((float) $brackets[0]['from'] !== 0.0) {
            $errors[] = self::error($kind, 1, 'first_from_not_zero', ['from' => self::eur($brackets[0]['from'])], self::BLOCKS_SAVE, $translate, $brackets[0]['_i'], 'from_amount');
        }
        foreach ($brackets as $i => $b) {
            $row = $i + 1;
            $ok = $percent ? ($b['value'] >= 0 && $b['value'] <= 1) : $b['value'] >= 0;
            if (! $ok) {
                $errors[] = self::error($kind, $row, 'value_out_of_range', ['row' => $row, 'range' => $percent ? '0 – 100 %' : '0 – 1000 €'], self::BLOCKS_SAVE, $translate, $b['_i'], 'value');
            }
            if ($b['to'] !== null && $b['to'] <= $b['from']) {
                $errors[] = self::error($kind, $row, 'to_not_after_from', ['row' => $row, 'from' => self::eur($b['from'])], self::BLOCKS_SAVE, $translate, $b['_i'], 'to_amount');
            }
            if ($i === $last) {
                if ($b['to'] !== null) {
                    $errors[] = self::error($kind, $row, 'last_has_limit', ['row' => $row], self::BLOCKS_SAVE, $translate, $b['_i'], 'to_amount');
                }

                continue;
            }
            $next = $brackets[$i + 1];
            if ($b['to'] === null) {
                $errors[] = self::error($kind, $row, 'open_not_last', ['row' => $row], self::BLOCKS_SAVE, $translate, $b['_i'], 'to_amount');
            } elseif ((float) $b['to'] < (float) $next['from']) {
                $errors[] = self::error($kind, $row + 1, 'gap', ['row' => $row, 'prev_to' => self::eur($b['to']), 'next' => $row + 1, 'next_from' => self::eur($next['from']), 'fix' => self::eur($b['to'])], self::BLOCKS_SAVE, $translate, $next['_i'], 'from_amount');
            } elseif ((float) $b['to'] > (float) $next['from']) {
                $errors[] = self::error($kind, $row, 'overlap', ['row' => $row, 'to' => self::eur($b['to']), 'next' => $row + 1, 'fix' => self::eur($next['from'])], self::BLOCKS_SAVE, $translate, $b['_i'], 'to_amount');
            }
        }

        return $errors;
    }

    /** the codes only (the shape FeeSchedule uses to decide whether a kind can be applied) */
    public static function codes(string $kind, array $brackets, bool $percent): array
    {
        return array_values(array_unique(array_column(self::bracketErrors($kind, $brackets, $percent, false), 'code')));
    }

    /**
     * Warnings that never block: they tell the administrator what to check before applying.
     *
     * @return list<array{kind: string, row: int, code: string, message: string, blocks: string}>
     */
    public static function warnings(string $kind, array $brackets, ?float $cap): array
    {
        $brackets = self::sorted($brackets);
        $out = [];
        $micro = (float) config('platform.advisor.micro_order_threshold');
        foreach ($brackets as $i => $b) {
            $row = $i + 1;
            if ($kind === PlatformFeeTier::PROGRESSIVE && $cap !== null && $b['value'] > $cap) {
                $out[] = self::error($kind, $row, 'rate_above_cap', ['row' => $row, 'rate' => self::pct($b['value']), 'cap' => self::pct($cap)], self::BLOCKS_NONE, true, $b['_i'], 'value');
            }
            if ($kind === PlatformFeeTier::FIXED) {
                if ($i > 0 && $b['value'] > $brackets[$i - 1]['value']) {
                    $out[] = self::error($kind, $row, 'fee_increases', ['row' => $row], self::BLOCKS_NONE, true, $b['_i'], 'value');
                }
                if ($cap !== null && $b['from'] > 0 && $b['value'] / $b['from'] > $cap) {
                    $out[] = self::error($kind, $row, 'fee_above_cap_at_floor', ['row' => $row, 'fee' => self::eur($b['value']), 'from' => self::eur($b['from']), 'cap' => self::pct($cap)], self::BLOCKS_NONE, true, $b['_i'], 'value');
                }
                if ($b['value'] >= $micro) {
                    $out[] = self::error($kind, $row, 'fee_high_for_micro', ['row' => $row, 'fee' => self::eur($b['value']), 'micro' => self::eur($micro)], self::BLOCKS_NONE, true, $b['_i'], 'value');
                }
            }
        }

        return $out;
    }

    /**
     * The problems that stop the model from being applied: the kind it uses must be valid (activation only).
     *
     * @param array<string, list<array>> $brackets kind => brackets
     * @return list<array{kind: string, row: int, code: string, message: string, blocks: string}>
     */
    public static function forModel(string $model, array $brackets): array
    {
        $needFixed = in_array($model, [PlatformFeeSetting::FIXED, PlatformFeeSetting::COMBINED], true);
        $needProgressive = in_array($model, [PlatformFeeSetting::PROGRESSIVE, PlatformFeeSetting::COMBINED], true);
        $errors = [];
        if ($needFixed) {
            $errors = [...$errors, ...self::bracketErrors(PlatformFeeTier::FIXED, $brackets[PlatformFeeTier::FIXED] ?? [], false)];
        }
        if ($needProgressive) {
            $errors = [...$errors, ...self::bracketErrors(PlatformFeeTier::PROGRESSIVE, $brackets[PlatformFeeTier::PROGRESSIVE] ?? [], true)];
        }

        return array_map(fn (array $e) => [...$e, 'blocks' => self::BLOCKS_ACTIVATE], $errors);
    }

    /**
     * Problems of the constraints on their own (blocks the save of the constraint).
     *
     * @return list<array{kind: string, row: int, code: string, message: string, blocks: string}>
     */
    public static function constraintErrors(?float $maxEffectiveRate, ?float $minMarginPerOrder, bool $translate = true): array
    {
        $errors = [];
        if ($maxEffectiveRate !== null && ($maxEffectiveRate <= 0 || $maxEffectiveRate > 1)) {
            $errors[] = self::error('constraints', 1, 'cap_out_of_range', [], self::BLOCKS_SAVE, $translate);
        }
        if ($minMarginPerOrder !== null && $minMarginPerOrder < 0) {
            $errors[] = self::error('constraints', 1, 'margin_negative', [], self::BLOCKS_SAVE, $translate);
        }

        return $errors;
    }

    /** the constraints cannot hold together on this dataset: a warning with the number that would make them hold */
    public static function incompatibility(?float $cap, ?float $minMargin, float $averageOrder, float $deliveryCost): ?array
    {
        if (! FeeSchedule::incompatible($cap, $minMargin, $averageOrder, $deliveryCost)) {
            return null;
        }
        $needed = round((float) $minMargin + $deliveryCost, 2);
        $averageNeeded = round($needed / $cap, 2);

        return self::error('constraints', 1, 'incompatible', [
            'average' => self::eur($averageOrder), 'needed' => self::eur($needed), 'cap' => self::pct($cap),
            'cap_needed' => self::pct($needed / max($averageOrder, 0.01)), 'average_needed' => self::eur($averageNeeded),
        ], self::BLOCKS_NONE);
    }

    /** @return list<array{kind: string, row: int, code: string, message: string, blocks: string}> */
    private static function sorted(array $brackets): array
    {
        $brackets = array_values($brackets);
        foreach ($brackets as $i => $b) {
            $brackets[$i]['_i'] = $brackets[$i]['_i'] ?? $i;
        }
        usort($brackets, fn ($a, $b) => (float) $a['from'] <=> (float) $b['from']);

        return array_values($brackets);
    }

    /** @return array{kind: string, row: int, code: string, message: string, blocks: string} */
    private static function error(string $kind, int $row, string $code, array $params, string $blocks, bool $translate = true, ?int $index = null, ?string $field = null): array
    {
        // codes only (no translator needed) when the caller just wants to know whether a set is valid.
        // index = position of the row in the submitted set (0-based), field = the input that the message belongs to
        return ['kind' => $kind, 'row' => $row, 'code' => $code, 'message' => $translate ? __("platform.fees.check.{$code}", $params) : '',
            'blocks' => $blocks, 'index' => $index, 'field' => $field];
    }

    private static function eur(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private static function pct(float $fraction): string
    {
        return rtrim(rtrim(number_format($fraction * 100, 2, ',', ''), '0'), ',').' %';
    }
}
