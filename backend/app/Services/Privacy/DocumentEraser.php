<?php

namespace App\Services\Privacy;

use App\Enums\DeletedDataCategory;
use App\Enums\DeletionReason;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes a document everywhere: the file in RustFS first, then its rows (the cascade removes pages,
 * chunks, analyses, findings, chat and feedback), with one deletion_logs row.
 * COMPLIANCE: RET-04 (every copy), RET-05 (logged).
 */
class DocumentEraser
{
    public function __construct(private readonly DeletionLogger $deletions) {}

    /**
     * False when the file could not be removed: the rows are kept, so nothing points to a file that
     * still exists without a record of it.
     */
    public function erase(Document $document, DeletionReason $reason): bool
    {
        if (! $this->deleteFile($document)) {
            return false;
        }

        DB::transaction(function () use ($document, $reason) {
            $this->deletions->document($document->id, $reason);
            $document->delete();
        });

        return true;
    }

    /**
     * Erase each document. One that fails does not stop the others: its rows stay, and the next run
     * of the purge tries again.
     *
     * @param  iterable<Document>  $documents
     * @return array{int, int} how many were erased, and how many failed
     */
    public function eraseMany(iterable $documents, DeletionReason $reason): array
    {
        $erasedCount = 0;
        $failedCount = 0;

        foreach ($documents as $document) {
            try {
                $erased = $this->erase($document, $reason);
            } catch (Throwable $e) {
                report($e);
                $erased = false;
            }

            if ($erased) {
                $erasedCount++;
            } else {
                Log::error("Failed to purge document {$document->id} ({$reason->value})");
                $failedCount++;
            }
        }

        return [$erasedCount, $failedCount];
    }

    /**
     * Remove the file and everything read from a document, and keep only its status row, without the
     * file name, so the frontend can still show why it was rejected. That row goes with the next
     * purge, at most one guest retention period later. COMPLIANCE: DATA-05.
     *
     * False when the file could not be removed: nothing changes, and the purge tries again.
     */
    public function eraseContent(Document $document, DeletionReason $reason): bool
    {
        if (! $this->deleteFile($document)) {
            return false;
        }

        $latestExpiry = now()->addHours((int) config('bayanuk.retention.guest_hours'));

        DB::transaction(function () use ($document, $reason, $latestExpiry) {
            // The cascades remove terms, findings, feedback and chat messages.
            $document->pages()->delete();
            $document->chunks()->delete();
            $document->analyses()->delete();
            $document->chatSessions()->delete();

            $document->update([
                'original_filename' => '',
                'expires_at' => $document->expires_at?->min($latestExpiry) ?? $latestExpiry,
            ]);

            $this->deletions->record(DeletedDataCategory::DOCUMENT_CONTENT, $reason, documentId: $document->id, fileDeleted: true);
        });

        return true;
    }

    /**
     * Delete the stored file and confirm it is gone. A file that is already gone counts as deleted.
     */
    public function deleteFile(Document $document): bool
    {
        if ($document->storage_key === '') {
            return true;
        }

        $disk = Storage::disk('s3');

        try {
            if (! $disk->exists($document->storage_key)) {
                return true;
            }

            return $disk->delete($document->storage_key) && $disk->missing($document->storage_key);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
