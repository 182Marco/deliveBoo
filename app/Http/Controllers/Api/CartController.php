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
use App\Promotions\PromotionEngine;
use App\Promotions\Pricing;
use App\Restaurant;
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

    // POST /api/cart/quote { lines: [{ plate_id, quantity, options }], at }: the price with the promotions of a bag
    // kept in the browser (CART_SERVER=false), the same "pricing" the server cart carries. Reads nothing of a cart.
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.plate_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:' . config('cart.max_quantity')],
            'at' => ['sometimes', 'nullable', 'string', 'max:40'],
            ...collect($this->optionRules())->mapWithKeys(fn ($rule, $key) => ['lines.*.' . $key => $rule])->all(),
        ]);
        $plates = Plate::whereIn('id', array_column($data['lines'], 'plate_id'))
            ->with(PlateOptions::MENU_RELATIONS)->get()->keyBy('id');
        $restaurants = $plates->pluck('restaurant_id')->unique();
        if ($plates->count() !== count(array_unique(array_column($data['lines'], 'plate_id'))) || $restaurants->count() !== 1) {
            return response()->json(['code' => 'not_on_menu', 'message' => __('api.order.notOnMenu')], 422);
        }
        $lines = [];
        try {
            foreach ($data['lines'] as $line) {
                $plate = $plates[(int) $line['plate_id']];
                $options = PlateOptions::for($plate, $line['options'] ?? null);
                $lines[] = PromotionEngine::line($plate->id . ':' . $options->key(), $plate, (int) $line['quantity'], $options->unitPrice());
            }
        } catch (InvalidPlateOptions $e) {
            return response()->json(['code' => 'invalid_options', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['pricing' => Pricing::quote(Restaurant::findOrFail($restaurants->first()), $lines, $request->user(), $data['at'] ?? null)->toArray()]);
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

    private function token(Request $request): string
    {
        return $request->attributes->get(EnsureCartToken::ATTRIBUTE);
    }

    private function answer(Request $request, $cart, ?CartException $error = null, array $notices = []): JsonResponse
    {
        // "at" = the departure chosen in the bag (query or body), checked by the server, ignored when refused
        $snapshot = $this->carts->snapshot($cart, $request->user(), $request->input('at'));
        $body = ['cart' => $snapshot, 'notices' => [...$notices, ...$this->carts->endedPromotions($cart, $snapshot['pricing'])]];
        if ($error !== null) {
            $body = ['code' => $error->errorCode, 'message' => $error->getMessage(), ...$body];
        }

        return response()->json($body, $error?->status ?? 200);
    }
}
