<?php

namespace App\Http\Controllers\Api;

use App\Carts\CartService;
use App\Http\Controllers\Controller;
use App\Mail\OrderedMessage;
use App\Order;
use App\Payments\PaymentGateway;
use App\Plate;
use App\PlateExtra;
use App\Plates\InvalidPlateOptions;
use App\Plates\PlateOptions;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class OrderController extends Controller
{
    // validate the cart, charge it server side, save the order and send the confirmation mail
    public function store(Request $r, PaymentGateway $gateway): JsonResponse
    {
        // manual Validator on purpose: Payment.vue expects 200 + {errors}, not a 422
        $validator = Validator::make($r->all(), [
            'customer_name' => 'required|string|max:255',
            'customer_lastName' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'customer_phone' => 'required|string|max:20',
            'customer_address' => 'required|string|max:255',
            'restaurant_id' => 'required|integer|exists:restaurants,id',
            // the bag: lines with their options (.claude/plans/PIANO_PERSONALIZZAZIONE.md), or the older
            // format with one plate id per portion (the plates as on the menu)
            'lines' => 'required_without:plates|array|min:1|max:100',
            'lines.*.plate_id' => 'required|integer',
            'lines.*.quantity' => 'required|integer|min:1|max:' . config('cart.max_quantity'),
            'lines.*.options' => 'sometimes|nullable|array',
            'lines.*.options.remove' => 'sometimes|array|max:' . PlateOptions::MAX_REMOVED,
            'lines.*.options.remove.*' => 'integer',
            'lines.*.options.add' => 'sometimes|array|max:' . PlateOptions::MAX_EXTRAS,
            'lines.*.options.add.*' => 'integer|min:0|max:' . PlateExtra::MAX_QUANTITY,
            'plates' => 'required_without:lines|array|min:1|max:100',
            'plates.*' => 'integer',
            'payment_nonce' => 'required|string|max:255',
            // departure chosen in the bag (ISO 8601); none = as soon as possible
            'scheduled_for' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()]);
        }

        // D4 (.claude/plans/PIANO_AUTH_CLIENTI.md): the restaurants of a banned restaurateur stay visible but take no orders
        if (Restaurant::whereKey($r->restaurant_id)->whereHas('user', fn ($u) => $u->whereNotNull('banned_at'))->exists()) {
            return response()->json(['errors' => ['restaurant_id' => [__('api.order.notAccepting')]]]);
        }

        // the amount is never taken from the client: it is the sum of the prices in the db, extras included.
        // Lines with the same plate and the same options become one order line with their quantity.
        $wanted = $this->wantedLines($r);
        if (array_sum(array_column($wanted, 'quantity')) > config('cart.max_portions')) {
            return response()->json(['errors' => ['plates' => [__('api.cart.tooMany', ['max' => config('cart.max_portions')])]]]);
        }
        $plates = Plate::where('restaurant_id', $r->restaurant_id)
            ->whereIn('id', array_unique(array_column($wanted, 'plate_id')))
            ->with(['ingredientList', 'extras.ingredient'])
            ->get()
            ->keyBy('id');
        if ($plates->count() !== count(array_unique(array_column($wanted, 'plate_id')))) {
            return response()->json(['errors' => ['plates' => [__('api.order.notOnMenu')]]]);
        }
        $notOrderable = $plates->reject(fn (Plate $p) => $p->isOrderable())->pluck('name');
        if ($notOrderable->isNotEmpty()) {
            return response()->json(['errors' => ['plates' => [__('api.order.notAvailable', ['plates' => $notOrderable->implode(', ')])]]]);
        }
        $lines = [];
        try {
            foreach ($wanted as $line) {
                $options = PlateOptions::for($plates[$line['plate_id']], $line['options']);
                $key = $line['plate_id'] . ':' . $options->key();
                $lines[$key] ??= ['plate' => $plates[$line['plate_id']], 'options' => $options, 'quantity' => 0];
                $lines[$key]['quantity'] += $line['quantity'];
            }
        } catch (InvalidPlateOptions $e) {
            return response()->json(['errors' => ['plates' => [$e->getMessage()]]]);
        }
        $scheduledFor = $this->departure(Restaurant::with('openingHours')->findOrFail($r->restaurant_id), $r->input('scheduled_for'));
        if ($scheduledFor === false) {
            return response()->json(['errors' => ['scheduled_for' => [__('api.order.badDeparture')]]]);
        }
        $amount = round(collect($lines)->sum(fn ($line) => $line['quantity'] * $line['options']->unitPrice()), 2);

        // the order exists before the charge: a failed or interrupted payment leaves a trace
        $order = DB::transaction(function () use ($r, $amount, $lines, $gateway, $scheduledFor) {
            $order = new Order($r->only([
                'customer_name', 'customer_lastName', 'customer_email', 'customer_phone', 'customer_address', 'restaurant_id',
            ]));
            // a logged-in customer owns the order (step 7.1); guests, partners and admins order as guests
            $order->user_id = $r->user()?->hasRole(User::CUSTOMER) ? $r->user()->id : null;
            $order->price = $amount;
            $order->scheduled_for = $scheduledFor;
            $order->status = Order::PENDING;
            $order->payment_driver = $gateway->driver();
            $order->save();
            // one line per plate and options, with the unit price paid (extras included) and the names and
            // surcharges of the options: the history survives later changes of the menu
            foreach ($lines as $line) {
                $order->plates()->attach($line['plate']->id, [
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['options']->unitPrice(),
                    'options' => ($details = $line['options']->describe()) ? json_encode($details) : null,
                    'options_key' => $line['options']->key(),
                ]);
            }

            return $order;
        });

        try {
            $result = $gateway->charge($amount, $r->payment_nonce, 'DB-' . $order->id);
        } catch (\Throwable $e) {
            // provider unreachable: the order stays pending for a later reconciliation
            Log::error('Payment gateway error', ['order' => $order->id, 'exception' => $e]);

            return response()->json(['errors' => ['payment' => [__('api.payment.unavailable')]]]);
        }

        if (! $result->successful) {
            $order->forceFill(['status' => Order::FAILED, 'payment_error' => $result->message])->save();

            return response()->json(['errors' => ['payment' => [__('api.payment.declined', ['reason' => $result->message])]]]);
        }

        $order->forceFill(['status' => Order::PAID, 'transaction_id' => $result->transactionId, 'fulfillment_status' => Order::RECEIVED])->save();

        // the server cart (.claude/plans/PIANO_CARRELLO.md) is emptied only once the payment went through;
        // like the mail, a failure here must not turn a paid order into an error
        if (config('cart.server')) {
            try {
                $token = $r->cookie(config('cart.cookie'));
                app(CartService::class)->clearFor($r->user(), is_string($token) ? $token : null);
            } catch (\Throwable $e) {
                Log::warning('Cart not emptied after order', ['order' => $order->id, 'exception' => $e]);
            }
        }

        $data = [...$order->only(['id', 'restaurant_id', 'price', 'customer_name', 'customer_lastName', 'customer_email', 'customer_phone', 'customer_address', 'status', 'transaction_id']), 'scheduled_for' => $order->scheduled_for?->toIso8601ZuluString(), 'plates' => collect($lines)->flatMap(fn ($line) => array_fill(0, $line['quantity'], $line['plate']->id))->values()->all()];

        // the payment is done: a mail failure must not turn it into an error for the customer
        try {
            Mail::to($order->customer_email)->send(new OrderedMessage($data));
        } catch (\Throwable $e) {
            Log::warning('Order mail not sent', ['order' => $order->id, 'exception' => $e]);
        }

        return response()->json($data);
    }

    /**
     * The lines asked by the client: { plate_id, quantity, options } from "lines", or one per plate
     * of the older "plates" format (one id per portion, no options).
     *
     * @return array<int, array{plate_id:int, quantity:int, options:mixed}>
     */
    private function wantedLines(Request $r): array
    {
        if ($r->has('lines')) {
            return array_map(fn ($line) => [
                'plate_id' => (int) $line['plate_id'],
                'quantity' => (int) $line['quantity'],
                'options' => $line['options'] ?? null,
            ], $r->input('lines'));
        }

        return collect(array_count_values(array_map('intval', $r->plates)))
            ->map(fn ($qty, $id) => ['plate_id' => $id, 'quantity' => $qty, 'options' => null])->values()->all();
    }

    /**
     * When the order leaves (.claude/plans/PIANO_PARTENZA_ORDINI.md): null = at once (the restaurant is open),
     * the next opening when it is closed, or the time chosen by the customer: within 7 days and while
     * the restaurant is open (false = refused). A chosen time already gone while paying = the default.
     */
    private function departure(Restaurant $restaurant, ?string $chosen): CarbonImmutable|false|null
    {
        $now = CarbonImmutable::now();
        $hours = OpeningSchedule::of($restaurant);
        if ($chosen !== null) {
            $at = CarbonImmutable::parse($chosen)->utc()->startOfMinute();
            if ($at > $now) {
                return $at <= $now->addDays(OpeningSchedule::DAYS_AHEAD) && $hours->isOpenAt($at) ? $at : false;
            }
        }
        $next = $hours->nextOpening($now);

        return $next === null || $next->equalTo($now) ? null : $next;
    }
}
