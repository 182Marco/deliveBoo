<?php

use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\DealController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MyOrdersController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\RestaurantController;
use App\Http\Controllers\Api\RestaurantReviewController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SavedController;
use App\Http\Controllers\Api\TypeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| Loaded by bootstrap/app.php with the "api" prefix and middleware group.
| Shapes of the responses are pinned by tests/Feature/Api/PublicApiTest.php.
*/

// all types
Route::get('/types', [TypeController::class, 'index']);

Route::controller(RestaurantController::class)->group(function () {
    // top rated restaurants
    Route::get('/restaurantsTopRated', 'restTopRated');
    // search by restaurant name (header search box): ?q=, at most 8 suggestions
    Route::get('/restaurantsSearch', 'search')->middleware('throttle:60,1');
    // restaurants by chosen types (comma separated ids)
    Route::get('/restaurants/{ids}', 'restByTypes');
    // restaurant menu
    Route::get('/restaurantsMenu/{slug}', 'restMunu');
});
// offers of the home page (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1); own throttle counter
Route::get('/deals', [DealController::class, 'index'])->middleware('throttle:60,1,deals');
// reviews of the restaurant page: summary and the visible reviews with a text, 4 per page
Route::get('/restaurants/{slug}/reviews', [RestaurantReviewController::class, 'index'])->middleware('throttle:60,1');
// departure times of the bag: open now, next opening, quarters of an hour up to 7 days ahead (.claude/plans/PIANO_PARTENZA_ORDINI.md)
Route::get('/restaurants/{slug}/departures', [RestaurantController::class, 'departures'])->middleware('throttle:60,1');

// payment driver and client token for the card form of the Payment page
Route::get('/payments/config', [PaymentController::class, 'config'])->middleware('throttle:30,1');
// receive orders: the cart is charged server side (app/Payments) before confirming.
// active: a banned account is logged out (403) instead of ordering; a logged-in customer owns the order
Route::post('/orders', [OrderController::class, 'store'])->middleware(['active', 'throttle:10,1']);

// the logged-in account of the Vue site ({ user: null } for guests; banned accounts are logged out)
Route::get('/me', [MeController::class, 'show'])->middleware(['active', 'throttle:60,1']);
// "My orders": the orders of the logged-in account (401 for guests), paginated
Route::get('/me/orders', [MyOrdersController::class, 'index'])->middleware(['auth:sanctum', 'active', 'throttle:60,1']);
// write or edit the review of a delivered order of the account (OrderPolicy@review)
Route::put('/me/orders/{order}/review', [ReviewController::class, 'upsert'])->whereNumber('order')->middleware(['auth:sanctum', 'active', 'throttle:20,1']);

// "Saved" (.claude/plans/PIANO_PREFERITI.md): hearts of a customer account on restaurants and plates (401 guests, 403 partners/admins);
// own throttle counter ("saved"), so hearts never use up the counters of other routes
Route::prefix('me/saved')->controller(SavedController::class)->middleware(['auth:sanctum', 'active', 'throttle:60,1,saved'])->group(function () {
    Route::get('/', 'index');
    Route::put('/restaurants/{restaurant}', 'saveRestaurant')->whereNumber('restaurant');
    Route::delete('/restaurants/{restaurant}', 'forgetRestaurant')->whereNumber('restaurant');
    Route::put('/plates/{plate}', 'savePlate')->whereNumber('plate');
    Route::delete('/plates/{plate}', 'forgetPlate')->whereNumber('plate');
});

// the cart of the site, in the database (.claude/plans/PIANO_CARRELLO.md): of the logged-in account, otherwise of the
// guest cookie. cart.token answers 404 while config cart.server is off and gives every browser its guest id
// own throttle counter ("cart"): unnamed throttles share one counter per client, and a click on the cart
// must never use up the 10 requests a minute of POST /api/orders
// the quote of a bag that is not in the database (CART_SERVER=false): no cart token, same counter as the cart
Route::post('/cart/quote', [CartController::class, 'quote'])->middleware(['active', 'throttle:120,1,cart']);
Route::prefix('cart')->controller(CartController::class)->middleware(['cart.token', 'active', 'throttle:120,1,cart'])->group(function () {
    Route::get('/', 'show');
    Route::delete('/', 'clear');
    Route::post('/import', 'import');
    // one-click reorder of a past order of the account (.claude/plans/PIANO_RIORDINO.md)
    Route::post('/reorder/{order}', 'reorder')->whereNumber('order')->middleware('auth:sanctum');
    // the dishes of an assistant proposal (same answers as reorder: 409 cart_not_empty until the person confirms the replacement)
    Route::post('/fill', 'fill');
    Route::put('/items/{plate}', 'update')->whereNumber('plate');
    Route::delete('/items/{plate}', 'destroy')->whereNumber('plate');
    // "Edit" of a customised line from the bag (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
    Route::put('/items/{plate}/replace', 'replace')->whereNumber('plate');
});

// AI assistant (.claude/plans/PIANO_ASSISTENTE_AI.md): one streamed answer per call. 404 while AGENT_ENABLED is off, 503 when the database
// perimeter is not sound; "active" ends the session of a banned account; own named limiters (per hour by level, then quotas in agent_usage)
Route::post('/assistant/chat', [AssistantController::class, 'chat'])->middleware(['agent.enabled', 'active', 'throttle:assistant']);
// the saved conversations of a signed-in account (ConversationPolicy: someone else's id is a 404)
Route::prefix('assistant/conversations')->controller(AssistantController::class)->middleware(['agent.enabled', 'auth:sanctum', 'active', 'throttle:60,1,assistant-conversations'])->group(function () {
    Route::get('/', 'conversations');
    Route::get('/{id}', 'conversation');
    Route::delete('/{id}', 'destroy');
});
