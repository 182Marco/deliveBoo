<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Analytics\PromotionMetrics;
use App\Http\Requests\StorePromotionRequest;
use App\Plate;
use App\Promotion;
use App\Promotions\Audience;
use App\Promotions\Presets;
use App\Promotions\PromotionSummary;
use App\PromotionRedemption;
use App\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// Partner hub: the promotions of the restaurants of the logged-in restaurateur (RestaurantPolicy@manage on the
// restaurant, PromotionPolicy@manage on a promotion). The rules of a promotion are edited by the form (step 17);
// here: the list with its state and numbers, and the actions that only change the status or the existence.
class PromotionController extends Controller
{
    public const STATES = ['draft', 'scheduled', 'live', 'paused', 'expired', 'exhausted'];

    public function index(Request $request, string $slug): View
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        if ($request->user()->cannot('manage', $restaurant)) {
            return view('admin.notYours.restaurant');
        }

        $now = now();
        $all = $restaurant->promotions()->with('targets.plate')->latest()->latest('id')->get()
            ->each(fn (Promotion $p) => $p->setAttribute('current_state', $p->state($now)));
        $counts = $all->countBy('current_state');
        $state = in_array($request->query('state'), self::STATES, true) ? $request->query('state') : null;

        // what each promotion gave: paid uses, discount granted and value of those orders
        $value = PromotionRedemption::query()->where('promotion_redemptions.status', PromotionRedemption::PAID)
            ->whereIn('promotion_id', $all->pluck('id'))
            ->join('orders', 'orders.id', '=', 'promotion_redemptions.order_id')
            ->groupBy('promotion_id')->select('promotion_id', DB::raw('SUM(orders.price) AS value'))
            ->pluck('value', 'promotion_id');

        return view('admin.promotions.index', [
            'restaurant' => $restaurant,
            'promotions' => $state ? $all->where('current_state', $state)->values() : $all,
            'counts' => $counts,
            'state' => $state,
            'value' => $value,
        ]);
    }

    // GET promotions/create/{slug}?preset=: the form, with a ready-made offer filled in when a preset is asked
    public function create(Request $request, string $slug): View
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        if ($request->user()->cannot('manage', $restaurant)) {
            return view('admin.notYours.restaurant');
        }

        return $this->form($restaurant, null, Presets::find($request->query('preset')));
    }

    public function store(StorePromotionRequest $request, string $slug): RedirectResponse|View
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        if ($request->user()->cannot('manage', $restaurant)) {
            return view('admin.notYours.restaurant');
        }
        $payload = $request->payload($restaurant);

        $promotion = DB::transaction(function () use ($restaurant, $payload) {
            $promotion = new Promotion($payload['attributes']);
            $promotion->restaurant_id = $restaurant->id;
            $promotion->status = Promotion::DRAFT;
            $promotion->save();
            $this->syncTargets($promotion, $payload['targets']);

            return $promotion;
        });

        return $this->saved($request, $promotion, $payload['activate']);
    }

    public function edit(Request $request, int $id): View
    {
        $promotion = Promotion::with(['restaurant', 'targets'])->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        return $this->form($promotion->restaurant, $promotion, null);
    }

    public function update(StorePromotionRequest $request, int $id): RedirectResponse|View
    {
        $promotion = Promotion::with(['restaurant', 'targets'])->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }
        $payload = $request->payload($promotion->restaurant, $promotion);

        DB::transaction(function () use ($promotion, $payload) {
            $promotion->fill($payload['attributes']);
            if ($payload['attributes']['name'] === '') {
                $promotion->name = $promotion->getOriginal('name');
            }
            $promotion->save();
            if ($payload['targets'] !== null) {
                $this->syncTargets($promotion, $payload['targets']);
            }
        });

        return $this->saved($request, $promotion->fresh(['restaurant', 'targets']), $payload['activate']);
    }

    // GET promotions/results/{id}: what the promotion did (App\Analytics\PromotionMetrics)
    public function results(Request $request, int $id): View
    {
        $promotion = Promotion::with('restaurant')->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        return view('admin.promotions.results', [
            'promotion' => $promotion,
            'restaurant' => $promotion->restaurant,
            'metrics' => PromotionMetrics::forPromotion($promotion),
            'sentence' => PromotionSummary::sentence($promotion->load('targets')),
        ]);
    }

    // GET promotions/reach/{slug}: the customers each segment reaches in this restaurant and the spend thresholds, numbers only
    public function reach(Request $request, string $slug): JsonResponse
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        abort_if($request->user()->cannot('manage', $restaurant), 403);

        return response()->json($this->reachOf($restaurant));
    }

    public function activate(Request $request, int $id): RedirectResponse|View
    {
        return $this->change($request, $id, function (Promotion $p) {
            if ($p->ends_at && $p->ends_at <= now()) {
                return ['promotionError', 'ended'];
            }
            $max = (int) config('promotions.max_live_per_restaurant');
            if ($p->status !== Promotion::ACTIVE && Promotion::active()->where('restaurant_id', $p->restaurant_id)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->count() >= $max) {
                return ['promotionError', 'tooMany', ['max' => $max]];
            }
            $p->status = Promotion::ACTIVE;
            $p->activated_at ??= now();
            $p->save();

            return ['promotionFlash', 'activated'];
        });
    }

    // the promotion stays as it is, customers just stop getting it; a promotion that is not on cannot be paused
    public function pause(Request $request, int $id): RedirectResponse|View
    {
        return $this->change($request, $id, function (Promotion $p) {
            if ($p->status === Promotion::ACTIVE) {
                $p->status = Promotion::PAUSED;
                $p->save();
            }

            return ['promotionFlash', 'paused'];
        });
    }

    public function resume(Request $request, int $id): RedirectResponse|View
    {
        return $this->activate($request, $id);
    }

    // a copy of the rules as a draft, without the counters or the history
    public function duplicate(Request $request, int $id): RedirectResponse|View
    {
        return $this->change($request, $id, function (Promotion $p) {
            $copy = $p->replicate(['status', 'activated_at', 'redemptions_count', 'discount_total', 'demo_key']);
            $suffix = ' ' . __('partner.promotions.copySuffix');
            // promotions.name is a varchar(80): MySQL (strict) and PostgreSQL refuse a longer text
            $copy->fill(['name' => mb_substr($p->name, 0, 80 - mb_strlen($suffix)) . $suffix]);
            $copy->restaurant_id = $p->restaurant_id;
            $copy->status = Promotion::DRAFT;
            $copy->save();
            foreach ($p->targets as $target) {
                $copy->targets()->create($target->only(['plate_id', 'course', 'excluded']));
            }

            return ['promotionFlash', 'duplicated'];
        });
    }

    // with uses the promotion is only hidden (its history stays), without uses it disappears with its targets
    public function destroy(Request $request, int $id): RedirectResponse|View
    {
        return $this->change($request, $id, function (Promotion $p) {
            $p->isFrozen() ? $p->delete() : $p->forceDelete();

            return ['promotionFlash', 'deleted'];
        });
    }

    /**
     * Runs an action on a promotion of the user and goes back to the list of its restaurant.
     *
     * @param  callable(Promotion): array{0: string, 1: string, 2?: array}  $action  [session key, message key, replacements]
     */
    private function change(Request $request, int $id, callable $action): RedirectResponse|View
    {
        $promotion = Promotion::with(['restaurant', 'targets'])->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        [$key, $message, $replace] = $action($promotion) + [2 => []];
        $slug = $promotion->restaurant->slug;

        return redirect()->route('admin.promotions.index', $slug)
            ->with($key, __('partner.promotions.flash.' . $message, $replace));
    }

    // the segments of the form: customers reached and the euros that split the top and the low spenders
    private function reachOf(Restaurant $restaurant): array
    {
        $audience = new Audience;
        $spend = $audience->spendCutoffs($restaurant->id);

        return ['counts' => $audience->counts($restaurant->id), 'spend' => $spend];
    }

    // the name is written from the summary when left empty; a promotion switched on at once goes live (or says why not)
    private function saved(Request $request, Promotion $promotion, bool $activate): RedirectResponse|View
    {
        if (trim($promotion->name) === '') {
            $promotion->name = mb_substr(PromotionSummary::sentence($promotion->load('targets')), 0, 80);
            $promotion->save();
        }
        if ($activate && $promotion->status !== Promotion::ACTIVE) {
            return $this->activate($request, $promotion->id);
        }

        return redirect()->route('admin.promotions.index', $promotion->restaurant->slug)
            ->with('promotionFlash', __('partner.promotions.form.saved'));
    }

    private function syncTargets(Promotion $promotion, array $targets): void
    {
        $promotion->targets()->delete();
        foreach ($targets as $target) {
            $promotion->targets()->create($target);
        }
    }

    // what the form shows: the saved promotion, or the preset, or the defaults of the server
    private function form(Restaurant $restaurant, ?Promotion $promotion, ?array $preset): View
    {
        $values = $promotion ? $this->valuesOf($promotion) : ($preset ?? []) + [
            'kind' => Promotion::PERCENT, 'value' => 15, 'target' => 'all', 'audience' => Promotion::ALL, 'weekdays' => range(0, 6),
        ];
        $values += ['kind' => Promotion::PERCENT, 'target' => 'all', 'audience' => Promotion::ALL, 'weekdays' => range(0, 6),
            'courses' => [], 'plates' => [], 'exclude_drinks' => false, 'stackable' => false];

        return view('admin.promotions.form', [
            'restaurant' => $restaurant,
            'promotion' => $promotion,
            'values' => $values,
            'frozen' => $promotion?->isFrozen() ?? false,
            'presets' => array_keys(Presets::all()),
            'presetKey' => request()->query('preset'),
            'plates' => Plate::where('restaurant_id', $restaurant->id)->orderBy('course')->orderBy('name')->get(['id', 'name', 'course', 'price']),
            'courses' => Plate::where('restaurant_id', $restaurant->id)->whereNotNull('course')->distinct()->pluck('course')
                ->sortBy(fn ($c) => array_search($c, Plate::COURSES, true))->values()->all(),
            'reach' => $this->reachOf($restaurant),
            // the other promotions that could apply at the same time: the form warns about them
            'others' => Promotion::where('restaurant_id', $restaurant->id)->where('status', Promotion::ACTIVE)
                ->when($promotion, fn ($q) => $q->where('id', '!=', $promotion->id))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->count(),
        ]);
    }

    // the saved promotion as the form fields (days of Zurich, the last day included)
    private function valuesOf(Promotion $p): array
    {
        $day = fn ($at) => $at?->copy()->setTimezone(Restaurant::TIMEZONE)->format('Y-m-d');
        $included = $p->targets->where('excluded', false);
        $mask = (int) ($p->weekdays ?? Promotion::EVERY_DAY);

        return [
            'name' => $p->name, 'kind' => $p->kind, 'value' => $p->value, 'audience' => $p->audience,
            'target' => $included->whereNotNull('plate_id')->isNotEmpty() ? 'plates' : ($included->isNotEmpty() ? 'courses' : 'all'),
            'courses' => $included->whereNotNull('course')->pluck('course')->all(),
            'plates' => $included->whereNotNull('plate_id')->pluck('plate_id')->all(),
            'exclude_drinks' => $p->targets->where('excluded', true)->isNotEmpty(),
            'starts_on' => $day($p->starts_at), 'ends_on' => $day($p->ends_at?->copy()->subSecond()),
            'weekdays' => array_values(array_filter(range(0, 6), fn ($i) => $mask & (1 << $i))),
            'time_from' => $p->time_from ? substr($p->time_from, 0, 5) : null,
            'time_to' => $p->time_to ? substr($p->time_to, 0, 5) : null,
            'min_subtotal' => $p->min_subtotal, 'min_items' => $p->min_items, 'stackable' => $p->stackable,
            'max_redemptions' => $p->max_redemptions, 'max_per_customer' => $p->max_per_customer, 'budget' => $p->budget,
        ];
    }
}
