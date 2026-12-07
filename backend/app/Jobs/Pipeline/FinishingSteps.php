<?php

namespace App\Jobs\Pipeline;

use App\Enums\AnalysisStatus;
use App\Enums\DocumentStatus;
use App\Models\Document;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Steps 5 to 7 of the pipeline (Technical Plan section 5): DetectFindings and IndexChunks run in
 * parallel, and when both have ended the document is marked ready.
 */
final class FinishingSteps
{
    public static function start(Document $document): void
    {
        $id = $document->id;

        Bus::batch([new DetectFindings($document), new IndexChunks($document)])
            ->name('finish-document')
            ->allowFailures()
            ->finally(static function () use ($id): void {
                FinishingSteps::markReady($id);
            })
            ->dispatch();
    }

    public static function markReady(string $documentId): void
    {
        DB::transaction(function () use ($documentId): void {
            $document = Document::query()->lockForUpdate()->find($documentId);

            // Deleted meanwhile, or paused by the daily AI budget: documents:resume-paused starts both steps again.
            if ($document?->status !== DocumentStatus::INDEXING || $document->status_detail === 'ai_budget_reached') {
                return;
            }

            $document->analyses()->where('status', AnalysisStatus::RUNNING)->update(['status' => AnalysisStatus::SUCCEEDED]);
            $document->update([
                'status' => DocumentStatus::READY,
                'status_detail' => null,
                'processing_finished_at' => now(),
            ]);
        });
    }
}
