<?php

namespace App\Agent\Proposal;

use App\Agent\Sql\Actor;
use App\Agent\Sql\SqlExecutor;
use App\Plate;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use Carbon\CarbonImmutable;

/**
 * The model proposes ids and quantities, never names or prices: this class rebuilds everything from the database with the rules of the
 * shop (plate orderable, same restaurant, limits of the cart) and returns the card the person sees. Whatever the browser sends back later
 * is checked again by CartService::fillFrom, so a card can be forged but never bypass the rules.
 */
final class ProposalResolver
{
    public const VERSION = 1;

    /**
     * @param  array<string, mixed>  $input  the tool input of the model (untrusted)
     * @return array{proposal: array<string, mixed>|null, error: string|null}
     */
    public function resolve(array $input, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $restaurantId = $input['restaurant_id'] ?? null;
        $lines = $input['lines'] ?? null;
        if (! is_int($restaurantId) || ! is_array($lines) || $lines === []) {
            return $this->fail('restaurant_id (integer) and at least one line {plate_id, quantity} are required.');
        }
        $restaurant = Restaurant::with('openingHours')->find($restaurantId);
        if (! $restaurant) {
            return $this->fail("Restaurant {$restaurantId} does not exist. Use an id returned by run_sql.");
        }
        if (! $restaurant->accepting_orders) {
            return $this->fail("{$restaurant->name} is not accepting orders now. Propose another restaurant.");
        }

        $max = (int) config('cart.max_quantity');
        $quantities = [];
        foreach ($lines as $line) {
            $plateId = is_array($line) ? ($line['plate_id'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;
            if (! is_int($plateId) || ! is_int($quantity) || $quantity < 1 || $quantity > $max) {
                return $this->fail("Each line needs an integer plate_id and a quantity between 1 and {$max}.");
            }
            $quantities[$plateId] = ($quantities[$plateId] ?? 0) + $quantity;
        }
        if (array_sum($quantities) > (int) config('cart.max_portions')) {
            return $this->fail('Too many portions in one order.');
        }

        $plates = Plate::where('restaurant_id', $restaurant->id)->whereIn('id', array_keys($quantities))->get()->keyBy('id');
        foreach ($quantities as $plateId => $quantity) {
            $plate = $plates->get($plateId);
            if (! $plate) {
                return $this->fail("Dish {$plateId} does not belong to {$restaurant->name} (one restaurant per order).");
            }
            if (! $plate->isOrderable((int) $now->setTimezone(Restaurant::TIMEZONE)->month)) {
                return $this->fail("{$plate->name} cannot be ordered now (sold out or out of season). Choose another dish.");
            }
        }

        $safety = $this->allergenStatus(array_keys($quantities));
        $rows = [];
        $subtotal = 0.0;
        $warnings = [];
        foreach ($quantities as $plateId => $quantity) {
            $plate = $plates[$plateId];
            $unit = round((float) $plate->price, 2);
            $total = round($unit * $quantity, 2);
            $subtotal += $total;
            $statuses = $safety[$plateId] ?? [];
            $rows[] = [
                'plate_id' => $plate->id, 'name' => $plate->name, 'quantity' => $quantity, 'unit_price' => $unit, 'line_total' => $total,
                // what the restaurant declared, from the same view the model reads (never "safe": see plate_allergen_safety)
                'contains' => array_values(array_keys(array_filter($statuses, fn ($s) => in_array($s, ['contains', 'may_contain'], true)))),
                'undeclared' => in_array('not_determinable', $statuses, true),
            ];
            if (in_array('not_determinable', $statuses, true)) {
                $warnings[] = ['code' => 'allergens_not_declared', 'plate_id' => $plate->id];
            }
        }
        $subtotal = round($subtotal, 2);
        $minOrder = $restaurant->min_order !== null ? round((float) $restaurant->min_order, 2) : null;
        if ($minOrder !== null && $subtotal < $minOrder) {
            $warnings[] = ['code' => 'min_order_not_reached'];
        }
        $open = OpeningSchedule::of($restaurant)->isOpenAt($now);
        if (! $open) {
            $warnings[] = ['code' => 'closed_now'];
        }
        $budget = isset($input['budget_eur']) && is_numeric($input['budget_eur']) ? round((float) $input['budget_eur'], 2) : null;

        return ['error' => null, 'proposal' => [
            'version' => self::VERSION,
            'restaurant' => ['id' => $restaurant->id, 'name' => $restaurant->name, 'slug' => $restaurant->slug, 'open_now' => $open],
            'lines' => $rows,
            'subtotal' => $subtotal,
            'delivery_fee' => $restaurant->delivery_fee !== null ? round((float) $restaurant->delivery_fee, 2) : null,
            'min_order' => $minOrder,
            // indicative: dishes at menu price, without options, offers or fees (the bag shows the real total)
            'estimated_total' => $subtotal,
            'currency' => 'EUR',
            'indicative' => true,
            'budget_eur' => $budget,
            'within_budget' => $budget === null ? null : $subtotal <= $budget,
            'warnings' => $warnings,
            'rationale' => mb_substr(trim((string) ($input['rationale'] ?? '')), 0, 400),
        ]];
    }

    /** @return array{proposal: null, error: string} */
    private function fail(string $message): array
    {
        return ['proposal' => null, 'error' => $message];
    }

    /**
     * Allergen statuses per plate, read through the agent's own pipeline as a guest (the public view plate_allergen_safety):
     * the card says exactly what the model could have seen.
     *
     * @param  list<int>  $plateIds
     * @return array<int, array<string, string>> plate => [allergen code => status]
     */
    private function allergenStatus(array $plateIds): array
    {
        $ids = implode(',', array_map('intval', $plateIds));
        $result = (new SqlExecutor)->run("SELECT plate_id, allergen_code, status FROM plate_allergen_safety WHERE plate_id IN ({$ids})", Actor::guest());
        $by = [];
        foreach ($result->rows as [$plateId, $code, $status]) {
            $by[(int) $plateId][$code] = $status;
        }

        return $by;
    }
}
