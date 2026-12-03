<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Plate;
use App\Restaurant;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// "Saved" of the Vue site (.claude/plans/PIANO_PREFERITI.md): the hearts of a customer account on restaurants and plates.
// Guests get 401 (auth:sanctum: the site shows the login invite before asking), banned accounts are
// logged out (active), partners and admins get 403 (like "My orders", the site is the customers' side).
// Writes are idempotent: a double click or two tabs never make two rows (unique pair + syncWithoutDetaching).
class SavedController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->customer($request);

        $restaurants = $user->savedRestaurants()
            ->select(['restaurants.id', 'name', 'slug', 'city', 'img', 'rating_avg', 'rating_count'])
            ->orderByDesc('saved_restaurants.created_at')->orderByDesc('saved_restaurants.id')
            ->get()
            ->map(fn (Restaurant $rest) => [
                ...$rest->only(['id', 'name', 'slug', 'city', 'img']),
                'average' => $rest->rating_avg,
                'count' => $rest->rating_count,
            ]);

        // soft-deleted plates are left out by the SoftDeletes scope (the row goes with a hard delete)
        $plates = $user->savedPlates()
            ->with('restaurant:id,name,slug')
            ->orderByDesc('saved_plates.created_at')->orderByDesc('saved_plates.id')
            ->get()
            ->map(fn (Plate $plate) => [
                'id' => $plate->id,
                'name' => $plate->name,
                'img' => $plate->img,
                'price' => $plate->price,
                'orderable' => $plate->isOrderable(),
                'restaurant' => $plate->restaurant?->only(['name', 'slug']),
            ]);

        return response()->json(['restaurants' => $restaurants, 'plates' => $plates]);
    }

    public function saveRestaurant(Request $request, int $restaurant): JsonResponse
    {
        $user = $this->customer($request);
        $user->savedRestaurants()->syncWithoutDetaching([Restaurant::findOrFail($restaurant)->id]);

        return response()->json(['saved' => true]);
    }

    public function forgetRestaurant(Request $request, int $restaurant): JsonResponse
    {
        $this->customer($request)->savedRestaurants()->detach($restaurant);

        return response()->json(['saved' => false]);
    }

    // any plate of a menu can be saved, also one not orderable right now (seasonal); never a deleted one
    public function savePlate(Request $request, int $plate): JsonResponse
    {
        $user = $this->customer($request);
        $user->savedPlates()->syncWithoutDetaching([Plate::findOrFail($plate)->id]);

        return response()->json(['saved' => true]);
    }

    public function forgetPlate(Request $request, int $plate): JsonResponse
    {
        $this->customer($request)->savedPlates()->detach($plate);

        return response()->json(['saved' => false]);
    }

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::CUSTOMER), 403);

        return $user;
    }
}
