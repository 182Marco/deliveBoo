<?php

namespace App\Agent\Sql;

/**
 * The identity handed to PostgreSQL with every statement: `v1.<user id>.<expiry>.<hmac>`, HMAC-SHA256 with AGENT_CTX_SECRET.
 * The database (agent.uid()) checks signature, expiry and that the account exists and is not banned. A statement can set the
 * setting itself, but without the key it cannot forge another identity: a wrong value only makes it a guest.
 * A guest has no token at all.
 */
final class ContextSigner
{
    public function __construct(private ?string $secret = null, private ?int $ttl = null)
    {
        $this->secret ??= (string) config('agent.ctx_secret');
        $this->ttl ??= (int) config('agent.sql.ctx_ttl_seconds');
    }

    public function token(?int $userId, ?int $now = null): string
    {
        if ($userId === null) {
            return '';
        }
        if (strlen($this->secret) < 32) {
            throw new \RuntimeException('AGENT_CTX_SECRET is missing or too short.');
        }
        $body = 'v1.'.$userId.'.'.(($now ?? time()) + $this->ttl);

        return $body.'.'.hash_hmac('sha256', $body, $this->secret);
    }
}
