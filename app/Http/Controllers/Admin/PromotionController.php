<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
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
            $copy->fill(['name' => mb_substr($p->name, 0, 150) . ' ' . __('partner.promotions.copySuffix')]);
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
}
