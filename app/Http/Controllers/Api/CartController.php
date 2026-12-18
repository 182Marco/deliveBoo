<?php

namespace App\Http\Controllers\Api;

use App\Carts\CartException;
use App\Carts\CartService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCartToken;
use App\Order;
use App\Plate;
use App\PlateExtra;
use App\Plates\InvalidPlateOptions;
use App\Plates\PlateOptions;
use App\Promotions\Pricing;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// The cart of the site (.claude/plans/PIANO_CARRELLO.md): of the logged-in account, otherwise of the guest cookie.
// Every answer carries the whole cart ({ cart, notices }), errors included, so the site can always
// realign. Unlike POST /api/orders this API uses the real HTTP statuses (404, 409, 422).
class CartController extends Controller
{
    public function __construct(private CartService $carts)
    {
    }

    // GET /api/cart?at=: the same cart priced for a departure time (also for the other routes: `at` in the body or query)
    // GET /api/cart: never creates a cart; the notices are shown once
    public function show(Request $request): JsonResponse
    {
        $cart = $this->carts->find($request->user(), $this->token($request));
        $notices = $this->carts->pullNotices($cart);

        return $this->answer($request, $cart, notices: $notices);
    }

    // PUT /api/cart/items/{plate} { quantity, replace?, options? }: absolute quantity of the line of the plate
    // with those options ({ remove: [ingredient ids], add: { extra id: portions } }, none = as on the menu);
    // 0 removes it (add and update)
    public function update(Request $request, int $plate): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:' . config('cart.max_quantity')],
            'replace' => ['sometimes', 'boolean'],
            ...$this->optionRules(),
        ]);
        $plate = Plate::withTrashed()->findOrFail($plate);
        $quantity = (int) $data['quantity'];
        $options = $data['options'] ?? null;

        if ($quantity === 0) {
            return $this->remove($request, $plate, PlateOptions::keyOfRaw($options));
        }

        $cart = $this->carts->findOrCreate($request->user(), $this->token($request));
        try {
            $cart = $this->carts->setQuantity($cart, $plate, $quantity, (bool) ($data['replace'] ?? false), $options);
        } catch (CartException $e) {
            return $this->answer($request, $cart->fresh(), $e);
        }

        return $this->answer($request, $cart);
    }

    // DELETE /api/cart/items/{plate}?options=<options_key>: idempotent, also for a plate deleted by the
    // restaurant; no options = the line of the plate as on the menu
    public function destroy(Request $request, int $plate): JsonResponse
    {
        $key = $request->query('options', '');

        return $this->remove($request, Plate::withTrashed()->findOrFail($plate), is_string($key) ? $key : '');
    }

    // PUT /api/cart/items/{plate}/replace { from, options, quantity }: "Edit" from the bag, the line with
    // the options key "from" becomes "quantity" portions with the new options, in one write
    public function replace(Request $request, int $plate): JsonResponse
    {
        $data = $request->validate([
            'from' => ['present', 'nullable', 'string', 'max:191'],
            'quantity' => ['required', 'integer', 'min:1', 'max:' . config('cart.max_quantity')],
            ...$this->optionRules(),
        ]);
        $plate = Plate::withTrashed()->findOrFail($plate);
        $cart = $this->carts->findOrCreate($request->user(), $this->token($request));

        try {
            $cart = $this->carts->replaceLine($cart, $plate, (string) ($data['from'] ?? ''), $data['options'] ?? null, (int) $data['quantity']);
        } catch (CartException $e) {
            return $this->answer($request, $cart->fresh(), $e);
        }

        return $this->answer($request, $cart);
    }

    // DELETE /api/cart: idempotent
    public function clear(Request $request): JsonResponse
    {
        $cart = $this->carts->find($request->user(), $this->token($request));

        return $this->answer($request, $cart ? $this->carts->clear($cart) : null);
    }

    // POST /api/cart/import { items: [{ plate_id, quantity }] }: the old localStorage cart, only into an empty cart
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.plate_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:' . config('cart.max_portions')],
        ]);
        $cart = $this->carts->findOrCreate($request->user(), $this->token($request));

        return $this->answer($request, $this->carts->import($cart, $data['items']));
    }

    // POST /api/cart/reorder/{order} { replace? }: the bag becomes a past order of the account
    // (.claude/plans/PIANO_RIORDINO.md). Someone else's order is a 404: its existence is not revealed.
    public function reorder(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['replace' => ['sometimes', 'boolean']]);
        $order = Order::where('user_id', $request->user()->id)->findOrFail($order);
        $cart = $this->carts->findOrCreate($request->user(), $this->token($request));

        try {
            ['cart' => $cart, 'notices' => $notices] = $this->carts->reorder($cart, $order, (bool) ($data['replace'] ?? false));
        } catch (CartException $e) {
            return $this->answer($request, $cart->fresh(), $e);
        }

        return $this->answer($request, $cart, notices: $notices);
    }

    // POST /api/cart/fill { restaurant_id, lines: [{ plate_id, quantity }], replace? }: the bag becomes the dishes of an assistant
    // proposal (.claude/plans/PIANO_ASSISTENTE_AI.md, H). The proposal is only a suggestion of the browser: CartService::fillFrom checks it all again.
    public function fill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'restaurant_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.plate_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:' . config('cart.max_quantity')],
            'replace' => ['sometimes', 'boolean'],
        ]);
        $cart = $this->carts->findOrCreate($request->user(), $this->token($request));

        try {
            ['cart' => $cart, 'notices' => $notices] = $this->carts->fillFrom($cart, $data['restaurant_id'], $data['lines'], (bool) ($data['replace'] ?? false));
        } catch (CartException $e) {
            return $this->answer($request, $cart->fresh(), $e);
        }

        return $this->answer($request, $cart, notices: $notices);
    }

    // POST /api/cart/quote { restaurant_id, lines: [{ plate_id, quantity, options? }], at? }: prices a bag that is not in the
    // database (the old localStorage cart, CART_SERVER=false) exactly like the cart and the order do. Never writes.
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'restaurant_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.plate_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:' . config('cart.max_quantity')],
            'at' => ['sometimes', 'nullable', 'string', 'max:40'],
            ...collect($this->optionRules())->mapWithKeys(fn ($rule, $key) => ['lines.*.' . $key => $rule])->all(),
        ]);
        $restaurant = Restaurant::with('openingHours')->findOrFail($data['restaurant_id']);
        $plates = Plate::with(PlateOptions::MENU_RELATIONS)
            ->where('restaurant_id', $restaurant->id)->whereIn('id', array_column($data['lines'], 'plate_id'))->get()->keyBy('id');

        $lines = [];
        try {
            foreach ($data['lines'] as $line) {
                $plate = $plates[$line['plate_id']] ?? null;
                if ($plate === null || ! $plate->isOrderable()) {
                    continue;
                }
                $options = PlateOptions::for($plate, $line['options'] ?? null);
                $key = $plate->id . ':' . $options->key();
                $lines[$key] ??= ['plate' => $plate, 'options' => $options, 'quantity' => 0];
                $lines[$key]['quantity'] += $line['quantity'];
            }
        } catch (InvalidPlateOptions $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($lines === []) {
            return response()->json(['message' => 'No plate of this restaurant can be ordered.'], 422);
        }

        $now = CarbonImmutable::now();
        $servedAt = OpeningSchedule::of($restaurant)->servedAt($this->at($request), $now);
        $customer = $request->user()?->hasRole(User::CUSTOMER) ? $request->user() : null;

        return response()->json(['pricing' => (new Pricing)->quote($restaurant, $lines, $customer, $servedAt, $now)->toArray()]);
    }

    private function remove(Request $request, Plate $plate, string $key = ''): JsonResponse
    {
        $cart = $this->carts->find($request->user(), $this->token($request));

        return $this->answer($request, $cart ? $this->carts->removeLine($cart, $plate, $key) : null);
    }

    // the shape of the options; what the plate really offers is checked by App\Plates\PlateOptions
    private function optionRules(): array
    {
        return [
            'options' => ['sometimes', 'nullable', 'array'],
            'options.remove' => ['sometimes', 'array', 'max:' . PlateOptions::MAX_REMOVED],
            'options.remove.*' => ['integer'],
            'options.add' => ['sometimes', 'array', 'max:' . PlateOptions::MAX_EXTRAS],
            'options.add.*' => ['integer', 'min:0', 'max:' . PlateExtra::MAX_QUANTITY],
        ];
    }

    // the departure the customer chose in the bag (ISO 8601): the server validates it, a bad one is ignored
    private function at(Request $request): ?string
    {
        $at = $request->input('at', $request->query('at'));

        return is_string($at) && strlen($at) <= 40 && strtotime($at) !== false ? $at : null;
    }

    private function token(Request $request): string
    {
        return $request->attributes->get(EnsureCartToken::ATTRIBUTE);
    }

    private function answer(Request $request, $cart, ?CartException $error = null, array $notices = []): JsonResponse
    {
        $body = ['cart' => $this->carts->snapshot($cart, $request->user() !== null, $this->at($request)), 'notices' => $notices];
        if ($error !== null) {
            $body = ['code' => $error->errorCode, 'message' => $error->getMessage(), ...$body];
        }

        return response()->json($body, $error?->status ?? 200);
    }
}
