<?php

namespace App\Agent\Provision;

use Illuminate\Support\Facades\DB;

/**
 * The secrets the database reads (public.agent_keys, readable only by the role agent_ctx):
 *  - ctx: HMAC keys that sign the identity of every statement; several may be active, so a key can be rotated without a gap
 *  - salt: pseudonymises customers (agent.customer_ref); created once, never rotated (it would break the "returning customer" counts)
 * The application keeps the current ctx key in AGENT_CTX_SECRET (config agent.ctx_secret); nothing else leaves the database.
 */
final class Keys
{
    public const MIN_LENGTH = 32;

    /** registers the configured ctx key (if new) and creates the salt (if missing); the old ctx keys stay active until retired */
    public static function install(?string $secret = null, ?string $connection = null): void
    {
        $secret ??= config('agent.ctx_secret');
        if (! is_string($secret) || strlen($secret) < self::MIN_LENGTH) {
            throw new \RuntimeException('AGENT_CTX_SECRET must be set to at least '.self::MIN_LENGTH.' characters.');
        }
        $db = DB::connection($connection);
        $db->statement("INSERT INTO public.agent_keys (purpose, secret, active) VALUES ('ctx', ?, true) ON CONFLICT (purpose, secret) DO UPDATE SET active = true", [$secret]);
        if (! $db->selectOne("SELECT 1 AS present FROM public.agent_keys WHERE purpose = 'salt'")) {
            $db->statement("INSERT INTO public.agent_keys (purpose, secret, active) VALUES ('salt', ?, true)", [bin2hex(random_bytes(32))]);
        }
    }

    /** stops accepting every ctx key except the given one (end of a rotation) */
    public static function retireOthers(string $keep, ?string $connection = null): int
    {
        return DB::connection($connection)->update("UPDATE public.agent_keys SET active = false WHERE purpose = 'ctx' AND secret <> ?", [$keep]);
    }
}
