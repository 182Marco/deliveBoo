<?php

namespace App\Policies;

use App\Promotion;
use App\User;

// a promotion belongs to whoever owns its restaurant; a banned owner manages nothing
// (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.1)
class PromotionPolicy
{
    public function manage(User $user, Promotion $promotion): bool
    {
        $restaurant = $promotion->restaurant;

        return ! $user->isBanned() && $restaurant !== null && $user->can('manage', $restaurant);
    }
}
