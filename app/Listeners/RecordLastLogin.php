<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;

// Every login (password, Google, sign-up, remember-me) stores users.last_login_at: one of the activity
// signals of the visitor cleanup of the public demo (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.14).
// Written without touching updated_at. Registered by Laravel's event discovery.
class RecordLastLogin
{
    public function handle(Login $event): void
    {
        $user = $event->user;
        $at = now();
        $user->newQuery()->toBase()->where($user->getKeyName(), $user->getKey())->update(['last_login_at' => $at]);
        $user->setAttribute('last_login_at', $at)->syncOriginalAttribute('last_login_at');
    }
}
