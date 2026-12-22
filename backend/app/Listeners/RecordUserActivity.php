<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Authenticated;

/**
 * Keeps users.last_active_at: the last day the user opened their account. The event fires for a
 * sign-in (magic link or Google) and for every request of an open session, so a user who stays signed
 * in counts as active too. Written at most once a day.
 * COMPLIANCE: RET-03 (kept documents are deleted after a year without a visit).
 */
class RecordUserActivity
{
    public function handle(Authenticated $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || $user->last_active_at?->isAfter(now()->subDay())) {
            return;
        }

        // Straight to the table: a visit is not a change of the account, so updated_at stays.
        User::query()->whereKey($user->id)->toBase()->update(['last_active_at' => now()]);
        $user->forceFill(['last_active_at' => now()])->syncOriginalAttribute('last_active_at');
    }
}
