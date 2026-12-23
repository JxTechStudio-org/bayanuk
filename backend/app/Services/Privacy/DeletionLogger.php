<?php

namespace App\Services\Privacy;

use App\Enums\DeletedDataCategory;
use App\Enums\DeletionMethod;
use App\Enums\DeletionReason;
use App\Models\DeletionLog;

/**
 * Writes one deletion_logs row for each deletion: what (the category, never the content), when,
 * how and why. COMPLIANCE: RET-05.
 */
class DeletionLogger
{
    public function document(string $documentId, DeletionReason $reason): void
    {
        $this->record(DeletedDataCategory::DOCUMENT, $reason, documentId: $documentId, fileDeleted: true);
    }

    /**
     * Nothing is written for a purge that removed no row.
     */
    public function record(
        DeletedDataCategory $category,
        DeletionReason $reason,
        DeletionMethod $method = DeletionMethod::HARD_DELETE,
        int $count = 1,
        ?string $documentId = null,
        ?bool $fileDeleted = null,
    ): void {
        if ($count < 1) {
            return;
        }

        DeletionLog::create([
            'data_category' => $category,
            'document_id' => $documentId,
            'reason' => $reason,
            'method' => $method,
            'file_deleted' => $fileDeleted,
            'record_count' => $count,
            'deleted_at' => now(),
        ]);
    }
}
