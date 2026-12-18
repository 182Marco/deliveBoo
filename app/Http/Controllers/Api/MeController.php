<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// The logged-in account for the Vue site (Sanctum SPA mode: same session cookie as the web pages).
// A guest gets { user: null } with 200, so the site can ask on every load without console errors;
// a banned account is logged out by the "active" middleware (403).
class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => $user ? self::payload($user) : null,
            // the site offers "log in with a test user" next to every login invite (config/demo.php)
            'demo_login' => (bool) config('demo.enabled'),
            // the AI assistant button of the site (AGENT_ENABLED; the API itself answers 404 while it is off)
            'assistant' => (bool) config('agent.enabled'),
        ]);
    }

    /** only what the header and the checkout need: never password, tokens, Google id or ban data */
    public static function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'phone' => $user->phone,
            // the checkout proposes the address of the last order (customers only, their own orders)
            'last_address' => $user->hasRole(User::CUSTOMER)
                ? $user->orders()->latest()->latest('id')->value('customer_address')
                : null,
            // "Order again" of the account menu (.claude/plans/PIANO_RIORDINO.md): the last order of a restaurant that still exists
            'last_order' => $user->hasRole(User::CUSTOMER) ? self::lastOrder($user) : null,
            'role' => $user->role,
            // where the account menu sends partners and admins (the site is the customers' home)
            'home' => $user->homePath(),
            // Google photo when there is one, otherwise the svg-avatar of the seed
            'avatar_url' => $user->avatar_url,
            'avatar_seed' => $user->avatarSeed(),
            'avatar_overrides' => (object) $user->avatarOverrides(),
        ];
    }

    /** id and restaurant of the newest order whose restaurant still exists, or null */
    private static function lastOrder(User $user): ?array
    {
        $order = $user->orders()->whereNotNull('restaurant_id')->with('restaurant:id,name,slug')
            ->latest()->latest('id')->first(['id', 'restaurant_id', 'created_at']);

        return $order?->restaurant ? ['id' => $order->id, 'restaurant' => $order->restaurant->only(['name', 'slug'])] : null;
    }
}
