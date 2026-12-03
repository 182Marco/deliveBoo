<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePromotionRequest;
use App\Promotion;
use App\PromotionRedemption;
use App\PromotionTarget;
use App\Promotions\Audience;
use App\Promotions\PromotionForm;
use App\Promotions\PromotionSummary;
use App\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Partner hub: the promotions of one restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.1–§6.2) and the
 * actions of the list: activate, pause, resume, duplicate, delete. Every action goes through PromotionPolicy@manage
 * (owner of the restaurant, not banned), otherwise admin/notYours/promotion. The derived state (scheduled, live,
 * expired, exhausted) comes from Promotion::state(), never stored. Create and edit: one page in two levels (§6.3),
 * fields and presets in PromotionForm, validation and server defaults in StorePromotionRequest; reach = JSON of the
 * customers per segment for the form (numbers only, never names, §4.2).
 */
class PromotionController extends Controller
{
    public const PER_PAGE = 10;

    // filter chips of the list → derived states they show
    public const FILTERS = [
        'all' => null,
        'live' => [Promotion::LIVE],
        'scheduled' => [Promotion::SCHEDULED],
        'paused' => [Promotion::PAUSED],
        'draft' => [Promotion::DRAFT],
        'ended' => [Promotion::EXPIRED, Promotion::EXHAUSTED],
    ];

    // order of the list: what customers see now first, what is over last
    private const RANK = [
        Promotion::LIVE => 0, Promotion::SCHEDULED => 1, Promotion::PAUSED => 2, Promotion::DRAFT => 3,
        Promotion::EXHAUSTED => 4, Promotion::EXPIRED => 5,
    ];

    public function index(Request $request, string $slug): View
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        if ($request->user()->cannot('manage', $restaurant)) {
            return view('admin.notYours.promotion');
        }

        $now = now();
        $filter = array_key_exists((string) $request->query('state'), self::FILTERS) ? (string) $request->query('state') : 'all';

        $all = $restaurant->promotions()->with('targets.plate')->withExists('redemptions')->get()
            ->each(fn (Promotion $p) => $p->setAttribute('state', $p->state($now)))
            ->sort(fn (Promotion $a, Promotion $b) => [self::RANK[$a->state], $b->updated_at, $b->id] <=> [self::RANK[$b->state], $a->updated_at, $a->id])
            ->values();
        $counts = collect(self::FILTERS)->map(fn ($states) => $states === null ? $all->count() : $all->whereIn('state', $states)->count());
        $shown = self::FILTERS[$filter] === null ? $all : $all->whereIn('state', self::FILTERS[$filter])->values();

        $page = LengthAwarePaginator::resolveCurrentPage();
        $promotions = (new LengthAwarePaginator($shown->forPage($page, self::PER_PAGE)->values(), $shown->count(), self::PER_PAGE, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]));

        return view('admin.promotions.index', [
            'restaurant' => $restaurant,
            'promotions' => $promotions,
            'summaries' => $promotions->getCollection()->mapWithKeys(fn (Promotion $p) => [$p->id => PromotionSummary::parts($p)]),
            'kpis' => $this->kpis($promotions->getCollection()),
            'counts' => $counts,
            'filter' => $filter,
            'ideas' => $this->ideas($restaurant),
        ]);
    }

    public function create(Request $request, string $slug): View
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        if ($request->user()->cannot('manage', $restaurant)) {
            return view('admin.notYours.promotion');
        }
        $preset = array_key_exists((string) $request->query('preset'), PromotionForm::PRESETS) ? (string) $request->query('preset') : null;

        return $this->form($restaurant, null, $preset !== null ? PromotionForm::presets()[$preset] : PromotionForm::DEFAULTS, $preset);
    }

    public function store(StorePromotionRequest $request, string $slug): RedirectResponse
    {
        $restaurant = $request->restaurant();
        $fields = $request->fields();

        [$promotion, $activated] = DB::transaction(function () use ($restaurant, $fields) {
            $promotion = $restaurant->promotions()->make(PromotionForm::attributes($fields));
            $promotion->name = $fields['name'] !== '' ? $fields['name'] : '…';
            $promotion->status = Promotion::DRAFT;
            $activated = $fields['intent'] === 'activate' && $this->activateIfRoom($promotion);
            $promotion->save();
            $promotion->targets()->createMany(PromotionForm::targets($fields));
            if ($fields['name'] === '') {
                $promotion->name = $this->generatedName($promotion);
                $promotion->save();
            }

            return [$promotion, $activated];
        });

        return $this->saved($promotion, $fields['intent'] === 'activate' && ! $activated, $activated, 'created');
    }

    public function edit(Request $request, int $id): View
    {
        $promotion = Promotion::with('targets.plate', 'restaurant')->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        return $this->form($promotion->restaurant, $promotion, PromotionForm::fromPromotion($promotion), null);
    }

    public function update(StorePromotionRequest $request, int $id): RedirectResponse
    {
        $promotion = $request->promotion();
        $fields = $request->fields();
        $locked = $promotion->isLocked();

        $activated = DB::transaction(function () use ($promotion, $fields, $locked) {
            $attributes = PromotionForm::attributes($fields);
            // a used promotion changes only its name, its end and its limits (§2.4)
            $promotion->fill($locked ? array_intersect_key($attributes, array_flip(['ends_at', 'max_redemptions', 'max_per_customer', 'budget'])) : $attributes);
            $activated = $fields['intent'] === 'activate' && $promotion->status === Promotion::DRAFT && $this->activateIfRoom($promotion);
            if (! $locked) {
                $promotion->targets()->delete();
                $promotion->targets()->createMany(PromotionForm::targets($fields));
                $promotion->load('targets.plate');
            }
            $promotion->name = $fields['name'] !== '' ? $fields['name'] : $this->generatedName($promotion);
            $promotion->save();

            return $activated;
        });

        return $this->saved($promotion, $fields['intent'] === 'activate' && ! $activated && $promotion->status === Promotion::DRAFT, $activated, 'saved');
    }

    /**
     * customers per segment of the restaurant for the form, with the euro cutoff of the spending segments; ?audience=
     * and ?params[...] count one segment with its own parameters. Default counts are cached like the analytics.
     */
    public function reach(Request $request, string $slug): JsonResponse
    {
        $restaurant = Restaurant::where('slug', $slug)->firstOrFail();
        abort_if($request->user()->cannot('manage', $restaurant), 403);

        $segment = (string) $request->query('audience');
        $params = is_array($request->query('params')) ? array_filter($request->query('params'), 'is_numeric') : [];
        $overrides = in_array($segment, Audience::SEGMENTS, true) && $params !== [] ? [$segment => $params] : [];
        $count = fn () => Audience::members($restaurant->id, now(), $overrides, 0);
        $members = $overrides === []
            ? Cache::remember("promotions:reach:r{$restaurant->id}:".now()->utc()->format('Y-m-d\\TH'), (int) config('platform.cache_seconds', 600), $count)
            : $count();

        return response()->json(['segments' => array_map(fn (array $m) => [
            'count' => $m['count'],
            'cutoff' => $m['cutoff'] === null ? null : round($m['cutoff'] / 100, 2),
        ], $members)]);
    }

    public function activate(Request $request, int $id): RedirectResponse|View
    {
        return $this->changeStatus($request, $id, [Promotion::DRAFT], 'activated');
    }

    public function pause(Request $request, int $id): RedirectResponse|View
    {
        return $this->changeStatus($request, $id, [Promotion::ACTIVE], 'paused');
    }

    public function resume(Request $request, int $id): RedirectResponse|View
    {
        return $this->changeStatus($request, $id, [Promotion::PAUSED], 'resumed');
    }

    // a draft copy with the same rules and targets, without counters, redemptions nor demo key
    public function duplicate(Request $request, int $id): RedirectResponse|View
    {
        $promotion = Promotion::with('targets.plate', 'restaurant')->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        $copy = DB::transaction(function () use ($promotion) {
            $copy = $promotion->restaurant->promotions()->make($promotion->only($promotion->getFillable()));
            $copy->name = $this->copyName($promotion->name);
            $copy->status = Promotion::DRAFT;
            $copy->save();
            $copy->targets()->createMany($promotion->targets
                ->reject(fn (PromotionTarget $t) => $t->plate_id !== null && ($t->plate === null || $t->plate->trashed()))
                ->map(fn (PromotionTarget $t) => $t->only(['plate_id', 'course', 'excluded']))->values()->all());

            return $copy;
        });

        return $this->back($promotion->restaurant, 'duplicated', $copy->name);
    }

    // with redemptions the promotion stays in the history (soft delete, the redemptions keep it), otherwise it goes
    public function destroy(Request $request, int $id): RedirectResponse|View
    {
        $promotion = Promotion::with('restaurant')->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }

        $promotion->redemptions()->exists() ? $promotion->delete() : $promotion->forceDelete();

        return $this->back($promotion->restaurant, 'deleted', $promotion->name);
    }

    // ---------------------------------------------------------------- shared

    /** status change of the list; a promotion not in one of $from is left as it is (double click, stale page) */
    private function changeStatus(Request $request, int $id, array $from, string $done): RedirectResponse|View
    {
        $promotion = Promotion::with('restaurant')->findOrFail($id);
        if ($request->user()->cannot('manage', $promotion)) {
            return view('admin.notYours.promotion');
        }
        if (! in_array($promotion->status, $from, true)) {
            return $this->back($promotion->restaurant);
        }

        $max = (int) config('promotions.max_live_per_restaurant');
        $going = DB::transaction(function () use ($promotion, $max) {
            // the restaurant row serialises two activations of the same place
            Restaurant::whereKey($promotion->restaurant_id)->lockForUpdate()->first();
            if ($promotion->status !== Promotion::ACTIVE && Promotion::liveCount($promotion->restaurant_id, $promotion->id) >= $max) {
                return false;
            }
            $promotion->status = $promotion->status === Promotion::ACTIVE ? Promotion::PAUSED : Promotion::ACTIVE;
            $promotion->activated_at ??= $promotion->status === Promotion::ACTIVE ? now() : null;
            $promotion->save();

            return true;
        });

        if (! $going) {
            return $this->back($promotion->restaurant)->with('promotionError', __('partner.promotions.flash.tooMany', ['count' => $max]));
        }

        return $this->back($promotion->restaurant, $done, $promotion->name);
    }

    /** the create / edit page */
    private function form(Restaurant $restaurant, ?Promotion $promotion, array $fields, ?string $preset): View
    {
        $plates = $restaurant->plates()->orderBy('name')->get(['id', 'name', 'price', 'course']);

        return view('admin.promotions.form', [
            'restaurant' => $restaurant,
            'promotion' => $promotion,
            'fields' => $fields,
            'preset' => $preset,
            'locked' => $promotion?->isLocked() ?? false,
            'courses' => StorePromotionRequest::coursesOf($restaurant),
            'plates' => $plates,
            'others' => Promotion::liveCount($restaurant->id, $promotion?->id),
            'summary' => PromotionSummary::parts($promotion ?? PromotionForm::toModel($restaurant, $fields)),
            'presets' => PromotionForm::presets(),
        ]);
    }

    /**
     * the ideas of the list with their sentence, from the same summary as a saved promotion: «Activate» on a card posts
     * the idea as it is (§6.4, S1). The special price has no dishes yet, so it only opens the form.
     */
    private function ideas(Restaurant $restaurant): array
    {
        return collect(PromotionForm::presets())
            ->map(fn (array $fields, string $key) => $key === 'special' ? null : PromotionSummary::parts(PromotionForm::toModel($restaurant, $fields)))
            ->all();
    }

    /** activates $promotion if the restaurant has room for one more live promotion (caller holds the transaction) */
    private function activateIfRoom(Promotion $promotion): bool
    {
        Restaurant::whereKey($promotion->restaurant_id)->lockForUpdate()->first();
        if (Promotion::liveCount($promotion->restaurant_id, $promotion->id) >= (int) config('promotions.max_live_per_restaurant')) {
            return false;
        }
        $promotion->status = Promotion::ACTIVE;
        $promotion->activated_at ??= now();

        return true;
    }

    // «−20% on the whole menu», cut to the 80 characters of the column
    private function generatedName(Promotion $promotion): string
    {
        return mb_substr(PromotionSummary::parts($promotion)['headline'], 0, 80);
    }

    private function saved(Promotion $promotion, bool $refused, bool $activated, string $done): RedirectResponse
    {
        $redirect = redirect()->to(route('admin.promotions.index', $promotion->restaurant->slug).'#promotion-'.$promotion->id);
        if ($refused) {
            return $redirect->with('promotionDone', __('partner.promotions.flash.created', ['name' => $promotion->name]))
                ->with('promotionError', __('partner.promotions.flash.tooMany', ['count' => (int) config('promotions.max_live_per_restaurant')]));
        }

        return $redirect->with('promotionDone', __('partner.promotions.flash.'.($activated ? 'activated' : $done), ['name' => $promotion->name]));
    }

    /** uses, discounts and value of the paid orders of each promotion, from the redemptions (§8) */
    private function kpis(Collection $promotions): Collection
    {
        if ($promotions->isEmpty()) {
            return collect();
        }

        return DB::table('promotion_redemptions')
            ->join('orders', 'orders.id', '=', 'promotion_redemptions.order_id')
            ->whereIn('promotion_redemptions.promotion_id', $promotions->modelKeys())
            ->where('promotion_redemptions.status', PromotionRedemption::PAID)
            ->groupBy('promotion_redemptions.promotion_id')
            ->selectRaw('promotion_redemptions.promotion_id AS id, COUNT(*) AS uses, SUM(promotion_redemptions.discount) AS discount, SUM(orders.price) AS revenue')
            ->get()
            ->keyBy('id')
            ->map(fn ($row) => ['uses' => (int) $row->uses, 'discount' => (float) $row->discount, 'revenue' => (float) $row->revenue]);
    }

    // «Name (copy)», cut so that it fits the 80 characters of the column
    private function copyName(string $name): string
    {
        $copy = __('partner.promotions.copyName', ['name' => $name]);
        $over = mb_strlen($copy) - 80;

        return $over > 0 ? __('partner.promotions.copyName', ['name' => mb_substr($name, 0, mb_strlen($name) - $over)]) : $copy;
    }

    private function back(Restaurant $restaurant, ?string $done = null, ?string $name = null): RedirectResponse
    {
        $redirect = redirect()->to(url()->previous(route('admin.promotions.index', $restaurant->slug)));

        return $done === null ? $redirect : $redirect->with('promotionDone', __('partner.promotions.flash.'.$done, ['name' => $name]));
    }
}
