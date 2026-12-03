<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Promotions\Deals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// GET /api/deals: the home section «Deals» (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1), the best offer
// of every restaurant the visitor can use today, "for you" first (segments of the logged-in customer)
class DealController extends Controller
{
    public function index(Request $r): JsonResponse
    {
        return response()->json(Deals::home($r->user()));
    }
}
