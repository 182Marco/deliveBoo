<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Plate;
use App\Plates\PlateOptions;
use App\Promotions\Deals;
use App\Promotions\Pricing;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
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
        $this->withDeals($top, $r->user());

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
            ->get()
            ->map(fn (Restaurant $rest) => [
                ...$rest->only(['id', 'name', 'slug', 'city', 'img', 'price_range']),
                'average' => round((float) $rest->rating_avg, 1),
                'types' => $rest->types->pluck('name')->take(2)->values(),
            ]);

        return response()->json($rests);
    }

    // restaurants having at least one of the chosen types, 4 per page
    public function restByTypes(Request $r, string $ids): JsonResponse
    {
        $rests = Restaurant::whereHas('types', fn ($q) => $q->whereIn('type_id', explode(',', $ids)))
            ->paginate(4);
        $this->withDeals($rests->getCollection(), $r->user());

        return response()->json($rests);
    }

    // restaurant details, rating (average and number of reviews), type names and menu (4 plates per page, by course).
    // Every plate also says whether it can be ordered now and lists its structured ingredients.
    public function restMunu(Request $r, string $slug): JsonResponse
    {
        $rest = Restaurant::where('slug', $slug)->firstOrFail();
        // the promotions on the departure of the page (`at` = the one chosen in the bag, checked by the server)
        $customer = $r->user()?->hasRole(User::CUSTOMER) ? $r->user() : null;
        $at = is_string($r->query('at')) && strlen($r->query('at')) <= 40 && strtotime($r->query('at')) !== false ? $r->query('at') : null;
        $deals = (new Deals)->forRestaurant($rest->load('openingHours'), $customer, $at);
        $pricing = new Pricing;

        $menu = $rest->plates()
            ->with(PlateOptions::MENU_RELATIONS)
            ->orderByRaw('case when course is null then 1 else 0 end')
            ->orderByRaw($this->courseOrderSql())
            ->orderBy('id')
            ->paginate(4)
            ->through(fn (Plate $p) => $p->setAttribute('restaurant_slug', $rest->slug)
                ->setAttribute('orderable', $p->isOrderable())
                ->setAttribute('promo', $this->plateDeal($pricing, $rest, $p, $customer, $deals))
                ->setAttribute('ingredient_list', $p->ingredientList->pluck('name'))
                // what the customer can leave out (free) and add (with a surcharge): .claude/plans/PIANO_PERSONALIZZAZIONE.md
                // (the relations are dropped after use: the "extras" attribute is the payload, not the models)
                ->forceFill(PlateOptions::menu($p))
                ->unsetRelation('ingredientList')
                ->unsetRelation('extras'));

        return response()->json([
            'rating' => ['average' => $rest->rating_avg, 'count' => $rest->rating_count],
            'location' => $rest,
            'types' => $rest->types()->pluck('name'),
            'menu' => $menu,
            'promotions' => $deals['promotions'],
            'opening' => $this->opening(OpeningSchedule::of($rest), CarbonImmutable::now()),
        ]);
    }

    // the plate on its own, one portion as on the menu: what the best promotion of the plate leaves to pay (a promotion
    // with a minimum order or a spend that depends on the bag cannot be shown here: it is explained by the promotions)
    private function plateDeal(Pricing $pricing, Restaurant $rest, Plate $plate, ?User $customer, array $deals): ?array
    {
        if ($deals['models']->isEmpty()) {
            return null;
        }
        $line = ['plate' => $plate, 'options' => PlateOptions::for($plate, null), 'quantity' => 1];
        $quote = $pricing->quote($rest, [$line], $customer, $deals['served_at'], null, $deals['models']);
        $row = $quote->lines[0] ?? null;
        if ($row === null || $row['unit_discount'] <= 0) {
            return null;
        }

        return [
            'promotion_id' => $row['promotion_id'], 'label' => collect($quote->applied)->firstWhere('id', $row['promotion_id'])['label'] ?? null,
            'list_price' => $row['unit_price'], 'price' => round($row['unit_price'] - $row['unit_discount'], 2),
            'discount' => $row['unit_discount'],
        ];
    }

    // `deal` of each restaurant card: the best offer valid on its departure for this customer, or null
    private function withDeals($restaurants, $user): void
    {
        $best = (new Deals)->best($restaurants->pluck('id'), $user);
        $restaurants->each(fn (Restaurant $rest) => $rest->setAttribute('deal', $best[$rest->id] ?? null));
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
