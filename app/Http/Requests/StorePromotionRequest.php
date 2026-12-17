<?php

namespace App\Http\Requests;

use App\Plate;
use App\Promotion;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Create and update of a promotion from the partner form (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3). Every
// field is optional: what is not sent takes the server default (15% off the whole menu, all customers, from now, no end,
// every day, no limits), so a POST with the three essential fields is valid. The owner is checked by the controller
// (RestaurantPolicy / PromotionPolicy); here the shape, the ranges and that the dishes belong to the restaurant.
class StorePromotionRequest extends FormRequest
{
    // what a promotion that was already used still lets change (§2.4)
    public const FROZEN_EDITABLE = ['name', 'ends_at', 'max_redemptions', 'max_per_customer', 'budget'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $kind = $this->input('kind', Promotion::PERCENT);
        $percent = config('promotions.percent');

        return [
            'name' => ['nullable', 'string', 'max:150'],
            'kind' => ['sometimes', Rule::in(Promotion::KINDS)],
            'value' => ['sometimes', 'numeric', $kind === Promotion::PERCENT ? "between:{$percent['min']},{$percent['max']}" : 'between:0.01,999.99'],
            'target' => ['sometimes', Rule::in(['all', 'courses', 'plates'])],
            'courses' => ['sometimes', 'array', 'max:' . count(Plate::COURSES)],
            'courses.*' => [Rule::in(Plate::COURSES)],
            'plates' => ['sometimes', 'array', 'max:200'],
            'plates.*' => ['integer'],
            'exclude_drinks' => ['sometimes', 'boolean'],
            'audience' => ['sometimes', Rule::in(Promotion::AUDIENCES)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'weekdays' => ['sometimes', 'array', 'min:1'],
            'weekdays.*' => ['integer', 'between:0,6'],
            'time_from' => ['nullable', 'date_format:H:i', 'required_with:time_to'],
            'time_to' => ['nullable', 'date_format:H:i', 'required_with:time_from', 'different:time_from'],
            'min_subtotal' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'min_items' => ['nullable', 'integer', 'between:1,50'],
            'stackable' => ['sometimes', 'boolean'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_per_customer' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'budget' => ['nullable', 'numeric', 'min:0.01', 'max:1000000'],
            'action' => ['sometimes', Rule::in(['draft', 'activate'])],
        ];
    }

    public function attributes(): array
    {
        return collect(['name', 'value', 'target', 'audience', 'min_subtotal', 'min_items', 'max_redemptions', 'max_per_customer', 'budget'])
            ->mapWithKeys(fn ($key) => [$key => mb_strtolower(__('partner.promotions.form.' . match ($key) {
                'target' => 'target', 'audience' => 'who', 'min_subtotal' => 'minSubtotal', 'min_items' => 'minItems',
                'max_redemptions' => 'maxRedemptions', 'max_per_customer' => 'maxPerCustomer', default => $key,
            }))])->all();
    }

    public function messages(): array
    {
        return [
            'ends_on.after_or_equal' => __('partner.promotions.form.endBeforeStart'),
            'time_to.different' => __('partner.promotions.form.timesDiffer'),
            'time_from.required_with' => __('partner.promotions.form.timesBoth'),
            'time_to.required_with' => __('partner.promotions.form.timesBoth'),
        ];
    }

    /**
     * The columns and targets to write, with the defaults; a used promotion keeps its frozen rules.
     *
     * @return array{attributes: array, targets: list<array>, activate: bool}
     */
    public function payload(Restaurant $restaurant, ?Promotion $existing = null): array
    {
        $data = $this->validated();
        $kind = $data['kind'] ?? Promotion::PERCENT;
        $target = $kind === Promotion::AMOUNT_OFF ? 'all' : ($data['target'] ?? 'all');
        $targets = $this->targets($restaurant, $target, $data);

        if ($kind === Promotion::SPECIAL_PRICE && collect($targets)->where('excluded', false)->whereNotNull('plate_id')->isEmpty()) {
            throw ValidationException::withMessages(['plates' => __('partner.promotions.form.specialNeedsPlates')]);
        }

        $mask = collect($data['weekdays'] ?? range(0, 6))->unique()->reduce(fn ($m, $day) => $m | (1 << (int) $day), 0);
        $attributes = [
            'name' => trim((string) ($data['name'] ?? '')),
            'kind' => $kind,
            // a discount of euros acts on the order; the others on the dishes (none chosen = every dish)
            'scope' => $kind === Promotion::AMOUNT_OFF ? Promotion::SCOPE_ORDER : Promotion::SCOPE_ITEMS,
            'value' => (float) ($data['value'] ?? 15),
            'audience' => $data['audience'] ?? Promotion::ALL,
            'audience_params' => null,
            'min_subtotal' => $this->number($data['min_subtotal'] ?? null),
            'min_items' => isset($data['min_items']) ? (int) $data['min_items'] : null,
            'stackable' => (bool) ($data['stackable'] ?? false),
            'starts_at' => $this->day($data['starts_on'] ?? null),
            'ends_at' => $this->day($data['ends_on'] ?? null, plusDay: true),
            'weekdays' => $mask,
            'time_from' => $data['time_from'] ?? null,
            'time_to' => $data['time_to'] ?? null,
            'max_redemptions' => isset($data['max_redemptions']) ? (int) $data['max_redemptions'] : null,
            'max_per_customer' => isset($data['max_per_customer']) ? (int) $data['max_per_customer'] : null,
            'budget' => $this->number($data['budget'] ?? null),
        ];

        if ($existing?->isFrozen()) {
            $attributes = array_intersect_key($attributes, array_flip(self::FROZEN_EDITABLE));
            $targets = null;
        }

        return ['attributes' => $attributes, 'targets' => $targets, 'activate' => ($data['action'] ?? 'draft') === 'activate'];
    }

    // [{plate_id|course, excluded}]: nothing = the whole menu; the dishes must be dishes of the restaurant
    private function targets(Restaurant $restaurant, string $target, array $data): array
    {
        $out = [];
        if ($target === 'courses') {
            foreach (array_unique($data['courses'] ?? []) as $course) {
                $out[] = ['course' => $course, 'excluded' => false];
            }
        } elseif ($target === 'plates') {
            $ids = array_unique(array_map('intval', $data['plates'] ?? []));
            $own = Plate::where('restaurant_id', $restaurant->id)->whereIn('id', $ids)->pluck('id')->all();
            if (count($own) !== count($ids)) {
                throw ValidationException::withMessages(['plates' => __('validation.in', ['attribute' => __('partner.promotions.form.targetPlates')])]);
            }
            foreach ($own as $id) {
                $out[] = ['plate_id' => $id, 'excluded' => false];
            }
        } elseif ($data['exclude_drinks'] ?? false) {
            foreach (Plate::DRINK_COURSES as $course) {
                $out[] = ['course' => $course, 'excluded' => true];
            }
        }

        return $out;
    }

    private function number(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }

    // a day of the restaurant (Zurich) as a UTC instant: the start of the day, or of the next one when the day is included
    private function day(?string $day, bool $plusDay = false): ?CarbonImmutable
    {
        if ($day === null || $day === '') {
            return null;
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d', $day, Restaurant::TIMEZONE)->startOfDay();

        return ($plusDay ? $at->addDay() : $at)->utc();
    }
}
