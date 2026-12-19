<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['conversation_id', 'role', 'content', 'proposal', 'findings', 'trace', 'recall', 'scope', 'scope_restaurants', 'model', 'tokens_in', 'tokens_out', 'created_at'])]
#[WithoutTimestamps]
class AgentMessage extends Model
{
    protected $table = 'agent_messages';

    protected function casts(): array
    {
        return ['scope_restaurants' => 'array', 'proposal' => 'array', 'findings' => 'array', 'trace' => 'array', 'recall' => 'array', 'created_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }
}
