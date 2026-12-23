<?php

namespace App\Console\Commands;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes the documents kept with the keep_documents consent when their owner has not opened the
 * account for a year. The account itself stays.
 * COMPLIANCE: RET-03 (Jana, 2026-12-22), RET-04 (file and rows), RET-05 (logged as account_inactive).
 */
class PurgeInactiveDocuments extends Command
{
    protected $signature = 'documents:purge-inactive';

    protected $description = 'Delete the kept documents of users who have not opened their account for a year';

    public function handle(DocumentEraser $eraser): int
    {
        $lastVisit = now()->subDays((int) config('bayanuk.retention.kept_documents_inactive_days'));

        $documents = Document::query()
            ->whereNull('expires_at')
            ->whereHas('user', fn (Builder $user) => $user->where('last_active_at', '<', $lastVisit))
            ->get();

        [$purged, $failed] = $eraser->eraseMany($documents, DeletionReason::ACCOUNT_INACTIVE);

        $this->info("Purged {$purged} documents of inactive users. {$failed} failed.");

        return Command::SUCCESS;
    }
}
