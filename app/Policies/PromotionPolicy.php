<?php

namespace App\Policies;

use App\Promotion;
use App\User;

// partner hub: a restaurateur manages only the promotions of his own restaurants
class PromotionPolicy
{
    public function manage(User $user, Promotion $promotion): bool
    {
        $owner = $promotion->restaurant?->user_id;

        return ! $user->isBanned() && $owner !== null && (int) $owner === (int) $user->id;
    }
}
