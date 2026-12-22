<?php

namespace App\Agent\Sql;

use App\Agent\Schema\Manifest;

/**
 * What the model is told when it names a relation that does not exist for it. The model knows the Laravel and PostgreSQL names of the
 * application (`orders`, `order_plate`, `users`...) but can only read the views of the schema `agent`: a "relation does not exist" error is a
 * naming mistake, never proof that the data is missing, so the message lists what it CAN query and the view that holds the same data.
 */
final class ViewHints
{
    /** table or common name => view per level; the first view the level may use wins */
    private const ALIASES = [
        'orders' => ['biz_orders', 'my_orders'],
        'order' => ['biz_orders', 'my_orders'],
        'order_plate' => ['biz_order_items', 'my_order_items'],
        'order_plates' => ['biz_order_items', 'my_order_items'],
        'order_items' => ['biz_order_items', 'my_order_items'],
        'order_lines' => ['biz_order_items', 'my_order_items'],
        'users' => ['biz_accounts', 'me'],
        'user' => ['biz_accounts', 'me'],
        'customers' => ['biz_orders (customer_ref)', 'my_orders'],
        'reviews' => ['biz_reviews', 'my_reviews', 'restaurant_reviews'],
        'restaurant' => ['biz_restaurants', 'restaurants'],
        'restaurateurs' => ['biz_restaurants'],
        'plate' => ['plates'],
        'dishes' => ['plates'],
        'dish' => ['plates'],
        'menu' => ['plates'],
        'menus' => ['plates'],
        'cuisines' => ['types', 'restaurant_types'],
        'cuisine' => ['types', 'restaurant_types'],
        'restaurant_type' => ['restaurant_types'],
        'stats_monthly' => ['biz_stats_monthly'],
        'payments' => ['biz_orders (status, outcome, price: no payment details are available)'],
        'transactions' => ['biz_orders (status, outcome, price: no payment details are available)'],
        'platform_fee_tiers' => ['admin_fee_tiers'],
        'platform_fee_settings' => ['admin_fee_settings'],
        'fees' => ['admin_fee_tiers', 'admin_fee_settings (and the tool simulate_fees)'],
        'commissions' => ['admin_fee_tiers', 'admin_fee_settings (and the tool simulate_fees)'],
        'promotions' => ['promotions', 'biz_promotions'],
    ];

    /** @return list<string> the views this actor can query */
    public static function available(Actor $actor): array
    {
        $names = [];
        foreach (Manifest::views() as $name => $view) {
            if (in_array($view['level'], $actor->viewLevels(), true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function forMissing(string $relation, Actor $actor): string
    {
        $available = self::available($actor);
        $bare = strtolower(substr(strrchr('.'.$relation, '.') ?: $relation, 1));
        $bare = preg_replace('/^agent\./', '', $bare) ?? $bare;
        $suggest = null;
        foreach (self::ALIASES[$bare] ?? [] as $candidate) {
            if (in_array(strtok($candidate, ' '), $available, true)) {
                $suggest = $candidate;
                break;
            }
        }
        if ($suggest === null && ! in_array($bare, $available, true)) {
            $best = null;
            $distance = 4;
            foreach ($available as $name) {
                $d = levenshtein($bare, $name);
                if ($d < $distance) {
                    [$best, $distance] = [$name, $d];
                }
            }
            $suggest = $best;
        }
        $isView = in_array($bare, $available, true);

        return ($isView ? '' : ' There is no table or view named "'.$bare.'" for you.')
            .($suggest !== null ? ' The data you are looking for is in: '.$suggest.'.' : '')
            .' You can query ONLY these views, by their bare name (no schema, no public.): '.implode(', ', $available)
            .'. A missing name is a naming mistake, not proof that the data does not exist: rewrite the statement with these views.';
    }
}
