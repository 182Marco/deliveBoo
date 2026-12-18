<?php

namespace App\Policies;

use App\AgentConversation;
use App\User;

// a conversation belongs to its account and nobody else (the API answers 404, not 403, so ids are never confirmed)
class ConversationPolicy
{
    public function manage(User $user, AgentConversation $conversation): bool
    {
        return ! $user->isBanned() && (int) $conversation->user_id === (int) $user->id;
    }
}
