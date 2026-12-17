<?php

namespace App\Demo;

use App\Order;
use Database\Seeders\Support\ReviewWriter;
use Illuminate\Support\Facades\DB;

// What the demo must always show (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.5), checked by foodsy:demo:maintain and
// reported by foodsy:demo:status. Each check gives counts only. Checks of later steps (customer segments,
// demo campaigns) are added with them. Thresholds are robust to the randomness of a quiet day:
//   recent_orders     the demo owner's group sold on each of the last 3 days
//   every_place       each of his places that can receive orders sold in the last 14 days (the places that
//                     do not accept orders are left out, like in Continuation::load())
//   customer_mix      his places have regular customers (3+ orders in 90 days) and lapsed ones (none in 90 days)
//   mario             the demo customer has a regular, a lapsed and a never tried place of the demo owner
//   reviews_to_answer a review without reply in the last 7 days for the demo owner
//   to_moderate       an inappropriate review visible in the last 90 days for the demo owner
//   no_future         no demo order after now
//   recent_stats      paid orders in the last 30 days for the demo owner
final class Invariants
{
    /** @return array<string, array{ok: bool, detail: string}> */
    public static function check(?\Carbon\CarbonInterface $now = null): array
    {
        $now = ($now ?? now())->copy()->utc();
        $at = fn (int $days) => $now->copy()->subDays($days)->toDateTimeString();
        $owner = DB::table('users')->where('email', config('demo.accounts.restaurateur.email'))->value('id');
        $mario = DB::table('users')->where('email', config('demo.accounts.customer.email'))->value('id');
        $places = $owner ? DB::table('restaurants')->where('user_id', $owner)->whereNotNull('demo_key')
            ->whereExists(fn ($q) => $q->from('plates')->whereColumn('plates.restaurant_id', 'restaurants.id')->whereNotNull('plates.demo_key')->whereNull('plates.deleted_at'))
            ->pluck('id')->all() : [];
        // the places the generation serves: Continuation::load() skips the ones with accepting_orders = false and the
        // ones without an available plate, so they sell nothing new by design and must not fail every_place
        $serving = $owner ? DB::table('restaurants')->whereIn('id', $places)
            ->where(fn ($q) => $q->whereNull('accepting_orders')->orWhere('accepting_orders', true))
            ->whereExists(fn ($q) => $q->from('plates')->whereColumn('plates.restaurant_id', 'restaurants.id')->whereNotNull('plates.demo_key')
                ->whereNull('plates.deleted_at')->where('plates.availability', \App\Plate::AVAILABLE))
            ->pluck('id')->all() : [];
        $paid = fn () => DB::table('orders')->whereIn('restaurant_id', $places)->where('status', Order::PAID);
        $out = [];

        $days = [];
        for ($d = 0; $d < 3; $d++) {
            $day = Timeline::date($now)->subDays($d);
            $days[] = $paid()->whereBetween('created_at', [$day->utc()->toDateTimeString(), $day->addDay()->utc()->toDateTimeString()])->count();
        }
        // the current day may have just begun: the 2 previous ones must have orders, today counts if it has
        $out['recent_orders'] = self::result($places && $days[1] > 0 && $days[2] > 0, 'orders today/yesterday/before: '.implode('/', $days));

        $selling = DB::table('orders')->whereIn('restaurant_id', $serving)->where('status', Order::PAID)
            ->where('created_at', '>=', $at(14))->distinct()->count('restaurant_id');
        $out['every_place'] = self::result($serving && $selling === count($serving), "{$selling} of ".count($serving).' places sold in 14 days');

        $recent = $paid()->where('created_at', '>=', $at(90))->select('restaurant_id', 'customer_email', DB::raw('count(*) as n'))
            ->groupBy('restaurant_id', 'customer_email');
        $regular = DB::query()->fromSub($recent, 'c')->where('n', '>=', 3)->count();
        $lapsed = $paid()->where('created_at', '>=', $at(365))->where('created_at', '<', $at(90))
            ->whereNotExists(fn ($q) => $q->from('orders as later')->whereColumn('later.restaurant_id', 'orders.restaurant_id')
                ->whereColumn('later.customer_email', 'orders.customer_email')->where('later.created_at', '>=', $at(90)))
            ->distinct()->count('customer_email');
        $out['customer_mix'] = self::result($regular > 0 && $lapsed > 0, "{$regular} regular, {$lapsed} lapsed customer-place pairs");

        if ($mario && $places) {
            $last = DB::table('orders')->where('user_id', $mario)->whereIn('restaurant_id', $places)->where('status', Order::PAID)
                ->selectRaw('restaurant_id, max(created_at) as last_at')->groupBy('restaurant_id')->pluck('last_at', 'restaurant_id');
            $regularPlaces = $last->filter(fn ($t) => $t >= $at(120))->count();
            $lapsedPlaces = $last->filter(fn ($t) => $t < $at(120))->count();
            $never = count($places) - $last->count();
            $out['mario'] = self::result($regularPlaces > 0 && $lapsedPlaces > 0 && $never > 0, "{$regularPlaces} regular, {$lapsedPlaces} lapsed, {$never} never tried");
        } else {
            $out['mario'] = self::result(false, 'demo customer or demo owner missing');
        }

        $reviews = fn () => DB::table('reviews')->whereIn('restaurant_id', $places)->whereNull('hidden_at');
        $open = $reviews()->whereNull('reply')->whereNotNull('comment')->where('created_at', '>=', $at(7))->count();
        $out['reviews_to_answer'] = self::result($open > 0, "{$open} reviews without reply in 7 days");

        $flagged = array_merge(...array_map('array_values', array_values(ReviewWriter::fromFiles()->flaggedTexts())));
        $moderate = $reviews()->whereIn('comment', $flagged)->where('created_at', '>=', $at(90))->count();
        $out['to_moderate'] = self::result($moderate > 0, "{$moderate} inappropriate reviews visible in 90 days");

        $future = DB::table('orders')->whereNotNull('demo_key')->where('created_at', '>', $now->toDateTimeString())->count();
        $out['no_future'] = self::result($future === 0, "{$future} demo orders after now");

        $month = $paid()->where('created_at', '>=', $at(30))->count();
        $out['recent_stats'] = self::result($month > 0, "{$month} paid orders in 30 days");

        // the demo campaigns (App\Demo\Campaigns), once they exist: one running or scheduled and one paused (the uses depend on the volume of the history, they are only reported)
        $campaigns = DB::table('promotions')->where('demo_key', 'like', 'camp:%')->whereNull('deleted_at');
        if ((clone $campaigns)->exists()) {
            $nowSql = $now->toDateTimeString();
            $running = (clone $campaigns)->where('status', 'active')->where('starts_at', '<=', $nowSql)->where('ends_at', '>', $nowSql)->count();
            $paused = (clone $campaigns)->where('status', 'paused')->count();
            $scheduled = (clone $campaigns)->where('status', 'active')->where('starts_at', '>', $nowSql)->count();
            $ended = (clone $campaigns)->where('ends_at', '<=', $nowSql)->whereExists(fn ($q) => $q->from('promotion_redemptions')->whereColumn('promotion_redemptions.promotion_id', 'promotions.id'))->count();
            $out['campaigns'] = self::result($running + $scheduled > 0 && $paused > 0, "{$ended} ended with uses, {$running} running, {$scheduled} scheduled, {$paused} paused");
        }

        return $out;
    }

    public static function failing(array $results): array
    {
        return array_keys(array_filter($results, fn ($r) => ! $r['ok']));
    }

    private static function result(bool $ok, string $detail): array
    {
        return ['ok' => $ok, 'detail' => $detail];
    }
}
