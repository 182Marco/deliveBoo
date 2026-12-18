<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// One chat of the AI assistant, owned by one account (ConversationPolicy). The id is a random UUID: knowing it is never enough.
#[Fillable(['user_id', 'title', 'locale', 'last_message_at'])]
class AgentConversation extends Model
{
    use HasUuids;

    protected $table = 'agent_conversations';

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class, 'conversation_id')->orderBy('id');
    }
}
