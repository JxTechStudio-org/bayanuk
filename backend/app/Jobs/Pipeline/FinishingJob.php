<?php

namespace App\Jobs\Pipeline;

use App\Enums\DocumentStatus;
use App\Services\AI\AIService;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use Illuminate\Bus\Batchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What DetectFindings and IndexChunks share. They run at the same time after the analysis, and the user
 * already has a result, so a failure is logged and the document still becomes ready (Technical Plan section 5).
 */
abstract class FinishingJob extends AiPipelineJob
{
    use Batchable;

    /** Fewer tries than the steps before: the user is waiting for a result that is already there. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 20];

    protected function stage(): DocumentStatus
    {
        return DocumentStatus::INDEXING;
    }

    protected function previousStage(): DocumentStatus
    {
        return DocumentStatus::INDEXING;
    }

    public function handle(AIService $ai): void
    {
        $this->document->refresh();
        $analysis = $this->openAnalysis();
        if ($this->document->status !== DocumentStatus::INDEXING || $analysis === null) {
            return;
        }

        // status_detail is not cleared here: the other job may have just paused the document.
        try {
            $this->process($ai, $analysis);
        } catch (AiBudgetReachedException) {
            $this->document->update(['status_detail' => 'ai_budget_reached']);
        } catch (InvalidAiOutputException|AiRequestException $e) {
            // Another try would give the same result.
            $this->failed($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        // Class names only: the message of an unexpected error may hold document content.
        Log::error(class_basename($this).' failed, the document continues without it', [
            'document_id' => $this->document->id,
            'exception' => $e === null ? null : $e::class,
        ]);
    }
}
