<?php

namespace App\Promotions;

use App\Plate;
use App\Promotion;
use App\PromotionTarget;
use App\Restaurant;
use Illuminate\Support\Collection;

/**
 * The sentence that describes a promotion in the partner hub (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §5, §6.2):
 * deterministic, in the language of the request, from the keys partner.promotions.* of strings.json (the live summary
 * of the form, step 17, uses the same keys). headline = discount and products («−20% on the whole menu»), details =
 * audience, calendar, conditions and limits; days, hours and dates in Zurich time like PromotionSchedule.
 * Targets on dishes removed from the menu are ignored, as in PromotionEngine.
 */
class PromotionSummary
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** @return array{headline: string, details: list<string>} */
    public static function parts(Promotion $promotion): array
    {
        $targets = $promotion->relationLoaded('targets') ? $promotion->targets : $promotion->targets()->with('plate')->get();
        $targets = $targets->filter(fn (PromotionTarget $t) => $t->course !== null || ($t->plate !== null && ! $t->plate->trashed()));

        return [
            'headline' => self::headline($promotion, $targets),
            'details' => array_values(array_filter([
                $promotion->audience !== Promotion::ALL ? __('partner.promotions.audience.'.$promotion->audience) : null,
                self::days((int) ($promotion->weekdays ?? Promotion::EVERY_DAY)),
                self::hours($promotion->time_from, $promotion->time_to),
                $promotion->starts_at !== null ? __('partner.promotions.summary.from', ['date' => self::date($promotion->starts_at)]) : null,
                // ends_at is excluded: the last day shown is the one before it
                $promotion->ends_at !== null ? __('partner.promotions.summary.until', ['date' => self::date($promotion->ends_at->copy()->subSecond())]) : null,
                $promotion->min_subtotal ? __('partner.promotions.summary.minSubtotal', ['amount' => self::price($promotion->min_subtotal)]) : null,
                $promotion->min_items ? trans_choice('partner.promotions.summary.minItems', $promotion->min_items, ['count' => $promotion->min_items]) : null,
                $promotion->stackable ? __('partner.promotions.summary.stackable') : null,
                $promotion->max_redemptions ? trans_choice('partner.promotions.summary.maxUses', $promotion->max_redemptions, ['count' => $promotion->max_redemptions]) : null,
                $promotion->max_per_customer ? __('partner.promotions.summary.perCustomer', ['count' => $promotion->max_per_customer]) : null,
                $promotion->budget !== null ? __('partner.promotions.summary.budget', ['amount' => self::price($promotion->budget)]) : null,
            ])),
        ];
    }

    /** the whole sentence on one line */
    public static function sentence(Promotion $promotion): string
    {
        $parts = self::parts($promotion);

        return implode(' · ', [$parts['headline'], ...$parts['details']]);
    }

    private static function headline(Promotion $promotion, Collection $targets): string
    {
        $included = $targets->where('excluded', false);
        $list = self::targetList($included);

        if ($promotion->kind === Promotion::SPECIAL_PRICE) {
            return __('partner.promotions.summary.specialPrice', ['what' => $list ?? '–', 'amount' => self::price($promotion->value)]);
        }

        if ($promotion->scope === Promotion::ORDER) {
            $what = __('partner.promotions.summary.onOrder');
        } else {
            $what = $list === null ? __('partner.promotions.summary.onMenu') : __('partner.promotions.summary.onList', ['list' => $list]);
        }
        $excluded = self::targetList($targets->where('excluded', true));
        if ($excluded !== null) {
            $what .= ' '.__('partner.promotions.summary.except', ['list' => $excluded]);
        }

        $discount = $promotion->kind === Promotion::AMOUNT_OFF
            ? __('partner.promotions.summary.amountOff', ['amount' => self::price($promotion->value)])
            : __('partner.promotions.summary.percent', ['value' => self::number($promotion->value)]);

        return __('partner.promotions.summary.headline', ['discount' => $discount, 'what' => $what]);
    }

    /** categories by name, then the dishes: by name up to two, otherwise counted; null = nothing */
    private static function targetList(Collection $targets): ?string
    {
        // categories in menu order, dishes by id: the same sentence whatever order the rows come in
        $items = $targets->whereNotNull('course')->pluck('course')->unique()
            ->sortBy(fn (string $course) => array_search($course, Plate::COURSES, true))
            ->map(fn (string $course) => __('partner.plates.courses.'.$course))->values()->all();
        $plates = $targets->whereNotNull('plate_id')->sortBy('plate_id')->map(fn (PromotionTarget $t) => str_replace('_', ' ', $t->plate->name))->unique()->values();
        if ($plates->count() > 2) {
            $items[] = trans_choice('partner.promotions.summary.dishes', $plates->count(), ['count' => $plates->count()]);
        } else {
            array_push($items, ...$plates->all());
        }

        return $items === [] ? null : implode(', ', $items);
    }

    /** runs of three or more days as a range (Mon–Fri), the others listed; null = every day */
    public static function days(int $mask): ?string
    {
        $mask &= Promotion::EVERY_DAY;
        if ($mask === Promotion::EVERY_DAY || $mask === 0) {
            return null;
        }
        $label = fn (int $day) => __('partner.promotions.days.'.self::DAYS[$day]);
        $parts = [];
        for ($day = 0; $day < 7; $day++) {
            if (! ($mask & (1 << $day))) {
                continue;
            }
            $end = $day;
            while ($end < 6 && ($mask & (1 << ($end + 1)))) {
                $end++;
            }
            if ($end - $day >= 2) {
                $parts[] = $label($day).'–'.$label($end);
            } else {
                for ($d = $day; $d <= $end; $d++) {
                    $parts[] = $label($d);
                }
            }
            $day = $end;
        }

        return implode(', ', $parts);
    }

    private static function hours(?string $from, ?string $to): ?string
    {
        if ($from === null || $to === null) {
            return null;
        }

        return substr($from, 0, 5).'–'.substr($to, 0, 5);
    }

    private static function date($moment): string
    {
        return $moment->copy()->setTimezone(Restaurant::TIMEZONE)->translatedFormat('j M Y');
    }

    // prices like formatPrice of the site: €12.00
    private static function price(float $amount): string
    {
        return '€'.number_format($amount, 2);
    }

    // 20 rather than 20.00, 12.5 kept
    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
