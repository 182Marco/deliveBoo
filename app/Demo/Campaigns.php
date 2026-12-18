<?php

namespace App\Demo;

use App\Database\Dialect;
use App\Order;
use App\Promotion;
use App\Promotions\Audience;
use App\Promotions\Presets;
use App\Promotions\PromotionEngine;
use App\PromotionRedemption;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\Rng;
use Illuminate\Support\Facades\DB;

/**
 * The demo campaigns (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.6): a deterministic calendar of promotions for a
 * few showcase places of the demo owner, so that at any time there are ended campaigns with results, one running, one
 * scheduled and one paused, with nobody touching anything. The orders of the demo that fall inside a campaign are priced
 * by the REAL engine (PromotionEngine, the segments computed on the orders before each one) and the offer is written
 * onto them: subtotal, discount, price, discount of the lines and a use of the promotion. Nothing here makes a campaign
 * sell more: the orders are the ones the history already had, only cheaper where an offer applied.
 *
 * Every row has a demo_key (campaigns `camp:`, uses `use:`) and every update or delete starts from DemoRows, so a promotion
 * written by a person is never touched. rollback() puts every order back to its list price and removes campaigns and uses.
 */
final class Campaigns
{
    /** places in the calendar */
    public const PLACES = 6;

    /** days between the starts of two campaigns of a place, and their length */
    public const EVERY_DAYS = 42;

    public const LENGTHS = [21, 28];

    /** how far ahead the calendar is written, days: the next campaign shows as scheduled */
    public const AHEAD_DAYS = 14;

    /** the presets in rotation (Presets::all) */
    public const ROTATION = ['happy', 'winback', 'welcome', 'lunch', 'loyal'];

    /**
     * The calendar up to $until: [{key, slug, name, preset, starts, ends, paused}], starts and ends = UTC instants of
     * the Zurich days. Pure: it depends on the restaurants' slugs, the epoch and $until only.
     *
     * @param  list<string>  $slugs
     * @return list<array<string, mixed>>
     */
    public static function calendar(array $slugs, CarbonImmutable $epoch, CarbonImmutable $until): array
    {
        $out = [];
        foreach (array_slice($slugs, 0, self::PLACES) as $i => $slug) {
            // the places start a week apart from each other, so the group has several campaigns at any time
            $day = $epoch->addDays(7 * $i + 7);
            for ($n = 0; $day < $until; $n++) {
                $rng = new Rng("campaign:{$slug}:{$n}");
                $length = self::LENGTHS[$rng->int(0, count(self::LENGTHS) - 1)];
                $preset = self::ROTATION[($n + $i) % count(self::ROTATION)];
                $out[] = [
                    'key' => DemoKeys::campaign($slug, $n), 'slug' => $slug, 'preset' => $preset, 'paused' => false,
                    'starts' => Timeline::startOfDay($day)->utc(), 'ends' => Timeline::startOfDay($day->addDays($length))->utc(),
                ];
                $day = $day->addDays(self::EVERY_DAYS);
            }
            // the seasonal one, always paused and never started
            $out[] = ['key' => DemoKeys::campaign($slug, 'season'), 'slug' => $slug, 'preset' => 'all20', 'paused' => true, 'starts' => null, 'ends' => null];
        }

        return $out;
    }

    /**
     * Writes the missing campaigns and prices the orders inside them, up to $now. Idempotent and resumable.
     *
     * @return array{campaigns: int, priced: int}
     */
    public static function run(CarbonImmutable $now, ?Timeline $timeline = null): array
    {
        $timeline ??= Timeline::current();
        if (! $timeline) {
            return ['campaigns' => 0, 'priced' => 0];
        }
        $created = self::sync($now, $timeline);

        return ['campaigns' => $created, 'priced' => self::price($now)];
    }

    /** the showcase places: the first PLACES of the demo owner, by id (stable: the seeders write them in a fixed order) */
    private static function places(): array
    {
        $owner = DB::table('users')->where('email', config('demo.accounts.restaurateur.email'))->value('id');

        return $owner ? DB::table('restaurants')->where('user_id', $owner)->whereNotNull('demo_key')
            ->orderBy('id')->limit(self::PLACES)->pluck('id', 'slug')->all() : [];
    }

    private static function sync(CarbonImmutable $now, Timeline $timeline): int
    {
        $places = self::places();
        $until = $now->addDays(self::AHEAD_DAYS);
        $created = 0;
        foreach (self::calendar(array_keys($places), $timeline->epoch, $until) as $c) {
            if (DB::table('promotions')->where('demo_key', $c['key'])->exists()) {
                continue;
            }
            $form = Presets::find($c['preset']);
            $promotion = new Promotion([
                'name' => self::name($c['preset']),
                'kind' => $form['kind'], 'value' => $form['value'],
                'scope' => $form['kind'] === Promotion::AMOUNT_OFF ? Promotion::SCOPE_ORDER : Promotion::SCOPE_ITEMS,
                'audience' => $form['audience'] ?? Promotion::ALL,
                'min_subtotal' => $form['min_subtotal'] ?? null,
                'weekdays' => collect($form['weekdays'] ?? range(0, 6))->reduce(fn ($m, $d) => $m | (1 << $d), 0),
                'time_from' => $form['time_from'] ?? null, 'time_to' => $form['time_to'] ?? null,
                'starts_at' => $c['starts'], 'ends_at' => $c['ends'],
            ]);
            $promotion->restaurant_id = $places[$c['slug']];
            $promotion->status = $c['paused'] ? Promotion::PAUSED : Promotion::ACTIVE;
            $promotion->activated_at = $c['starts'];
            $promotion->demo_key = $c['key'];
            $promotion->save();
            $created++;
        }

        return $created;
    }

    private static function name(string $preset): string
    {
        // demo data stays in English (AGENTS.md): the name is data, not an interface string
        return [
            'all20' => 'Seasonal −20%', 'happy' => 'Happy hour 18–20', 'welcome' => 'Welcome new customers −€5',
            'winback' => 'Win back lapsed customers', 'loyal' => 'Reward frequent customers', 'lunch' => 'Weekday lunch −15%',
        ][$preset] ?? $preset;
    }

    /** prices the unpriced demo orders inside the started campaigns, oldest first, up to $now */
    private static function price(CarbonImmutable $now): int
    {
        $priced = 0;
        $engine = new PromotionEngine;
        $campaigns = Promotion::query()->whereNotNull('demo_key')->where('demo_key', 'like', 'camp:%')
            ->where('status', Promotion::ACTIVE)->whereNotNull('starts_at')->where('starts_at', '<=', $now)->with('targets')->orderBy('id')->get();

        foreach ($campaigns as $promotion) {
            $to = $promotion->ends_at && $promotion->ends_at < $now ? $promotion->ends_at : $now;
            $orders = DemoRows::query('orders', fn ($q) => $q->where('orders.restaurant_id', $promotion->restaurant_id)
                ->where('orders.demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%')->where('orders.status', Order::PAID)
                ->where(fn ($w) => $w->whereNull('orders.fulfillment_status')->orWhere('orders.fulfillment_status', '!=', Order::CANCELLED))
                ->whereNull('orders.subtotal')->where('orders.created_at', '>=', $promotion->starts_at)->where('orders.created_at', '<', $to)
                ->whereNotExists(fn ($e) => $e->from('promotion_redemptions as r')->whereColumn('r.order_id', 'orders.id')->where('r.promotion_id', $promotion->id))
                ->orderBy('orders.created_at')->orderBy('orders.id'));

            $orders->chunkById(500, function ($chunk) use ($promotion, $engine, &$priced) {
                foreach ($chunk as $order) {
                    $priced += self::priceOrder($engine, $promotion, $order) ? 1 : 0;
                }
            }, 'orders.id', 'id');
        }

        return $priced;
    }

    private static function priceOrder(PromotionEngine $engine, Promotion $promotion, object $order): bool
    {
        $lines = DB::table('order_plate as op')->join('plates as p', 'p.id', '=', 'op.plate_id')->where('op.order_id', $order->id)
            ->orderBy('op.id')->get(['op.id', 'op.plate_id', 'op.quantity', 'op.unit_price', 'p.course']);
        if ($lines->isEmpty()) {
            return false;
        }
        $engineLines = $lines->values()->map(fn ($l, $i) => [
            'line' => (string) $i, 'plate_id' => (int) $l->plate_id, 'course' => $l->course,
            'base' => (float) $l->unit_price, 'extras' => 0.0, 'quantity' => (int) $l->quantity,
        ])->all();
        $at = CarbonImmutable::parse($order->scheduled_for ?? $order->created_at, 'UTC');
        // the segments look at what the customer did before this order (a second earlier: the order itself is not counted)
        $before = CarbonImmutable::parse($order->created_at, 'UTC')->subSecond();
        $quote = $engine->quote([$promotion], $engineLines, $at, (new Audience($before))->qualifier($order->user_id, (int) $order->restaurant_id), [], $before);
        if (! $quote->applied) {
            return false;
        }
        $used = $quote->applied[0];

        DB::transaction(function () use ($quote, $used, $promotion, $order, $lines, $at) {
            $first = ! DB::table('orders')->where('restaurant_id', $order->restaurant_id)->where('status', Order::PAID)
                ->where('created_at', '<', $order->created_at)
                ->where(fn ($q) => $order->user_id ? $q->where('user_id', $order->user_id) : $q->where('customer_email', $order->customer_email))->exists();
            DemoRows::update('orders', fn ($q) => $q->where('orders.id', $order->id), [
                'subtotal' => $quote->subtotal, 'discount' => $quote->discount, 'price' => $quote->total,
            ]);
            foreach ($lines->values() as $i => $line) {
                DB::table('order_plate')->where('id', $line->id)->update([
                    'discount' => $quote->lines[$i]['discount'], 'promotion_id' => $quote->lines[$i]['promotion_id'],
                ]);
            }
            DB::table('promotion_redemptions')->insert([
                'promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $order->restaurant_id,
                'user_id' => $order->user_id, 'customer_email' => $order->customer_email, 'discount' => $used['amount'],
                'eligible_subtotal' => $used['eligible'], 'first_order' => $first, 'served_at' => $at->toDateTimeString(),
                'status' => PromotionRedemption::PAID, 'demo_key' => DemoKeys::redemption($promotion->demo_key, $order->demo_key),
                'created_at' => $order->created_at, 'updated_at' => $order->created_at,
            ]);
            DemoRows::update('promotions', fn ($q) => $q->where('promotions.id', $promotion->id), [
                'redemptions_count' => DB::raw('redemptions_count + 1'), 'discount_total' => DB::raw('discount_total + '.((float) $used['amount'])),
            ]);
        });

        return true;
    }

    /**
     * Puts the demo back as it was before the campaigns: the priced orders return to their list price, the demo uses and the
     * demo campaigns disappear. Only rows with a demo_key. Returns the number of orders restored.
     */
    public static function rollback(bool $dryRun = false): int
    {
        $orders = DemoRows::query('promotion_redemptions', fn ($q) => $q->where('promotion_redemptions.demo_key', 'like', 'use:%'))
            ->pluck('order_id')->unique()->values();
        if ($dryRun) {
            return $orders->count();
        }
        DB::transaction(function () use ($orders) {
            foreach ($orders->chunk(500) as $ids) {
                DemoRows::update('orders', fn ($q) => $q->whereIn('orders.id', $ids), ['price' => DB::raw('subtotal'), 'subtotal' => null, 'discount' => 0]);
                DB::table('order_plate')->whereIn('order_id', $ids)->update(['discount' => 0, 'promotion_id' => null]);
            }
            DemoRows::delete('promotion_redemptions', fn ($q) => $q->where('promotion_redemptions.demo_key', 'like', 'use:%'));
            $keys = DemoRows::query('promotions', fn ($q) => $q->where('promotions.demo_key', 'like', 'camp:%'))->pluck('id');
            DB::table('promotion_targets')->whereIn('promotion_id', $keys)->delete();
            DemoRows::delete('promotions', fn ($q) => $q->whereIn('promotions.id', $keys));
        });

        return $orders->count();
    }

    /**
     * The campaigns to keep out of the detail: writes one `promotion_stats` row per demo campaign (results at this moment,
     * `frozen` once it ended before the retention window), then removes the ended campaigns that have no use left in detail.
     * Returns [rows written, campaigns removed].
     *
     * @return array{0: int, 1: int}
     */
    public static function archive(CarbonImmutable $now, bool $dryRun = false): array
    {
        $limit = Timeline::retentionStart($now);
        $written = $removed = 0;
        $campaigns = DemoRows::query('promotions', fn ($q) => $q->where('promotions.demo_key', 'like', 'camp:%'))->get();
        foreach ($campaigns as $c) {
            $ended = $c->ends_at && CarbonImmutable::parse($c->ends_at, 'UTC') < $limit;
            $m = DB::table('promotion_redemptions as r')->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('r.promotion_id', $c->id)->where('r.status', PromotionRedemption::PAID)
                ->whereRaw(\App\Analytics\OrderMetrics::GROSS)
                ->selectRaw('COUNT(*) AS n, COUNT(DISTINCT COALESCE('.Dialect::text('r.user_id').', r.customer_email)) AS customers, COALESCE(SUM(r.discount),0) AS discount, '
                    .'COALESCE(SUM(COALESCE(o.subtotal, o.price)),0) AS gross, COALESCE(SUM(o.price),0) AS paid, COALESCE(SUM(CASE WHEN r.first_order THEN 1 ELSE 0 END),0) AS fresh')->first();
            if (! $dryRun) {
                $existing = DB::table('promotion_stats')->where('promotion_key', $c->demo_key)->first();
                if (! $existing || $existing->status !== 'frozen') {
                    $row = [
                        'promotion_id' => $c->id, 'restaurant_id' => $c->restaurant_id, 'name' => $c->name, 'type' => $c->kind, 'value' => $c->value,
                        'scope' => $c->scope, 'audience' => $c->audience, 'starts_at' => $c->starts_at, 'ends_at' => $c->ends_at,
                        'redemptions' => (int) $m->n, 'customers' => (int) $m->customers, 'new_customers' => (int) $m->fresh,
                        'discount_total' => $m->discount, 'gross_value' => $m->gross, 'paid_value' => $m->paid,
                        'status' => $ended ? 'frozen' : 'open', 'frozen_at' => $ended ? now() : null, 'updated_at' => now(),
                        'checksum' => sha1($m->n.'|'.$m->discount.'|'.$m->paid),
                    ];
                    DB::table('promotion_stats')->updateOrInsert(['promotion_key' => $c->demo_key], $row + ['created_at' => now()]);
                    $written++;
                }
            }
            if ($ended && ! DB::table('promotion_redemptions')->where('promotion_id', $c->id)->exists()) {
                $removed++;
                if (! $dryRun) {
                    DB::table('promotion_targets')->where('promotion_id', $c->id)->delete();
                    DemoRows::delete('promotions', fn ($q) => $q->where('promotions.id', $c->id));
                }
            }
        }

        return [$written, $removed];
    }
}
