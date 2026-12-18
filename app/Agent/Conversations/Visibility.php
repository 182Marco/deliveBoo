<?php

namespace App\Agent\Conversations;

use App\AgentMessage;
use App\Agent\Sql\Actor;
use App\Restaurant;
use App\User;

/**
 * Permissions are checked again every time a stored conversation is read or sent back to the model (plan G.4). An answer written at a
 * higher level, or about restaurants the account no longer owns, is replaced by a placeholder and never reaches the model again.
 * The real data cannot be recovered from the chat anyway: every new question goes through the database rules.
 */
final class Visibility
{
    private const RANK = [Actor::GUEST => 0, Actor::CUSTOMER => 1, Actor::PARTNER => 2, Actor::ADMIN => 3];

    /** @var list<int> */
    private array $owned;

    private int $rank;

    public function __construct(User $user)
    {
        $actor = Actor::forUser($user);
        $this->rank = self::RANK[$actor->level];
        $this->owned = $actor->level === Actor::PARTNER
            ? Restaurant::where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    public function allows(AgentMessage $message): bool
    {
        if ($message->role === 'user') {
            return true;
        }
        $needed = self::RANK[$message->scope] ?? 3;
        if ($needed > $this->rank) {
            return false;
        }
        if ($message->scope === Actor::PARTNER && $this->rank === self::RANK[Actor::PARTNER]) {
            return array_diff(array_map('intval', $message->scope_restaurants ?? []), $this->owned) === [];
        }

        return true;
    }

    /**
     * @param  iterable<AgentMessage>  $messages
     * @return list<array{id: int, role: string, content: string, proposal: array|null, findings: array|null, trace: array|null, masked: bool, created_at: string|null}>
     */
    public function present(iterable $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $ok = $this->allows($m);
            $out[] = ['id' => $m->id, 'role' => $m->role, 'content' => $ok ? $m->content : '', 'proposal' => $ok ? $m->proposal : null, 'findings' => $ok ? $m->findings : null, 'trace' => $ok ? $m->trace : null, 'masked' => ! $ok, 'created_at' => $m->created_at?->toIso8601String()];
        }

        return $out;
    }

    /**
     * What goes back to the model: plain turns only, a masked answer takes its question with it.
     *
     * @param  iterable<AgentMessage>  $messages
     * @return list<array{role: string, content: string}>
     */
    public function history(iterable $messages, int $turns): array
    {
        $list = is_array($messages) ? $messages : iterator_to_array($messages, false);
        $keep = [];
        foreach ($list as $i => $m) {
            if (! $this->allows($m)) {
                continue;
            }
            if ($m->role === 'user' && isset($list[$i + 1]) && ! $this->allows($list[$i + 1])) {
                continue;
            }
            $keep[] = ['role' => $m->role, 'content' => $m->content];
        }

        return array_slice($keep, -$turns);
    }

    /** @return list<int> the restaurants to remember with a partner-level answer */
    public function ownedNow(): array
    {
        return $this->owned;
    }
}
