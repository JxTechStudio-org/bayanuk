<?php

namespace App\Services\Privacy;

use App\Enums\ConsentPurpose;
use App\Enums\DataSubjectRequestType;
use App\Models\Consent;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Gives and withdraws a user's consent for one purpose, and keeps the proof.
 * COMPLIANCE: CON-02 (separate per purpose), CON-03 (who, what, text version, when, how),
 * CON-05 (withdrawn as easily as given: the same call with granted false).
 */
class ConsentRecorder
{
    public function __construct(private readonly DocumentRetention $retention) {}

    public function set(User $user, ConsentPurpose $purpose, bool $granted, ?string $ip): ?Consent
    {
        return DB::transaction(function () use ($user, $purpose, $granted, $ip): ?Consent {
            // The lock stops two calls at the same moment from giving the same consent twice.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $active = $this->active($user, $purpose);

            if ($granted && $active === null) {
                $active = $user->consents()->create([
                    'purpose' => $purpose,
                    'text_version' => (string) config('bayanuk.consent_text_version'),
                    'method' => 'api',
                    'granted_at' => now(),
                    'ip_hash' => IpHasher::hash($ip),
                ]);
            }

            if (! $granted && $active !== null) {
                $active->update(['withdrawn_at' => now()]);
                DataSubjectRequest::recordAnswered($user, DataSubjectRequestType::WITHDRAW_CONSENT);
            }

            // The users column mirrors the consent, so the code that reads it stops at once.
            $user->forceFill([$purpose->userColumn() => $granted])->save();

            // COMPLIANCE: RET-03. Both calls change nothing when repeated.
            if ($purpose === ConsentPurpose::KEEP_DOCUMENTS) {
                $granted ? $this->retention->keepAll($user) : $this->retention->releaseAll($user);
            }

            return $this->latest($user, $purpose);
        });
    }

    /**
     * The consent that is given now, if any.
     */
    public function active(User $user, ConsentPurpose $purpose): ?Consent
    {
        return $user->consents()->where('purpose', $purpose)->whereNull('withdrawn_at')->latest('granted_at')->first();
    }

    /**
     * The last consent given for this purpose, still active or withdrawn.
     */
    public function latest(User $user, ConsentPurpose $purpose): ?Consent
    {
        return $user->consents()->where('purpose', $purpose)->latest('granted_at')->first();
    }

    /**
     * The state of one purpose, as the API shows it.
     *
     * @return array{purpose: string, granted: bool, text_version: string|null, granted_at: string|null, withdrawn_at: string|null}
     */
    public function state(User $user, ConsentPurpose $purpose): array
    {
        $consent = $this->latest($user, $purpose);

        return [
            'purpose' => $purpose->value,
            'granted' => $consent !== null && $consent->withdrawn_at === null,
            'text_version' => $consent?->text_version,
            'granted_at' => $consent?->granted_at?->toIso8601String(),
            'withdrawn_at' => $consent?->withdrawn_at?->toIso8601String(),
        ];
    }
}
