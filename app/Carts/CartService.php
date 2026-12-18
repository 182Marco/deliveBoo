<?php

namespace App\Carts;

use App\Cart;
use App\CartItem;
use App\Order;
use App\Plate;
use App\Plates\InvalidPlateOptions;
use App\Plates\PlateOptions;
use App\Promotions\Pricing;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

// The single place that reads and writes carts (.claude/plans/PIANO_CARRELLO.md).
// A line is a plate with its options (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the same plate customised
// differently is another line, identified by (plate_id, options_key).
// Owner of a cart: the logged-in account, otherwise the guest token of the cookie (stored as SHA-256).
// Every write runs in a transaction with the cart row locked, then recomputes restaurant and version:
// concurrent requests (two tabs, double clicks) are applied one after the other, never interleaved.
class CartService
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** the cart of the owner, without creating it */
    public function find(?User $user, ?string $token): ?Cart
    {
        if ($user !== null) {
            return Cart::where('user_id', $user->id)->first();
        }

        return $token ? Cart::where('guest_token', self::hashToken($token))->first() : null;
    }

    /** the cart of the owner, created on the first write (two concurrent creations: the unique index picks one) */
    public function findOrCreate(?User $user, string $token): Cart
    {
        $owner = $user !== null ? ['user_id' => $user->id] : ['guest_token' => self::hashToken($token)];

        $cart = Cart::where($owner)->first();
        if ($cart !== null) {
            return $cart;
        }

        try {
            return Cart::forceCreate($owner);
        } catch (UniqueConstraintViolationException) {
            return Cart::where($owner)->firstOrFail();
        }
    }

    /**
     * Absolute number of portions of a line: a plate with its options (0 removes the line).
     * Lowering or removing is always allowed, even with options the plate no longer offers;
     * raising needs an orderable plate of the cart's restaurant and options the plate offers today,
     * unless $replace empties a cart of another restaurant first.
     *
     * @throws CartException
     */
    public function setQuantity(Cart $cart, Plate $plate, int $quantity, bool $replace = false, mixed $options = null): Cart
    {
        $key = PlateOptions::keyOfRaw($options);

        return $this->write($cart, function (Cart $cart) use ($plate, $quantity, $replace, $options, $key) {
            $line = $cart->items()->where('plate_id', $plate->id)->where('options_key', $key)->first();
            $current = $line?->quantity ?? 0;

            if ($quantity === 0) {
                $line?->delete();

                return;
            }

            if ($quantity > $current) {
                $this->assertCanAdd($cart, $plate, $replace);
                $checked = $this->checkedOptions($plate, $options);
                if ($replace && $cart->restaurant_id !== null && $cart->restaurant_id !== $plate->restaurant_id) {
                    $cart->items()->delete();
                    $line = null;
                    $current = 0;
                }
                $this->assertRoom($cart, $quantity, $line);
                if ($line === null) {
                    $this->assertVariantRoom($cart, $plate, $key);
                }
            }

            if ($line !== null) {
                $line->forceFill(['quantity' => $quantity])->save();
            } else {
                $cart->items()->create(['plate_id' => $plate->id, 'quantity' => $quantity, 'options' => $checked->toArray(), 'options_key' => $key]);
            }
        });
    }

    /**
     * "Edit" from the bag: the line with the options $fromKey becomes $quantity portions with $options,
     * in one transaction. If another line already has the new options, the two are summed (within limits).
     *
     * @throws CartException
     */
    public function replaceLine(Cart $cart, Plate $plate, string $fromKey, mixed $options, int $quantity): Cart
    {
        return $this->write($cart, function (Cart $cart) use ($plate, $fromKey, $options, $quantity) {
            $this->assertCanAdd($cart, $plate, false);
            $checked = $this->checkedOptions($plate, $options);
            $key = $checked->key();
            $from = $cart->items()->where('plate_id', $plate->id)->where('options_key', $fromKey)->first();
            $target = $key === $fromKey ? $from : $cart->items()->where('plate_id', $plate->id)->where('options_key', $key)->first();
            if ($target === null) {
                $this->assertVariantRoom($cart, $plate, $key, $fromKey);
            }
            $wanted = min($quantity + ($target !== null && $target->isNot($from) ? $target->quantity : 0), config('cart.max_quantity'));
            $others = (int) $cart->items()->whereKeyNot(array_filter([$from?->id, $target?->id]))->sum('quantity');
            if ($others + $wanted > config('cart.max_portions')) {
                throw new CartException(CartException::TOO_MANY, 422, __('api.cart.tooMany', ['max' => config('cart.max_portions')]));
            }

            if ($target !== null) {
                $target->forceFill(['quantity' => $wanted])->save();
                if ($from !== null && $from->isNot($target)) {
                    $from->delete();
                }

                return;
            }
            if ($from !== null) {
                $from->forceFill(['quantity' => $wanted, 'options' => $checked->toArray(), 'options_key' => $key])->save();

                return;
            }
            $cart->items()->create(['plate_id' => $plate->id, 'quantity' => $wanted, 'options' => $checked->toArray(), 'options_key' => $key]);
        });
    }

    /** removes the line of a plate with the options key $key ('' = as on the menu): idempotent */
    public function removeLine(Cart $cart, Plate $plate, string $key = ''): Cart
    {
        return $this->write($cart, fn (Cart $cart) => $cart->items()->where('plate_id', $plate->id)->where('options_key', $key)->delete());
    }

    public function clear(Cart $cart): Cart
    {
        return $this->write($cart, fn (Cart $cart) => $cart->items()->delete());
    }

    /** after a paid order: empties the cart of the account, or of the guest cookie (nothing to do without one) */
    public function clearFor(?User $user, ?string $token): void
    {
        $cart = $this->find($user, $token);
        if ($cart !== null) {
            $this->clear($cart);
        }
    }

    /**
     * One-off import of the cart kept in localStorage by the old site (step 6), only into an empty cart.
     * Best effort: unknown or not orderable plates are skipped, only the restaurant of the first valid
     * plate is kept, quantities are clamped to the limits.
     *
     * @param  array<int, array{plate_id:int, quantity:int}>  $items
     */
    public function import(Cart $cart, array $items): Cart
    {
        return $this->write($cart, function (Cart $cart) use ($items) {
            if ($cart->items()->exists()) {
                return;
            }
            $quantities = collect($items)->groupBy('plate_id')->map(fn ($lines) => (int) $lines->sum('quantity'));
            $plates = Plate::whereIn('id', $quantities->keys())->get()->keyBy('id');
            $restaurantId = null;
            $total = 0;
            foreach ($quantities as $plateId => $quantity) {
                $plate = $plates->get($plateId);
                if ($plate === null || ! $plate->isOrderable() || $this->restaurantRefusesOrders($plate->restaurant_id)) {
                    continue;
                }
                $restaurantId ??= $plate->restaurant_id;
                $quantity = min($quantity, config('cart.max_quantity'), config('cart.max_portions') - $total);
                if ($plate->restaurant_id !== $restaurantId || $quantity < 1) {
                    continue;
                }
                $cart->items()->create(['plate_id' => $plate->id, 'quantity' => $quantity, 'options_key' => '']);
                $total += $quantity;
            }
        });
    }

    /**
     * One-click reorder (.claude/plans/PIANO_RIORDINO.md): the cart becomes the dishes of a past order, at today's prices.
     * Dishes no longer orderable are skipped (notice "removed"), changed prices give the notice "pricesChanged",
     * quantities are clamped to the limits. A cart with dishes is replaced only with $replace.
     * On an exception the transaction rolls back: the cart stays as it was.
     *
     * @return array{cart: Cart, notices: array<int, array{code:string, params:array}>}
     *
     * @throws CartException
     */
    public function reorder(Cart $cart, Order $order, bool $replace): array
    {
        $notices = [];
        $cart = $this->write($cart, function (Cart $cart) use ($order, $replace, &$notices) {
            if ($order->restaurant_id === null || $this->restaurantRefusesOrders($order->restaurant_id)) {
                throw new CartException(CartException::NOT_ACCEPTING, 422, __('api.order.notAccepting'));
            }

            // one entry per line of the order (a plate can appear with different options)
            $lines = [];
            $removed = [];
            $priceChanged = false;
            $optionsChanged = false;
            // in the order the lines were written: the cap of the versions keeps the first ones, whatever the database returns
            foreach ($order->plates()->with(PlateOptions::MENU_RELATIONS)->orderBy('order_plate.id')->get() as $plate) {
                if ($plate->trashed() || ! $plate->isOrderable() || $plate->restaurant_id !== $order->restaurant_id) {
                    $removed[] = $plate->name;

                    continue;
                }
                [$options, $changed] = PlateOptions::sanitize($plate, PlateOptions::fromSnapshot(PlateOptions::ofPivot($plate->pivot)));
                $optionsChanged = $optionsChanged || $changed;
                $priceChanged = $priceChanged || round((float) $plate->pivot->unit_price, 2) !== $options->unitPrice();
                $key = $plate->id . ':' . $options->key();
                $lines[$key] ??= ['plate_id' => $plate->id, 'options' => $options, 'quantity' => 0];
                $lines[$key]['quantity'] += (int) $plate->pivot->quantity;
            }

            if ($lines === []) {
                throw new CartException(CartException::NOTHING_LEFT, 422, __('api.cart.nothingToReorder'));
            }
            [$lines, $dropped] = self::capVariants($lines, fn ($line) => $line['options']->key());
            $optionsChanged = $optionsChanged || $dropped;
            if (! $replace && $cart->items()->exists()) {
                throw new CartException(CartException::NOT_EMPTY, 409, __('api.cart.notEmpty'));
            }

            $cart->items()->delete();
            $total = 0;
            foreach ($lines as $line) {
                $quantity = min($line['quantity'], config('cart.max_quantity'), config('cart.max_portions') - $total);
                if ($quantity < 1) {
                    break;
                }
                $cart->items()->create([
                    'plate_id' => $line['plate_id'], 'quantity' => $quantity,
                    'options' => $line['options']->toArray(), 'options_key' => $line['options']->key(),
                ]);
                $total += $quantity;
            }

            $removed = array_values(array_unique($removed));
            if ($removed) {
                $notices[] = ['code' => 'removed', 'params' => ['plates' => implode(', ', $removed)]];
            }
            if ($optionsChanged) {
                $notices[] = ['code' => 'optionsChanged', 'params' => []];
            }
            if ($priceChanged) {
                $notices[] = ['code' => 'pricesChanged', 'params' => []];
            }
        });

        return ['cart' => $cart, 'notices' => $notices];
    }

    /**
     * "Go to the bag" of an assistant proposal (.claude/plans/PIANO_ASSISTENTE_AI.md, H): the bag becomes these dishes of one restaurant, as
     * they are on the menu (no options). Everything is checked again here, whatever the browser sends: restaurant accepting orders, every dish
     * of that restaurant, orderable, quantities within the limits. Dishes that cannot be ordered any more are skipped (notice "removed");
     * a bag with dishes is replaced only with $replace (409 otherwise), exactly like reorder().
     *
     * @param  array<int, array{plate_id:int, quantity:int}>  $items
     * @return array{cart: Cart, notices: array<int, array{code:string, params:array}>}
     *
     * @throws CartException
     */
    public function fillFrom(Cart $cart, int $restaurantId, array $items, bool $replace): array
    {
        $notices = [];
        $cart = $this->write($cart, function (Cart $cart) use ($restaurantId, $items, $replace, &$notices) {
            if (! Restaurant::whereKey($restaurantId)->exists() || $this->restaurantRefusesOrders($restaurantId)
                || Restaurant::whereKey($restaurantId)->where('accepting_orders', false)->exists()) {
                throw new CartException(CartException::NOT_ACCEPTING, 422, __('api.order.notAccepting'));
            }
            $quantities = collect($items)->groupBy('plate_id')->map(fn ($lines) => (int) $lines->sum('quantity'));
            $plates = Plate::where('restaurant_id', $restaurantId)->whereIn('id', $quantities->keys())->get()->keyBy('id');
            $removed = [];
            $lines = [];
            foreach ($quantities as $plateId => $quantity) {
                $plate = $plates->get($plateId);
                if ($plate === null) {
                    continue;
                }
                if (! $plate->isOrderable()) {
                    $removed[] = $plate->name;

                    continue;
                }
                $lines[] = [$plate, $quantity];
            }
            if ($lines === []) {
                throw new CartException(CartException::NOTHING_LEFT, 422, __('api.cart.nothingToReorder'));
            }
            if (! $replace && $cart->items()->exists()) {
                throw new CartException(CartException::NOT_EMPTY, 409, __('api.cart.notEmpty'));
            }

            $cart->items()->delete();
            $total = 0;
            foreach ($lines as [$plate, $quantity]) {
                $quantity = min($quantity, config('cart.max_quantity'), config('cart.max_portions') - $total);
                if ($quantity < 1) {
                    break;
                }
                $cart->items()->create(['plate_id' => $plate->id, 'quantity' => $quantity, 'options_key' => '']);
                $total += $quantity;
            }
            if ($removed) {
                $notices[] = ['code' => 'removed', 'params' => ['plates' => implode(', ', array_values(array_unique($removed)))]];
            }
        });

        return ['cart' => $cart, 'notices' => $notices];
    }

    /**
     * Login after shopping as a guest (.claude/plans/PIANO_CARRELLO.md, Fase 3): "the recent guest cart wins,
     * the same restaurant merges". Idempotent: afterwards the guest cart no longer exists.
     *  - guest cart empty or missing   → the account keeps its cart
     *  - account cart empty or missing → the guest cart becomes the account's
     *  - same restaurant               → union of the lines, quantity = max of the two
     *  - other restaurant              → the guest cart replaces the account's (notice "replaced")
     *  - demo account (shared by many visitors) → always the guest cart, even empty, never a notice
     * Plates no longer orderable are dropped (notice "removed").
     */
    public function merge(User $user, ?string $token): void
    {
        DB::transaction(function () use ($user, $token) {
            $guest = $token ? Cart::where('guest_token', self::hashToken($token))->lockForUpdate()->first() : null;
            $mine = Cart::where('user_id', $user->id)->lockForUpdate()->first();
            $demo = $user->isDemoAccount();

            $guestLines = $guest ? $this->orderableLines($guest) : ['lines' => collect(), 'removed' => [], 'restaurant_id' => null, 'optionsChanged' => false];
            $guestEmpty = $guestLines['lines']->isEmpty();
            $mineEmpty = $mine === null || ! $mine->items()->exists();

            if ($guestEmpty && ! $demo) {
                $guest?->delete();

                return;
            }

            $notices = [];
            $sameRestaurant = ! $mineEmpty && ! $guestEmpty && $mine->restaurant_id === $guestLines['restaurant_id'];
            if ($sameRestaurant) {
                if ($this->mergeLines($mine, $guestLines['lines'])) {
                    $guestLines['optionsChanged'] = true;
                }
                $guest->delete();
                $target = $mine;
                $notices[] = ['code' => 'merged', 'params' => []];
            } else {
                if (! $mineEmpty && ! $demo) {
                    $notices[] = ['code' => 'replaced', 'params' => ['restaurant' => (string) $mine->restaurant?->name]];
                }
                $mine?->delete();
                $target = $guest ?? Cart::forceCreate(['user_id' => $user->id]);
                $target->forceFill(['user_id' => $user->id, 'guest_token' => null])->save();
                // the guest lines, without the plates no longer orderable and with today's options
                $target->items()->delete();
                foreach ($guestLines['lines'] as $line) {
                    $target->items()->create($line);
                }
            }

            if ($guestLines['removed'] && ! $demo) {
                $notices[] = ['code' => 'removed', 'params' => ['plates' => implode(', ', $guestLines['removed'])]];
            }
            if ($guestLines['optionsChanged'] && ! $demo) {
                $notices[] = ['code' => 'optionsChanged', 'params' => []];
            }
            $this->write($target, fn () => null);
            if ($notices) {
                $target->refresh()->forceFill(['notice' => $notices])->saveQuietly();
            }
        });
    }

    /** returns the notices waiting on the cart and removes them (shown once) */
    public function pullNotices(?Cart $cart): array
    {
        if ($cart === null || empty($cart->notice)) {
            return [];
        }
        $notices = $cart->notice;
        $cart->forceFill(['notice' => null])->saveQuietly();

        return $notices;
    }

    /**
     * What the site shows: lines with the current prices and availability of the plates. A line whose
     * options the plate no longer offers is priced with what is left and marked not orderable.
     * `pricing` is the bag priced with the promotions at the departure time ($at, the departure chosen by the customer:
     * a value that is not valid is ignored, see OpeningSchedule::servedAt), the same total POST /api/orders charges.
     */
    public function snapshot(?Cart $cart, bool $forUser, ?string $at = null): array
    {
        $items = $cart?->items()->with(['plate.restaurant:id,slug,name', ...array_map(fn ($r) => 'plate.' . $r, PlateOptions::MENU_RELATIONS)])->get() ?? collect();
        // the lines of the same dish together: every dish where it first entered the cart,
        // its plain line first, then its customised versions in the order they were added
        $items = $items->groupBy('plate_id')
            ->flatMap(fn ($lines) => $lines->sortBy(fn (CartItem $i) => [$i->options_key === '' ? 0 : 1, $i->id]))
            ->values();
        $lines = $items->map(function (CartItem $item) {
            [$options, $changed] = PlateOptions::sanitize($item->plate, $item->options);
            $unit = $options->unitPrice();

            return [
                'line' => $item->plate_id . ':' . $item->options_key,
                'plate_id' => $item->plate_id,
                'quantity' => $item->quantity,
                'options' => PlateOptions::normalize($item->options),
                'options_key' => $item->options_key,
                'details' => $options->describe(),
                'unit_price' => $unit,
                'line_total' => round($item->quantity * $unit, 2),
                'plate' => [
                    'id' => $item->plate->id,
                    'name' => $item->plate->name,
                    'price' => $item->plate->price,
                    'img' => $item->plate->img,
                    'orderable' => ! $changed && ! $item->plate->trashed() && $item->plate->isOrderable(),
                    'restaurant_id' => $item->plate->restaurant_id,
                    'restaurant_slug' => $item->plate->restaurant?->slug,
                    ...PlateOptions::menu($item->plate),
                ],
            ];
        })->values();
        $restaurant = $lines->isEmpty() ? null : $items->first()->plate->restaurant;
        $pricing = $restaurant ? $this->pricing($cart, $restaurant, $items, $at) : null;
        if ($pricing !== null) {
            $lines = $lines->map(fn (array $line, int $i) => $line + ['pricing' => $pricing['byItem'][$i] ?? null]);
        }

        return [
            'owner' => $forUser ? 'user' : 'guest',
            'version' => $cart?->version ?? 0,
            'restaurant' => $restaurant ? $restaurant->only(['id', 'slug', 'name']) : null,
            'items' => $lines->all(),
            'count' => (int) $lines->sum('quantity'),
            'total' => round($lines->sum('line_total'), 2),
            'pricing' => $pricing['quote'] ?? null,
        ];
    }

    /**
     * The orderable lines of the bag priced by the engine: the quote and, for every cart item (by position), what
     * its line costs after the discount. Null when nothing in the bag can be ordered.
     *
     * @param  \Illuminate\Support\Collection<int, CartItem>  $items
     */
    private function pricing(?Cart $cart, Restaurant $restaurant, $items, ?string $at): ?array
    {
        $priced = [];
        $position = [];
        foreach ($items as $i => $item) {
            [$options, $changed] = PlateOptions::sanitize($item->plate, $item->options);
            if ($changed || $item->plate->trashed() || ! $item->plate->isOrderable()) {
                continue;
            }
            $position[count($priced)] = $i;
            $priced[] = ['plate' => $item->plate, 'options' => $options, 'quantity' => $item->quantity];
        }
        if ($priced === []) {
            return null;
        }

        $now = CarbonImmutable::now();
        $restaurant->loadMissing('openingHours');
        $servedAt = OpeningSchedule::of($restaurant)->servedAt($at, $now);
        $customer = $cart?->user_id ? User::find($cart->user_id) : null;
        $quote = (new Pricing)->quote($restaurant, $priced, $customer, $servedAt, $now);

        $byItem = [];
        foreach ($quote->lines as $row) {
            $byItem[$position[(int) $row['line']]] = [
                'unit_discount' => $row['unit_discount'], 'discount' => $row['discount'],
                'total' => $row['total'], 'promotion_id' => $row['promotion_id'],
            ];
        }

        return ['quote' => $quote->toArray(), 'byItem' => $byItem];
    }

    /**
     * Lines of a cart that can still be ordered (create() attributes, keyed by line, options brought to
     * what the plate offers today), the names of the plates that cannot, and whether options changed.
     */
    private function orderableLines(Cart $cart): array
    {
        $items = $cart->items()->with(array_map(fn ($r) => 'plate.' . $r, PlateOptions::MENU_RELATIONS))->get();
        [$ok, $gone] = $items->partition(fn (CartItem $i) => ! $i->plate->trashed() && $i->plate->isOrderable()
            && ! $this->restaurantRefusesOrders($i->plate->restaurant_id));

        $lines = collect();
        $optionsChanged = false;
        foreach ($ok as $item) {
            [$options, $changed] = PlateOptions::sanitize($item->plate, $item->options);
            $optionsChanged = $optionsChanged || $changed;
            $key = $item->plate_id . ':' . $options->key();
            $had = $lines[$key]['quantity'] ?? 0;
            $lines->put($key, [
                'plate_id' => $item->plate_id, 'options' => $options->toArray(), 'options_key' => $options->key(),
                'quantity' => min($had + $item->quantity, config('cart.max_quantity')),
            ]);
        }

        [$kept, $dropped] = self::capVariants($lines->all(), fn ($line) => $line['options_key']);

        return [
            'lines' => collect($kept),
            'removed' => $gone->map(fn (CartItem $i) => $i->plate->name)->unique()->values()->all(),
            'restaurant_id' => $ok->first()?->plate->restaurant_id,
            'optionsChanged' => $optionsChanged || $dropped,
        ];
    }

    /**
     * Keeps at most config('cart.max_variants') customised versions of each plate, in order; the plate as on
     * the menu always stays. Used where lines come from elsewhere (reorder, login), which never refuse.
     *
     * @return array{0: array, 1: bool} the lines kept (same keys) and whether some were dropped
     */
    private static function capVariants(array $lines, callable $keyOf): array
    {
        $versions = [];
        $kept = [];
        foreach ($lines as $index => $line) {
            if ($keyOf($line) !== '') {
                $versions[$line['plate_id']] = ($versions[$line['plate_id']] ?? 0) + 1;
                if ($versions[$line['plate_id']] > config('cart.max_variants')) {
                    continue;
                }
            }
            $kept[$index] = $line;
        }

        return [$kept, count($kept) !== count($lines)];
    }

    /**
     * Same restaurant: the larger quantity of each line, within the limits of a cart (portions and versions
     * of a plate). Returns whether a version of the guest had to be left out.
     */
    private function mergeLines(Cart $cart, $guestLines): bool
    {
        $current = $cart->items()->get()->keyBy(fn (CartItem $i) => $i->plate_id . ':' . $i->options_key);
        $total = (int) $current->sum('quantity');
        $versions = $current->filter(fn (CartItem $i) => $i->options_key !== '')->countBy('plate_id')->all();
        $dropped = false;
        foreach ($guestLines as $key => $line) {
            if (! $current->has($key) && $line['options_key'] !== '') {
                if (($versions[$line['plate_id']] ?? 0) >= config('cart.max_variants')) {
                    $dropped = true;

                    continue;
                }
                $versions[$line['plate_id']] = ($versions[$line['plate_id']] ?? 0) + 1;
            }
            $had = (int) ($current[$key]->quantity ?? 0);
            $wanted = min(max($had, $line['quantity']), config('cart.max_quantity'));
            $wanted = min($wanted, $had + config('cart.max_portions') - $total);
            if ($wanted <= $had) {
                continue;
            }
            $cart->items()->updateOrCreate(['plate_id' => $line['plate_id'], 'options_key' => $line['options_key']], [...$line, 'quantity' => $wanted]);
            $total += $wanted - $had;
        }

        return $dropped;
    }

    /** runs $change on the locked cart, then recomputes its restaurant and bumps the version */
    private function write(Cart $cart, callable $change): Cart
    {
        return DB::transaction(function () use ($cart, $change) {
            $locked = Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $change($locked);
            $first = $locked->items()->first();
            $locked->restaurant_id = $first ? Plate::withTrashed()->whereKey($first->plate_id)->value('restaurant_id') : null;
            $locked->version++;
            $locked->save();

            return $locked;
        });
    }

    /** @throws CartException */
    private function assertCanAdd(Cart $cart, Plate $plate, bool $replace): void
    {
        if ($plate->trashed() || ! $plate->isOrderable()) {
            throw new CartException(CartException::UNAVAILABLE, 422, __('api.cart.unavailable', ['plate' => $plate->name]));
        }
        if ($this->restaurantRefusesOrders($plate->restaurant_id)) {
            throw new CartException(CartException::NOT_ACCEPTING, 422, __('api.order.notAccepting'));
        }
        if (! $replace && $cart->restaurant_id !== null && $cart->restaurant_id !== $plate->restaurant_id) {
            throw new CartException(CartException::OTHER_RESTAURANT, 409, __('api.cart.otherRestaurant'));
        }
    }

    /** @throws CartException */
    private function checkedOptions(Plate $plate, mixed $options): PlateOptions
    {
        try {
            return PlateOptions::for($plate, $options);
        } catch (InvalidPlateOptions $e) {
            throw new CartException(CartException::BAD_OPTIONS, 422, $e->getMessage());
        }
    }

    /**
     * $quantity portions in $line (null = a new line) fit in the cart.
     *
     * @throws CartException
     */
    private function assertRoom(Cart $cart, int $quantity, ?CartItem $line): void
    {
        $others = (int) $cart->items()->when($line, fn ($q) => $q->whereKeyNot($line->id))->sum('quantity');
        if ($others + $quantity > config('cart.max_portions')) {
            throw new CartException(CartException::TOO_MANY, 422, __('api.cart.tooMany', ['max' => config('cart.max_portions')]));
        }
    }

    /**
     * A new line with the options $key fits the versions allowed for the plate ($ignoreKey = the line being
     * moved by an edit). The plate as on the menu ('') is never a version.
     *
     * @throws CartException
     */
    private function assertVariantRoom(Cart $cart, Plate $plate, string $key, ?string $ignoreKey = null): void
    {
        if ($key === '') {
            return;
        }
        $versions = $cart->items()->where('plate_id', $plate->id)->where('options_key', '!=', '')
            ->when($ignoreKey !== null, fn ($q) => $q->where('options_key', '!=', $ignoreKey))->count();
        if ($versions >= config('cart.max_variants')) {
            throw new CartException(CartException::TOO_MANY_VARIANTS, 422, __('api.cart.tooManyVariants', ['max' => config('cart.max_variants')]));
        }
    }

    // the restaurants of a banned restaurateur stay visible but take no orders (as in OrderController)
    private function restaurantRefusesOrders(int $restaurantId): bool
    {
        return Restaurant::whereKey($restaurantId)->whereHas('user', fn ($u) => $u->whereNotNull('banned_at'))->exists();
    }
}
