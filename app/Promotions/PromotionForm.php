<?php

namespace App\Promotions;

use App\Promotion;
use App\PromotionTarget;
use App\Restaurant;
use Carbon\CarbonImmutable;

/**
 * The fields of the partner form (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3) and the way back and forth
 * between them and a Promotion. The form speaks in Zurich dates (until = last day included), a target choice
 * (menu, courses, plates, order) and a list of days; the model in UTC moments, scope + targets and a bit mask.
 * DEFAULTS are also the server defaults of a POST that sends only some fields; PRESETS fill every field (level 1
 * and level 2) and are handed to jsBack/promotionForm.js as they are.
 */
class PromotionForm
{
    public const TARGETS = ['menu', 'courses', 'plates', 'order'];

    // fields frozen once the promotion has redemptions (§2.4): only name, end date and limits stay editable
    public const FROZEN = ['kind', 'value', 'target', 'courses', 'plates', 'exclude', 'audience', 'audience_params',
        'starts_on', 'weekdays', 'time_from', 'time_to', 'min_subtotal', 'min_items', 'stackable'];

    public const DEFAULTS = [
        'kind' => Promotion::PERCENT,
        'value' => 15,
        'target' => 'menu',
        'courses' => [],
        'plates' => [],
        'exclude' => [],
        'audience' => Promotion::ALL,
        'audience_params' => [],
        'starts_on' => null,
        'ends_on' => null,
        'weekdays' => [0, 1, 2, 3, 4, 5, 6],
        'time_from' => null,
        'time_to' => null,
        'min_subtotal' => null,
        'min_items' => null,
        'stackable' => false,
        'max_redemptions' => null,
        'max_per_customer' => null,
        'budget' => null,
        'name' => '',
    ];

    // the ideas of the form (labels in partner.promotions.form.preset.*): only what differs from DEFAULTS
    public const PRESETS = [
        'menu20' => ['value' => 20],
        'happyHour' => ['value' => 20, 'time_from' => '18:00', 'time_to' => '20:00'],
        'welcome' => ['kind' => Promotion::AMOUNT_OFF, 'value' => 5, 'target' => 'order', 'audience' => 'new', 'min_subtotal' => 20, 'max_per_customer' => 1],
        'winback' => ['value' => 15, 'audience' => 'lapsed', 'max_per_customer' => 1],
        'frequent' => ['value' => 10, 'audience' => 'frequent'],
        'special' => ['kind' => Promotion::SPECIAL_PRICE, 'value' => null, 'target' => 'plates'],
        'lunch' => ['value' => 15, 'weekdays' => [0, 1, 2, 3, 4], 'time_from' => '11:00', 'time_to' => '15:00'],
    ];

    /** every preset with all the fields */
    public static function presets(): array
    {
        return array_map(fn (array $preset) => $preset + self::DEFAULTS, self::PRESETS);
    }

    /** the fields of a saved promotion */
    public static function fromPromotion(Promotion $promotion): array
    {
        $targets = $promotion->targets->reject(fn (PromotionTarget $t) => $t->plate_id !== null && ($t->plate === null || $t->plate->trashed()));
        $included = $targets->where('excluded', false);
        $courses = $included->whereNotNull('course')->pluck('course')->values()->all();
        $plates = $included->whereNotNull('plate_id')->pluck('plate_id')->map(fn ($id) => (int) $id)->values()->all();
        $target = $promotion->scope === Promotion::ORDER ? 'order' : ($plates !== [] ? 'plates' : ($courses !== [] ? 'courses' : 'menu'));

        return [
            'kind' => $promotion->kind,
            'value' => $promotion->value,
            'target' => $target,
            'courses' => $courses,
            'plates' => $plates,
            'exclude' => $targets->where('excluded', true)->whereNotNull('course')->pluck('course')->values()->all(),
            'audience' => $promotion->audience,
            'audience_params' => $promotion->audience_params ?? [],
            'starts_on' => $promotion->starts_at?->copy()->setTimezone(Restaurant::TIMEZONE)->toDateString(),
            // ends_at is excluded: the form shows the last day included
            'ends_on' => $promotion->ends_at?->copy()->subSecond()->setTimezone(Restaurant::TIMEZONE)->toDateString(),
            'weekdays' => array_values(array_filter(range(0, 6), fn ($d) => ($promotion->weekdays ?? Promotion::EVERY_DAY) & (1 << $d))),
            'time_from' => $promotion->time_from !== null ? substr($promotion->time_from, 0, 5) : null,
            'time_to' => $promotion->time_to !== null ? substr($promotion->time_to, 0, 5) : null,
            'min_subtotal' => $promotion->min_subtotal,
            'min_items' => $promotion->min_items,
            'stackable' => (bool) $promotion->stackable,
            'max_redemptions' => $promotion->max_redemptions,
            'max_per_customer' => $promotion->max_per_customer,
            'budget' => $promotion->budget,
            'name' => $promotion->name,
        ];
    }

    /** model attributes of valid form fields */
    public static function attributes(array $fields): array
    {
        $target = $fields['target'];

        return [
            'kind' => $fields['kind'],
            'scope' => $target === 'order' ? Promotion::ORDER : Promotion::ITEMS,
            'value' => (float) $fields['value'],
            'audience' => $fields['audience'],
            'audience_params' => $fields['audience'] === Promotion::ALL || $fields['audience_params'] === [] ? null : $fields['audience_params'],
            'min_subtotal' => $fields['min_subtotal'],
            'min_items' => $fields['min_items'],
            'stackable' => (bool) $fields['stackable'],
            'starts_at' => self::dayStart($fields['starts_on']),
            'ends_at' => self::dayStart($fields['ends_on'], 1),
            'weekdays' => array_reduce($fields['weekdays'], fn (int $mask, int $day) => $mask | (1 << $day), 0),
            'time_from' => $fields['time_from'],
            'time_to' => $fields['time_to'],
            'max_redemptions' => $fields['max_redemptions'],
            'max_per_customer' => $fields['max_per_customer'],
            'budget' => $fields['budget'],
        ];
    }

    /** rows of promotion_targets */
    public static function targets(array $fields): array
    {
        $rows = match ($fields['target']) {
            'courses' => array_map(fn ($course) => ['plate_id' => null, 'course' => $course, 'excluded' => false], $fields['courses']),
            'plates' => array_map(fn ($id) => ['plate_id' => $id, 'course' => null, 'excluded' => false], $fields['plates']),
            default => [],
        };
        // exclusions make sense on a wider choice (menu, categories, order), never on chosen dishes
        if ($fields['target'] !== 'plates') {
            foreach ($fields['exclude'] as $course) {
                if (! in_array($course, $fields['courses'], true)) {
                    $rows[] = ['plate_id' => null, 'course' => $course, 'excluded' => true];
                }
            }
        }

        return $rows;
    }

    /** an unsaved promotion of these fields with its targets (summary of a form not saved yet) */
    public static function toModel(Restaurant $restaurant, array $fields): Promotion
    {
        $plates = $restaurant->plates()->whereIn('id', $fields['plates'])->get()->keyBy('id');
        $promotion = new Promotion(self::attributes(['value' => (float) ($fields['value'] ?? 0)] + $fields));
        $promotion->setRelation('targets', collect(self::targets($fields))
            ->reject(fn (array $row) => $row['plate_id'] !== null && ! $plates->has($row['plate_id']))
            ->map(fn (array $row) => (new PromotionTarget($row))->setRelation('plate', $row['plate_id'] !== null ? $plates[$row['plate_id']] : null))
            ->values());

        return $promotion;
    }

    // midnight of a Zurich day (+ $after days, counted in Zurich so that a change of time stays at midnight), in UTC
    private static function dayStart(?string $day, int $after = 0): ?CarbonImmutable
    {
        return $day === null ? null : CarbonImmutable::parse($day, Restaurant::TIMEZONE)->addDays($after)->startOfDay()->utc();
    }
}
