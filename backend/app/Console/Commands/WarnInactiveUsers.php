<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Traits\Localizable;
use Resend\Laravel\Facades\Resend;
use Throwable;

/**
 * Emails a user once, 30 days before their kept documents are deleted for inactivity.
 * documents:purge-inactive deletes nothing until 30 days have passed since this email.
 * COMPLIANCE: RET-03 (Jana, 2026-12-23).
 */
class WarnInactiveUsers extends Command
{
    use Localizable;

    protected $signature = 'documents:warn-inactive';

    protected $description = 'Email the users whose kept documents will soon be deleted because they have not opened their account';

    public function handle(): int
    {
        $inactiveDays = (int) config('bayanuk.retention.kept_documents_inactive_days');
        $warningDays = (int) config('bayanuk.retention.kept_documents_warning_days');

        $sent = 0;
        $failed = 0;

        User::query()
            ->where('last_active_at', '<', now()->subDays(max(0, $inactiveDays - $warningDays)))
            // Not warned since the last visit.
            ->where(fn (Builder $user) => $user
                ->whereNull('kept_documents_warned_at')
                ->orWhereColumn('kept_documents_warned_at', '<=', 'last_active_at'))
            ->whereHas('documents', fn (Builder $document) => $document->whereNull('expires_at'))
            ->eachById(function (User $user) use ($inactiveDays, $warningDays, &$sent, &$failed): void {
                try {
                    // A late email still gives the full warning period.
                    $deletionDate = now()->addDays($warningDays)->max($user->last_active_at?->addDays($inactiveDays));
                    // In the user's language, and Arabic without a valid one. The view reads app()->getLocale().
                    $locale = in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar';
                    $this->withLocale($locale, fn () => $this->send($user, $warningDays, $deletionDate));
                    // Saved only after the email was accepted. Straight to the table: updated_at stays.
                    User::query()->whereKey($user->id)->toBase()->update(['kept_documents_warned_at' => now()]);
                    $sent++;
                } catch (Throwable $e) {
                    // The message of the exception can hold the address, so only its class is logged.
                    Log::error('Failed to warn an inactive user before the deletion of their kept documents', [
                        'user_id' => $user->id,
                        'exception' => $e::class,
                    ]);
                    $failed++;
                }
            });

        $this->info("Warned {$sent} inactive users. {$failed} failed.");

        return Command::SUCCESS;
    }

    private function send(User $user, int $days, Carbon $deletionDate): void
    {
        Resend::emails()->send([
            'from' => config('mail.from.name').' <'.config('mail.from.address').'>',
            'to' => [$user->email],
            'subject' => __('messages.kept_documents_warning_subject', ['days' => $days]),
            'html' => view('emails.kept-documents-warning', [
                'days' => $days,
                'date' => $deletionDate->copy()->timezone('Asia/Riyadh')->locale(app()->getLocale())->translatedFormat('j F Y'),
                'url' => rtrim((string) config('app.frontend_url'), '/').'/sign-in',
            ])->render(),
        ]);
    }
}
