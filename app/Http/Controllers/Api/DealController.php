<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Promotions\Deals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// The offers of the home page (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1): one per restaurant, valid on the
// departure of that restaurant, for everybody or for a segment the logged-in customer is in. Read only.
class DealController extends Controller
{
    // GET /api/deals: { deals: [{ restaurant, deal }] }, at most config promotions.deals_limit
    public function index(Request $request): JsonResponse
    {
        return response()->json(['deals' => (new Deals)->home($request->user(), (int) config('promotions.deals_limit'))]);
    }
}
