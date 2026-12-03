<?php

namespace App\Http\Requests;

use App\Plate;
use App\Promotion;
use App\Promotions\Audience;
use App\Promotions\PromotionForm;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create and edit form of a promotion (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3). Every field the request
 * does not send takes the default of PromotionForm::DEFAULTS on the server (a POST with only kind and value is
 * valid); `preset` (create only, the ideas of the list) takes the defaults and the name of that idea instead. The HTML form sends
 * `_form=1`, so its unchecked lists (days, categories) stay empty instead. On a promotion
 * already used the frozen fields keep their saved values whatever the request says (§2.4). Not the owner →
 * admin/notYours/promotion, like every other page of the partner hub.
 */
class StorePromotionRequest extends FormRequest
{
    private ?Restaurant $restaurant = null;

    private ?Promotion $promotion = null;

    private const LISTS = ['courses', 'plates', 'exclude', 'weekdays'];

    public function restaurant(): Restaurant
    {
        if ($this->restaurant === null) {
            $this->restaurant = $this->route('slug') !== null
                ? Restaurant::where('slug', $this->route('slug'))->firstOrFail()
                : $this->promotion()->restaurant;
        }

        return $this->restaurant;
    }

    /** the promotion being edited, null on create */
    public function promotion(): ?Promotion
    {
        if ($this->promotion === null && $this->route('id') !== null) {
            $this->promotion = Promotion::with('targets.plate', 'restaurant')->findOrFail($this->route('id'));
        }

        return $this->promotion;
    }

    public function authorize(): bool
    {
        return $this->promotion() !== null
            ? $this->user()->can('manage', $this->promotion())
            : $this->user()->can('manage', $this->restaurant()) && ! $this->user()->isBanned();
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->view('admin.notYours.promotion'));
    }

    protected function prepareForValidation(): void
    {
        $sent = $this->all();
        $kind = in_array($sent['kind'] ?? null, Promotion::KINDS, true) ? $sent['kind'] : PromotionForm::DEFAULTS['kind'];
        // an idea of the list (create only) gives the defaults of every field: one click activates it (§6.4, S1)
        $preset = $this->promotion() === null && is_string($sent['preset'] ?? null) ? (PromotionForm::presets()[$sent['preset']] ?? null) : null;
        if ($preset !== null) {
            // named after the idea («Happy hour 18–20»): two ideas on the same menu stay apart in the list
            $preset['name'] = __('partner.promotions.form.preset.'.$sent['preset']);
        }
        $defaults = $preset ?? [
            // the default target and value follow the kind
            'target' => match ($kind) { Promotion::AMOUNT_OFF => 'order', Promotion::SPECIAL_PRICE => 'plates', default => 'menu' },
            'value' => $kind === Promotion::PERCENT ? PromotionForm::DEFAULTS['value'] : null,
        ] + PromotionForm::DEFAULTS;
        if ($this->has('_form')) {
            foreach (self::LISTS as $list) {
                $defaults[$list] = [];
            }
            $defaults['stackable'] = false;
            $defaults['audience_params'] = [];
        }
        $merged = [];
        foreach ($defaults as $key => $default) {
            $merged[$key] = array_key_exists($key, $sent) ? $sent[$key] : $default;
        }
        // a promotion with redemptions keeps its rules
        if ($this->promotion()?->isLocked()) {
            $merged = array_replace($merged, array_intersect_key(PromotionForm::fromPromotion($this->promotion()), array_flip(PromotionForm::FROZEN)));
        }
        $merged['intent'] = $sent['intent'] ?? 'draft';
        $this->replace($merged);
    }

    public function rules(): array
    {
        $kind = $this->input('kind');
        // the bounds of the value depend on the kind
        $value = match ($kind) {
            Promotion::PERCENT => ['numeric', 'min:1', 'max:'.(int) config('promotions.max_percent')],
            Promotion::AMOUNT_OFF => ['numeric', 'min:0.5', 'max:1000'],
            default => ['numeric', 'min:0.5', 'max:9999'],
        };
        $targets = match ($kind) {
            Promotion::AMOUNT_OFF => ['order'],
            Promotion::SPECIAL_PRICE => ['plates'],
            default => PromotionForm::TARGETS,
        };
        // frozen rules of a used promotion are not checked again (a dish may have left the menu since)
        $locked = (bool) $this->promotion()?->isLocked();
        $segment = $this->input('audience');
        $params = in_array($segment, Audience::SEGMENTS, true) ? array_keys(config("promotions.segments.{$segment}")) : [];

        // parameters of another segment are refused (they win over the generic rules below)
        $foreign = collect(array_keys((array) $this->input('audience_params')))
            ->reject(fn ($key) => in_array($key, $params, true))
            ->mapWithKeys(fn ($key) => ["audience_params.{$key}" => ['prohibited']])->all();

        return array_merge([
            'kind' => ['required', Rule::in(Promotion::KINDS)],
            'value' => ['required', ...$value],
            'target' => ['required', Rule::in($targets)],
            'courses' => ['array', 'max:30', Rule::requiredIf(! $locked && $this->input('target') === 'courses')],
            'courses.*' => ['string', Rule::in($locked ? Plate::COURSES : $this->menuCourses())],
            'plates' => ['array', 'max:100', Rule::requiredIf(! $locked && $this->input('target') === 'plates')],
            'plates.*' => ['integer', 'distinct', $locked ? 'min:1' : Rule::exists('plates', 'id')->where('restaurant_id', $this->restaurant()->id)->whereNull('deleted_at')],
            'exclude' => ['array', 'max:30'],
            'exclude.*' => ['string', Rule::in(Plate::COURSES)],
            'audience' => ['required', Rule::in(Promotion::AUDIENCES)],
            'audience_params' => ['array'],
            'audience_params.*' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'audience_params.share' => ['nullable', 'integer', 'min:1', 'max:99'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:0,6'],
            'time_from' => ['nullable', 'date_format:H:i', 'required_with:time_to'],
            'time_to' => ['nullable', 'date_format:H:i', 'required_with:time_from', 'different:time_from'],
            'min_subtotal' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'min_items' => ['nullable', 'integer', 'min:1', 'max:99'],
            'stackable' => ['boolean'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_per_customer' => ['nullable', 'integer', 'min:1', 'max:100'],
            'budget' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'name' => ['nullable', 'string', 'max:80'],
            'intent' => ['required', Rule::in(['draft', 'activate', 'save'])],
        ], $foreign);
    }

    public function messages(): array
    {
        return [
            'courses.required' => __('partner.promotions.form.error.targets'),
            'plates.required' => __('partner.promotions.form.error.targets'),
            'weekdays.required' => __('partner.promotions.form.error.days'),
            'weekdays.min' => __('partner.promotions.form.error.days'),
            'time_from.required_with' => __('partner.promotions.form.error.hours'),
            'time_to.required_with' => __('partner.promotions.form.error.hours'),
            'time_to.different' => __('partner.promotions.form.error.hours'),
        ];
    }

    public function attributes(): array
    {
        $f = fn (string $key) => __('partner.promotions.form.'.$key);

        return [
            'kind' => $f('discount'), 'value' => $f('value.'.($this->input('kind') ?: 'percent')), 'target' => $f('what'),
            'courses' => $f('target.courses'), 'plates' => $f('target.plates'), 'exclude' => $f('exclude'),
            'audience' => $f('who'), 'starts_on' => $f('from'), 'ends_on' => $f('until'), 'weekdays' => $f('days'),
            'time_from' => $f('timeFrom'), 'time_to' => $f('timeTo'), 'min_subtotal' => $f('minSubtotal'),
            'min_items' => $f('minItems'), 'max_redemptions' => $f('maxRedemptions'), 'max_per_customer' => $f('maxPerCustomer'),
            'budget' => $f('budget'), 'name' => $f('name'),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $kind = $this->promotion()?->isLocked() ? null : $this->input('kind');
            $value = (float) $this->input('value');
            // an amount off never takes an order to zero: the minimum order is above it
            if ($kind === Promotion::AMOUNT_OFF && ! ((float) $this->input('min_subtotal') > $value)) {
                $validator->errors()->add('min_subtotal', __('partner.promotions.form.error.amountMin'));
            }
            if ($kind === Promotion::SPECIAL_PRICE) {
                $cheapest = Plate::whereIn('id', (array) $this->input('plates'))->min('price');
                if ($cheapest !== null && (float) $cheapest <= $value) {
                    $validator->errors()->add('value', __('partner.promotions.form.error.specialPrice'));
                }
            }
            // activating a promotion that already ended would make it expired at once
            $endsOn = $this->input('ends_on');
            if ($this->input('intent') === 'activate' && $endsOn !== null
                && $endsOn < CarbonImmutable::now(Restaurant::TIMEZONE)->toDateString()) {
                $validator->errors()->add('ends_on', __('partner.promotions.form.error.ended'));
            }
        }];
    }

    /** the validated fields, typed, ready for PromotionForm::attributes() and targets() */
    public function fields(): array
    {
        $v = $this->validated();
        $int = fn ($x) => $x === null ? null : (int) $x;
        $float = fn ($x) => $x === null ? null : round((float) $x, 2);
        $params = $v['audience'] === Promotion::ALL ? [] : array_map('intval', array_filter($v['audience_params'] ?? [], fn ($x) => $x !== null));

        return [
            'kind' => $v['kind'],
            'value' => round((float) $v['value'], 2),
            'target' => $v['target'],
            'courses' => $v['target'] === 'courses' ? array_values(array_unique($v['courses'] ?? [])) : [],
            'plates' => $v['target'] === 'plates' ? array_values(array_unique(array_map('intval', $v['plates'] ?? []))) : [],
            'exclude' => array_values(array_unique($v['exclude'] ?? [])),
            'audience' => $v['audience'],
            'audience_params' => $params,
            'starts_on' => $v['starts_on'] ?? null,
            'ends_on' => $v['ends_on'] ?? null,
            'weekdays' => array_values(array_unique(array_map('intval', $v['weekdays']))),
            'time_from' => $v['time_from'] ?? null,
            'time_to' => $v['time_to'] ?? null,
            'min_subtotal' => $float($v['min_subtotal'] ?? null) ?: null,
            'min_items' => $int($v['min_items'] ?? null),
            'stackable' => (bool) ($v['stackable'] ?? false),
            'max_redemptions' => $int($v['max_redemptions'] ?? null),
            'max_per_customer' => $int($v['max_per_customer'] ?? null),
            'budget' => $float($v['budget'] ?? null),
            'name' => trim((string) ($v['name'] ?? '')),
            'intent' => $v['intent'],
        ];
    }

    /** the courses of the dishes on the menu of the restaurant (chips of the form) */
    public function menuCourses(): array
    {
        return self::coursesOf($this->restaurant());
    }

    public static function coursesOf(Restaurant $restaurant): array
    {
        $present = $restaurant->plates()->whereNotNull('course')->distinct()->pluck('course')->all();

        return array_values(array_filter(Plate::COURSES, fn ($course) => in_array($course, $present, true)));
    }
}
