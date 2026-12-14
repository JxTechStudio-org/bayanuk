<?php

namespace App\Jobs\Pipeline;

use App\Enums\AnalysisStatus;
use App\Enums\DocumentStatus;
use App\Models\Analysis;
use App\Models\Document;
use App\Services\AI\AIResult;
use App\Services\AI\AIService;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\AiUnavailableException;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\AI\PromptRepository;
use App\Services\Analysis\TermCatalog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the pipeline steps that call the AI share (Technical Plan section 5):
 *
 * - Budget reached: the document pauses with ai_budget_reached. documents:resume-paused continues it.
 * - Provider down: the queue tries the job again.
 * - Invalid output: one more call, then failed with analysis_failed.
 * - Anything else: failed with analysis_failed. The technical cause stays in analyses.error_code.
 */
abstract class AiPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_ATTEMPTS_ON_INVALID_OUTPUT = 2;

    /** With $backoff, a busy provider gets about 4 minutes to recover before the document fails. */
    public int $tries = 5;

    /**
     * Two calls of bayanuk.ai.request_timeout fit inside. Must stay below retry_after in config/queue.php.
     */
    public int $timeout = 240;

    public bool $failOnTimeout = true;

    /** The document was deleted while the job waited. */
    public bool $deleteWhenMissingModels = true;

    /** @var list<int> */
    public array $backoff = [15, 30, 60, 120];

    /**
     * @param  string|null  $summaryLanguage  The interface language at upload. Only used when the analysis row is created.
     */
    public function __construct(public Document $document, public ?string $summaryLanguage = null) {}

    /**
     * The status shown while this step runs.
     */
    abstract protected function stage(): DocumentStatus;

    /**
     * The status the document has when this step starts for the first time.
     */
    abstract protected function previousStage(): DocumentStatus;

    abstract protected function process(AIService $ai, Analysis $analysis): void;

    public function handle(AIService $ai): void
    {
        // A step that already finished is not run again.
        $this->document->refresh();
        if (! in_array($this->document->status, [$this->previousStage(), $this->stage()], true)) {
            return;
        }

        $this->document->update(['status' => $this->stage(), 'status_detail' => null]);

        try {
            $this->process($ai, $this->currentAnalysis());
        } catch (AiBudgetReachedException) {
            $this->document->update(['status_detail' => 'ai_budget_reached']);
        } catch (InvalidAiOutputException|AiRequestException $e) {
            // Another try would give the same result.
            $this->failed($e);
        }
    }

    /**
     * Also called by the queue after the last try, or on a timeout.
     */
    public function failed(?Throwable $e): void
    {
        $errorCode = match (true) {
            $e instanceof InvalidAiOutputException => 'invalid_ai_output',
            $e instanceof AiRequestException => 'ai_request_failed',
            $e instanceof AiUnavailableException => 'ai_unavailable',
            default => 'unexpected_error',
        };

        // No document content in the logs: our AI exceptions hold none, others may.
        Log::error(class_basename($this).' failed', [
            'document_id' => $this->document->id,
            'error_code' => $errorCode,
            'exception' => $e === null ? null : $e::class,
            'reason' => $e !== null && $errorCode !== 'unexpected_error' ? $e->getMessage() : null,
        ]);

        $this->openAnalysis()?->update(['status' => AnalysisStatus::FAILED, 'error_code' => $errorCode]);
        $this->document->update([
            'status' => DocumentStatus::FAILED,
            'status_detail' => 'analysis_failed',
            'processing_finished_at' => now(),
        ]);
    }

    /**
     * Call the AI and check its output. Invalid output is tried once more.
     *
     * @template T
     *
     * @param  callable(): AIResult  $call
     * @param  callable(array<mixed>): T  $validate
     * @return T
     */
    protected function callAi(Analysis $analysis, callable $call, callable $validate): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $result = $call();
                $this->addUsage($analysis, $result->inputTokens, $result->outputTokens, $result->costUsd);

                return $validate($result->data);
            } catch (InvalidAiOutputException $e) {
                if ($attempt >= self::MAX_ATTEMPTS_ON_INVALID_OUTPUT) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Added in the database, because DetectFindings and IndexChunks write to the same analysis at the same time.
     */
    protected function addUsage(Analysis $analysis, int $inputTokens, int $outputTokens, float $costUsd): void
    {
        Analysis::query()->whereKey($analysis->id)->incrementEach([
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cost_usd' => $costUsd,
        ]);
    }

    /**
     * Masked page text by page number, without empty pages.
     *
     * @return array<int, string>
     */
    protected function pages(?int $limit = null): array
    {
        /** @var array<int, string> */
        return $this->document->pages()
            ->where('char_count', '>', 0)
            ->orderBy('page_number')
            ->when($limit !== null, fn ($query) => $query->limit((int) $limit))
            ->pluck('text', 'page_number')
            ->all();
    }

    /**
     * One analysis row covers all AI steps of a run, also after a pause, so it holds their total cost.
     */
    private function currentAnalysis(): Analysis
    {
        $run = [
            'status' => AnalysisStatus::RUNNING,
            'provider' => (string) config('bayanuk.ai.provider'),
            'model' => (string) config('bayanuk.ai.model'),
            'prompt_version' => app(PromptRepository::class)->version(),
            'schema_version' => TermCatalog::SCHEMA_VERSION,
        ];

        $analysis = $this->openAnalysis();
        if ($analysis !== null) {
            $analysis->update($run);

            return $analysis;
        }

        // The interface language at upload, whatever the document language (MVP Definition section 4.2).
        $language = $this->summaryLanguage ?? $this->document->user?->locale;

        return $this->document->analyses()
            ->create([...$run, 'summary_language' => $language === 'en' ? 'en' : 'ar'])
            ->refresh();
    }

    protected function openAnalysis(): ?Analysis
    {
        return $this->document->analyses()
            ->whereIn('status', [AnalysisStatus::PENDING, AnalysisStatus::RUNNING])
            ->latest('created_at')
            ->first();
    }
}
