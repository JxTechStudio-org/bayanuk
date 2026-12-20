<?php

namespace App\Console\Commands;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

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
     * COMPLIANCE: RET-02 (automated deletion), RET-04 (file and rows), RET-05 (logged).
     */
    public function handle(DocumentEraser $eraser): int
    {
        $expiredDocuments = Document::query()
            ->where('expires_at', '<', now())
            ->get();

        $purgedCount = 0;
        $failedCount = 0;

        foreach ($expiredDocuments as $document) {
            try {
                $erased = $eraser->erase($document, DeletionReason::RETENTION_EXPIRED);
            } catch (Throwable $e) {
                report($e);
                $erased = false;
            }

            if (! $erased) {
                // The rows stay when the file could not be removed, and the next run tries again.
                Log::error("Failed to purge expired document {$document->id}");
                $failedCount++;

                continue;
            }

            $purgedCount++;
        }

        $this->info("Purged {$purgedCount} expired documents. {$failedCount} failed.");

        return Command::SUCCESS;
    }
}
