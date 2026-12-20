<?php

namespace App\Services\Privacy;

use App\Exceptions\ApiException;
use App\Models\AccountDeletionCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Resend\Laravel\Facades\Resend;
use Throwable;

/**
 * The one-time code that proves the person deleting an account owns its email.
 * COMPLIANCE: RGT-03 (identity verified before a rights request is carried out).
 *
 * Only an HMAC of the code is stored (a plain SHA-256 of six digits is reversed in a second).
 * A code expires after a few minutes, is burned after too many wrong tries, and a new code
 * replaces the previous one. How many codes can be requested is limited per user.
 */
class AccountDeletionCodes
{
    /**
     * Create a new code, email it, and return when it expires.
     */
    public function send(User $user): AccountDeletionCode
    {
        $limiterKey = 'account-deletion-code:'.$user->id;
        $maxCodes = (int) config('bayanuk.account_deletion.max_codes_per_window');

        if (RateLimiter::tooManyAttempts($limiterKey, $maxCodes)) {
            throw new ApiException('too_many_requests', 429);
        }

        RateLimiter::hit($limiterKey, (int) config('bayanuk.account_deletion.window_minutes') * 60);

        $code = $this->issue($user);
        $minutes = (int) config('bayanuk.account_deletion.code_minutes');

        try {
            Resend::emails()->send([
                'from' => config('mail.from.name').' <'.config('mail.from.address').'>',
                'to' => [$user->email],
                'subject' => __('messages.deletion_code_subject'),
                'html' => view('emails.deletion-code', ['code' => $code, 'minutes' => $minutes])->render(),
            ]);
        } catch (Throwable $e) {
            // A code nobody received must not stay usable, and the caller must not think it was sent.
            AccountDeletionCode::query()->where('user_id', $user->id)->delete();
            report($e);

            throw new ApiException('server_error', 500);
        }

        return AccountDeletionCode::query()->where('user_id', $user->id)->sole();
    }

    /**
     * Store a new code for the user, in place of any earlier one, and return it in clear.
     * The clear code only exists in the email.
     */
    public function issue(User $user): string
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        AccountDeletionCode::query()->updateOrCreate(['user_id' => $user->id], [
            'code_hash' => $this->hash($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes((int) config('bayanuk.account_deletion.code_minutes')),
        ]);

        return $code;
    }

    /**
     * Throw unless the code is the user's current one. The code itself is removed with the account.
     */
    public function verify(User $user, string $code): void
    {
        // The count of a wrong try is saved before the error is thrown, so it is never rolled back.
        $error = DB::transaction(function () use ($user, $code): ?ApiException {
            $saved = AccountDeletionCode::query()->where('user_id', $user->id)->lockForUpdate()->first();

            if ($saved === null) {
                return new ApiException('deletion_code_invalid', 400);
            }

            if ($saved->attempts >= (int) config('bayanuk.account_deletion.max_attempts')) {
                return new ApiException('deletion_code_attempts_exceeded', 429);
            }

            if ($saved->expires_at->isPast()) {
                return new ApiException('deletion_code_expired', 410);
            }

            if (! hash_equals($saved->code_hash, $this->hash($code))) {
                $saved->increment('attempts');

                return new ApiException('deletion_code_invalid', 400);
            }

            return null;
        });

        if ($error !== null) {
            throw $error;
        }
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
