<?php

namespace App\Services\Privacy;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * When a document expires. With the keep_documents consent it has no expiry (null): it stays until the
 * user deletes it, or until a year without a visit (documents:purge-inactive).
 * COMPLIANCE: RET-01 (Jana, 2026-12-23), RET-03 (Jana, 2026-12-22).
 */
class DocumentRetention
{
    /**
     * The expiry of a new document. A null user is a guest.
     */
    public function expiryFor(?User $user): ?Carbon
    {
        if ($user === null) {
            return now()->addHours((int) config('bayanuk.retention.guest_hours'));
        }

        return $user->keep_documents ? null : $this->usualUserExpiry();
    }

    /**
     * The consent was given: the user's documents stop expiring. One that already expired is not brought
     * back, and one rejected as not a contract still goes within a day (COMPLIANCE: DATA-05).
     */
    public function keepAll(User $user): void
    {
        $this->extendable(Document::query()->where('user_id', $user->id))->update(['expires_at' => null]);
    }

    /**
     * Guest documents about to move to a user get the usual user period, from now. The same exceptions
     * as keepAll().
     *
     * @param  Builder<Document>  $guestDocuments
     */
    public function startUserPeriod(Builder $guestDocuments): void
    {
        $this->extendable($guestDocuments)->update(['expires_at' => $this->usualUserExpiry()]);
    }

    /**
     * The consent was withdrawn: the usual period starts now, so nothing is deleted at once.
     */
    public function releaseAll(User $user): void
    {
        Document::query()
            ->where('user_id', $user->id)
            ->whereNull('expires_at')
            ->update(['expires_at' => $this->usualUserExpiry()]);
    }

    public function usualUserExpiry(): Carbon
    {
        return now()->addDays((int) config('bayanuk.retention.user_days'));
    }

    /**
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    private function extendable(Builder $documents): Builder
    {
        return $documents
            ->where('expires_at', '>', now())
            ->where(fn (Builder $query) => $query
                ->whereNull('status_detail')
                ->orWhere('status_detail', '!=', 'not_employment_document'));
    }
}
