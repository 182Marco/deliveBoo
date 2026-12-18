<?php

namespace App\Agent\Sql;

use App\User;

/**
 * Who the agent works for: derived from the authenticated session, never from anything the model or the browser sends.
 * The level only decides which views are documented and how many rows come back; what the database shows is decided by the
 * database from the signed identity (a wrong level here can never give more than the account really has).
 */
final class Actor
{
    public const GUEST = 'guest';

    public const CUSTOMER = 'customer';

    public const PARTNER = 'partner';

    public const ADMIN = 'admin';

    private function __construct(public readonly ?int $userId, public readonly string $level) {}

    public function isGuest(): bool
    {
        return $this->userId === null;
    }

    public static function guest(): self
    {
        return new self(null, self::GUEST);
    }

    public static function forUser(?User $user): self
    {
        if ($user === null || $user->isBanned()) {
            return self::guest();
        }

        return new self((int) $user->id, match ($user->role) {
            User::ADMIN => self::ADMIN,
            User::RESTAURATEUR => self::PARTNER,
            default => self::CUSTOMER,
        });
    }

    /** an actor for tests and the console: the level is only the presentation, the identity is what counts */
    public static function of(int $userId, string $level): self
    {
        return new self($userId, $level);
    }

    /** the views of the manifest this level is told about (levels of Manifest::views) */
    public function viewLevels(): array
    {
        return match ($this->level) {
            self::GUEST => ['public'],
            self::CUSTOMER => ['public', 'own'],
            self::PARTNER => ['public', 'own', 'business'],
            default => ['public', 'own', 'business', 'admin'],
        };
    }
}
