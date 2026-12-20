<?php

namespace App\Jobs\Pipeline;

use App\Enums\AnalysisStatus;
use App\Enums\DeletionReason;
use App\Enums\DocumentLanguage;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Analysis;
use App\Services\AI\AIService;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Support\Facades\Log;

/**
 * Step 3 in the document processing pipeline (Technical Plan section 5).
 *
 * Reads the first pages only. Anything other than a job offer or an employment contract
 * is rejected with not_employment_document.
 */
class ClassifyDocument extends AiPipelineJob
{
    protected function stage(): DocumentStatus
    {
        return DocumentStatus::CLASSIFYING;
    }

    protected function previousStage(): DocumentStatus
    {
        return DocumentStatus::EXTRACTING;
    }

    protected function process(AIService $ai, Analysis $analysis): void
    {
        $pages = $this->pages((int) config('bayanuk.ai.classify_pages'));

        [$type, $language] = $this->callAi(
            $analysis,
            fn () => $ai->classify($this->document, $pages),
            $this->validate(...),
        );

        $this->document->update(['document_type' => $type, 'language' => $language]);

        if ($type === DocumentType::OTHER) {
            $analysis->update(['status' => AnalysisStatus::FAILED, 'error_code' => 'not_employment_document']);
            $this->document->update([
                'status' => DocumentStatus::REJECTED,
                'status_detail' => 'not_employment_document',
                'processing_finished_at' => now(),
            ]);

            // COMPLIANCE: DATA-05. Not kept: the file and its content go now, the status row stays.
            // If the file cannot be removed, the document keeps its normal expiry and the purge retries.
            if (! app(DocumentEraser::class)->eraseContent($this->document, DeletionReason::DOCUMENT_REJECTED)) {
                Log::warning("Rejected document {$this->document->id}: file not deleted yet");
            }

            return;
        }

        AnalyzeDocument::dispatch($this->document);
    }

    /**
     * @param  array<mixed>  $data
     * @return array{DocumentType, DocumentLanguage}
     */
    private function validate(array $data): array
    {
        $type = is_string($data['document_type'] ?? null) ? DocumentType::tryFrom($data['document_type']) : null;
        $language = is_string($data['language'] ?? null) ? DocumentLanguage::tryFrom($data['language']) : null;

        if ($type === null || $language === null) {
            throw new InvalidAiOutputException('Invalid classification');
        }

        return [$type, $language];
    }
}
