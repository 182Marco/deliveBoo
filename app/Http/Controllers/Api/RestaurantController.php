<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Plate;
use App\Plates\PlateOptions;
use App\Promotions\Deals;
use App\Promotions\PromotionEngine;
use App\Promotions\Pricing;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantController extends Controller
{
    private const SEARCH_MIN_LENGTH = 2;

    private const SEARCH_LIMIT = 8;

    private const TOP_LIMIT = 12;

    // "Guest favourites": the 12 restaurants with the best Bayesian score (stored on the restaurant
    // by App\Reviews\RestaurantRating). average = arithmetic mean shown to people, count = reviews
    public function restTopRated(Request $r): JsonResponse
    {
        $top = Restaurant::topRated()
            ->take(self::TOP_LIMIT)
            ->get()
            ->each(fn (Restaurant $rest) => $rest->setAttribute('average', $rest->rating_avg)->setAttribute('count', $rest->rating_count));
        $this->withDeals($top, $r);

        return response()->json($top);
    }

    // suggestions of the header search: restaurants whose name contains the query, the names
    // starting with it first. Queries shorter than SEARCH_MIN_LENGTH return an empty list.
    public function search(Request $r): JsonResponse
    {
        $q = trim((string) $r->query('q', ''));
        if (mb_strlen($q) < self::SEARCH_MIN_LENGTH) {
            return response()->json([]);
        }
        $q = mb_substr($q, 0, 60);
        // % and _ typed by the user are literal characters, not wildcards
        // ("!" is the escape character: a backslash is not portable between MySQL and SQLite)
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q));

        $rests = Restaurant::query()
            ->select(['id', 'name', 'slug', 'city', 'img', 'price_range', 'rating_avg'])
            ->with('types:id,name')
            ->whereRaw("lower(name) like ? escape '!'", ["%{$like}%"])
            ->orderByRaw("case when lower(name) like ? escape '!' then 0 else 1 end", ["{$like}%"])
            ->orderBy('name')
            ->take(self::SEARCH_LIMIT)
            ->get();
        $deals = Deals::forRestaurants($rests, $r->user());
        $rests = $rests->map(fn (Restaurant $rest) => [
                ...$rest->only(['id', 'name', 'slug', 'city', 'img', 'price_range']),
                'average' => round((float) $rest->rating_avg, 1),
                'types' => $rest->types->pluck('name')->take(2)->values(),
                'deal' => $deals[$rest->id] ?? null,
            ]);

        return response()->json($rests);
    }

    // restaurants having at least one of the chosen types, 4 per page
    public function restByTypes(Request $r, string $ids): JsonResponse
    {
        $rests = Restaurant::whereHas('types', fn ($q) => $q->whereIn('type_id', explode(',', $ids)))
            ->paginate(4);
        $this->withDeals($rests->getCollection(), $r);

        return response()->json($rests);
    }

    // restaurant details, rating (average and number of reviews), type names and menu (4 plates per page, by course).
    // Every plate also says whether it can be ordered now and lists its structured ingredients.
    // Promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.2) at the departure "at" (query, checked by the
    // server, ignored when refused): "promotions" of the place (locked = reserved to others, applies = valid at that
    // departure) and "promo" of every dish (menu price of one plain portion, null = none).
    public function restMunu(Request $r, string $slug): JsonResponse
    {
        $rest = Restaurant::where('slug', $slug)->firstOrFail();
        $now = CarbonImmutable::now();
        $servedAt = Pricing::servedAt($rest, $r->query('at'), $now);
        $promotions = Deals::ofRestaurant($rest, $r->user(), $servedAt, $now);

        $menu = $rest->plates()
            ->with(PlateOptions::MENU_RELATIONS)
            ->orderByRaw('case when course is null then 1 else 0 end')
            ->orderByRaw($this->courseOrderSql())
            ->orderBy('id')
            ->paginate(4)
            ->through(fn (Plate $p) => $p->setAttribute('restaurant_slug', $rest->slug)
                ->setAttribute('orderable', $p->isOrderable())
                ->setAttribute('ingredient_list', $p->ingredientList->pluck('name'))
                // what the customer can leave out (free) and add (with a surcharge): .claude/plans/PIANO_PERSONALIZZAZIONE.md
                // (the relations are dropped after use: the "extras" attribute is the payload, not the models)
                ->forceFill(PlateOptions::menu($p))
                ->unsetRelation('ingredientList')
                ->unsetRelation('extras'));
        $prices = $promotions === [] ? [] : $this->platePrices($rest, $menu->getCollection(), $r, $servedAt, $now);
        $menu->getCollection()->each(fn (Plate $p) => $p->setAttribute('promo', $prices[$p->id] ?? null));

        return response()->json([
            'rating' => ['average' => $rest->rating_avg, 'count' => $rest->rating_count],
            'location' => $rest,
            'types' => $rest->types()->pluck('name'),
            'menu' => $menu,
            'opening' => $this->opening(OpeningSchedule::of($rest), $now),
            'promotions' => $promotions,
            'served_at' => $servedAt->toIso8601ZuluString(),
        ]);
    }

    // the "deal" badge of restaurant cards: the best offer the visitor can use today (App\Promotions\Deals)
    private function withDeals($restaurants, Request $r): void
    {
        $deals = Deals::forRestaurants($restaurants, $r->user());
        $restaurants->each(fn (Restaurant $rest) => $rest->setAttribute('deal', $deals[$rest->id] ?? null)->unsetRelation('openingHours'));
    }

    // menu price with the promotions of the dishes of a page, in euro (the engine, never the site)
    private function platePrices(Restaurant $rest, $plates, Request $r, CarbonImmutable $servedAt, CarbonImmutable $now): array
    {
        $active = \App\Promotion::where('restaurant_id', $rest->id)->where('status', \App\Promotion::ACTIVE)->with('targets')->orderBy('id')->get();
        $customer = Deals::customerFor($active, $r->user(), $rest, $now);

        return array_map(fn ($p) => $p === null ? null : [
            'promotion_id' => $p['promotion_id'], 'price' => round($p['price'] / 100, 2),
            'discount' => round($p['unit_discount'] / 100, 2), 'conditional' => $p['conditional'],
        ], PromotionEngine::platePrices($rest, $plates, $servedAt, $customer, $now, $active));
    }

    // departure times of the bag (.claude/plans/PIANO_PARTENZA_ORDINI.md): open now, next opening and the
    // bookable quarters of an hour from now to 7 days ahead, grouped by local day (Zurich)
    public function departures(string $slug): JsonResponse
    {
        $hours = OpeningSchedule::of(Restaurant::where('slug', $slug)->firstOrFail());
        $now = CarbonImmutable::now();

        return response()->json([...$this->opening($hours, $now), 'days' => $hours->departureSlots($now)]);
    }

    // open = the restaurant takes orders that leave at once; closed ones take orders that leave at next_opening
    private function opening(OpeningSchedule $hours, CarbonImmutable $now): array
    {
        $open = $hours->isOpenAt($now);

        return [
            'open' => $open,
            'next_opening' => $open ? null : $hours->nextOpening($now)?->toIso8601ZuluString(),
            'timezone' => Restaurant::TIMEZONE,
        ];
    }

    // menu order of the courses (Plate::COURSES), portable between MySQL and SQLite
    private function courseOrderSql(): string
    {
        $cases = collect(Plate::COURSES)->map(fn ($course, $i) => "when '{$course}' then {$i}")->implode(' ');

        return "case course {$cases} else 999 end";
    }
}
