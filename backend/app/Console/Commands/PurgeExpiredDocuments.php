<?php

namespace App\Console\Commands;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Console\Command;

class PurgeExpiredDocuments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'documents:purge-expired';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge documents that have exceeded their retention period from storage and database';

    /**
     * Execute the console command.
     * Kept documents have no expires_at: documents:purge-inactive takes care of them (RET-03).
     * COMPLIANCE: RET-02 (automated deletion), RET-04 (file and rows), RET-05 (logged).
     */
    public function handle(DocumentEraser $eraser): int
    {
        $expiredDocuments = Document::query()
            ->where('expires_at', '<', now())
            ->get();

        [$purgedCount, $failedCount] = $eraser->eraseMany($expiredDocuments, DeletionReason::RETENTION_EXPIRED);

        $this->info("Purged {$purgedCount} expired documents. {$failedCount} failed.");

        return Command::SUCCESS;
    }
}
