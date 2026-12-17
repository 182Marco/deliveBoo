<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;

/**
 * The sentence that says what a promotion does, in the language of the page (partner.promotions.summary.*):
 * «20% off on Pizza · for lapsed customers · min. order €30 · Mon–Fri 18:00–20:00 · until 31.12.2026».
 * The one text shown by the list, the form and the emails; the same keys feed the live summary of the form.
 */
final class PromotionSummary
{
    public static function sentence(Promotion $p): string
    {
        $s = fn (string $key, array $replace = []) => __('partner.promotions.summary.' . $key, $replace);
        $parts = [];

        $money = self::money($p->value);
        $head = match ($p->kind) {
            Promotion::PERCENT => $s('percent', ['value' => self::number($p->value)]),
            Promotion::AMOUNT_OFF => $s('amountOff', ['amount' => $money]),
            default => $s('special', ['amount' => $money]),
        };

        $parts[] = $head . ' ' . self::scope($p, $s);
        if ($p->audience !== Promotion::ALL) {
            $parts[] = $s('audience.' . $p->audience);
        }
        if ($p->min_subtotal !== null) {
            $parts[] = $s('minSubtotal', ['amount' => self::money($p->min_subtotal)]);
        }
        if ($p->min_items !== null) {
            $parts[] = trans_choice('partner.promotions.summary.minItems', $p->min_items, ['count' => $p->min_items]);
        }
        $parts[] = self::when($p, $s);
        if ($p->starts_at) {
            $parts[] = $s('from', ['date' => self::date($p->starts_at)]);
        }
        if ($p->ends_at) {
            $parts[] = $s('until', ['date' => self::date($p->ends_at)]);
        }
        if ($p->max_per_customer !== null) {
            $parts[] = trans_choice('partner.promotions.summary.perCustomer', $p->max_per_customer, ['count' => $p->max_per_customer]);
        }
        if ($p->max_redemptions !== null) {
            $parts[] = $s('total', ['count' => $p->max_redemptions]);
        }
        if ($p->stackable) {
            $parts[] = $s('stackable');
        }

        return implode(' · ', array_filter($parts));
    }

    // a promotion on the order (percent or amount) acts on the whole bag; on items, on its targets
    private static function scope(Promotion $p, callable $s): string
    {
        return $p->scope === Promotion::SCOPE_ORDER ? $s('scopeAll') : self::targets($p, $s);
    }

    // what a promotion acts on: whole menu, some courses, some dishes, minus the excluded ones
    private static function targets(Promotion $p, callable $s): string
    {
        $targets = $p->relationLoaded('targets') ? $p->targets : $p->targets()->get();
        $included = $targets->where('excluded', false);
        $excluded = $targets->where('excluded', true);
        $course = fn ($t) => __('partner.plates.courses.' . $t->course);

        $text = match (true) {
            $included->isEmpty() => $s('scopeAll'),
            $included->whereNotNull('plate_id')->isNotEmpty() => trans_choice('partner.promotions.summary.scopePlates', $included->count(), ['count' => $included->count()]),
            default => $s('scopeCourses', ['list' => $included->map($course)->implode(', ')]),
        };
        if ($excluded->isNotEmpty()) {
            $names = $excluded->map(fn ($t) => $t->course ? $course($t) : ($t->plate?->name ?? ''))->filter()->implode(', ');
            $text .= ' ' . $s('except', ['list' => $names]);
        }

        return $text;
    }

    // days and hours on the clock of Zurich; empty when it is every day all day
    private static function when(Promotion $p, callable $s): string
    {
        $mask = (int) ($p->weekdays ?? Promotion::EVERY_DAY);
        $days = match ($mask) {
            Promotion::EVERY_DAY => $p->time_from === null ? '' : $s('everyDay'),
            31 => $s('weekdays'),
            96 => $s('weekend'),
            default => collect(range(0, 6))->filter(fn ($i) => $mask & (1 << $i))->map(fn ($i) => __('partner.promotions.days.' . $i))->implode(', '),
        };
        $hours = $p->time_from !== null && $p->time_to !== null
            ? $s('hours', ['from' => substr($p->time_from, 0, 5), 'to' => substr($p->time_to, 0, 5)])
            : '';

        return trim($days . ' ' . $hours);
    }

    private static function number(float $value): string
    {
        return fmod($value, 1.0) === 0.0 ? (string) (int) $value : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function money(float $value): string
    {
        return '€' . number_format($value, 2, '.', '');
    }

    private static function date(\Carbon\CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(Restaurant::TIMEZONE)->format('d.m.Y');
    }
}
