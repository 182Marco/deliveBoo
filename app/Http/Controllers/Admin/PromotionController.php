<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Promotion;
use App\PromotionRedemption;
use App\PromotionTarget;
use App\Promotions\PromotionSummary;
use App\Restaurant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Partner hub: the promotions of one restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.1–§6.2) and the
 * actions of the list: activate, pause, resume, duplicate, delete. Every action goes through PromotionPolicy@manage
 * (owner of the restaurant, not banned), otherwise admin/notYours/promotion. The derived state (scheduled, live,
 * expired, exhausted) comes from Promotion::state(), never stored. Create and edit forms: step 17.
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
        ]);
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
            if ($promotion->status !== Promotion::ACTIVE && $this->liveCount($promotion->restaurant, $promotion->id) >= $max) {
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

    /** active promotions that are live or scheduled (they count towards max_live_per_restaurant) */
    private function liveCount(Restaurant $restaurant, int $except): int
    {
        $now = now();

        return $restaurant->promotions()->where('status', Promotion::ACTIVE)->whereKeyNot($except)->get()
            ->filter(fn (Promotion $p) => in_array($p->state($now), [Promotion::LIVE, Promotion::SCHEDULED], true))
            ->count();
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
