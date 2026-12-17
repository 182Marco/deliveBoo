<?php

namespace App\Demo;

use Carbon\CarbonInterface;

// The deterministic demo_key of every row written by the seeders and the demo generators (§9.3).
// One formula per kind, used both when a row is written and by foodsy:demo:adopt to recognise the rows
// of an existing database: a key never depends on an id, only on natural keys.
//   users        seed:user:<email>
//   restaurants  seed:rest:<slug>
//   plates       seed:plate:<slug>
//   orders       ord:<hash of restaurant name, customer email, created_at>   (legacy:… for the 2021 orders)
//   reviews      rev:<hash of the order>                                     (legacy:rev:… for the 2021 orders)
// A value too long for the column (64) is replaced by its sha1.
final class DemoKeys
{
    public const LENGTH = 64;

    public static function user(string $email): string
    {
        return self::make('seed:user:', strtolower(trim($email)));
    }

    public static function restaurant(string $slug): string
    {
        return self::make('seed:rest:', $slug);
    }

    public static function plate(string $slug): string
    {
        return self::make('seed:plate:', $slug);
    }

    public static function order(string $restaurantName, string $email, CarbonInterface|string $createdAt, bool $legacy = false): string
    {
        $at = $createdAt instanceof CarbonInterface ? $createdAt->format('Y-m-d H:i:s') : $createdAt;
        $hash = substr(sha1($restaurantName.'|'.strtolower(trim($email)).'|'.$at), 0, 40);

        return ($legacy ? DemoRows::LEGACY_PREFIX : 'ord:').$hash;
    }

    /** the key of a demo campaign: the restaurant and its number in the calendar (App\Demo\Campaigns) */
    public static function campaign(string $slug, string|int $n): string
    {
        return self::make('camp:', $slug.':'.$n);
    }

    /** the key of the use of a campaign by an order */
    public static function redemption(string $campaignKey, string $orderKey): string
    {
        return 'use:'.substr(sha1($campaignKey.'|'.$orderKey), 0, 40);
    }

    /** the key of the review of an order, from the order's key */
    public static function review(string $orderKey): string
    {
        return str_starts_with($orderKey, DemoRows::LEGACY_PREFIX)
            ? DemoRows::LEGACY_PREFIX.'rev:'.substr($orderKey, strlen(DemoRows::LEGACY_PREFIX))
            : 'rev:'.substr($orderKey, strpos($orderKey, ':') + 1);
    }

    /**
     * Keys for a list of orders of one call, in order: two orders with the same natural key get
     * "#2", "#3"… (deterministic, the generators always emit them in the same order).
     *
     * @param  array<int, array{0: string, 1: string, 2: CarbonInterface|string}>  $orders  [restaurant name, email, created_at]
     */
    public static function orders(array $orders, bool $legacy = false): array
    {
        $seen = [];
        $keys = [];
        foreach ($orders as $i => [$restaurant, $email, $at]) {
            $key = self::order($restaurant, $email, $at, $legacy);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $keys[$i] = $seen[$key] === 1 ? $key : $key.'#'.$seen[$key];
        }

        return $keys;
    }

    private static function make(string $prefix, string $value): string
    {
        return strlen($prefix.$value) <= self::LENGTH ? $prefix.$value : $prefix.sha1($value);
    }
}
