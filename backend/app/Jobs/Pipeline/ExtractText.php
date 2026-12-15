<?php

namespace App\Jobs\Pipeline;

use App\Enums\DocumentStatus;
use App\Enums\ExtractionMethod;
use App\Models\Document;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\Extraction\ExtractedPage;
use App\Services\Extraction\OcrExtractor;
use App\Services\Extraction\PageCounter;
use App\Services\Extraction\PdfTextExtractor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Step 2 in the document processing pipeline (Technical Plan section 5).
 *
 * Extracts text per page from PDF documents, performs OCR / Vision fallback for
 * scanned or unreadable pages, normalizes numerals, masks PII, and persists
 * extracted pages to document_pages.
 *
 * Status: extracting during this step.
 * On failure: document status becomes failed with status_detail = 'file_unreadable'.
 * If daily AI budget is reached during Vision fallback: pauses with status_detail = 'ai_budget_reached'.
 */
class ExtractText implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Pages are saved with updateOrCreate, so running the step again is safe. */
    public int $tries = 2;

    /**
     * 30 scanned pages take about one minute of OCR (bayanuk.ocr.parallel_pages). Must stay below
     * retry_after in config/queue.php.
     */
    public int $timeout = 240;

    public bool $failOnTimeout = true;

    /** The document was deleted while the job waited. */
    public bool $deleteWhenMissingModels = true;

    /**
     * The interface language at upload, passed on to ClassifyDocument. Not promoted in the constructor,
     * so a job queued before this property existed still runs.
     */
    public ?string $summaryLanguage = null;

    public function __construct(public Document $document, ?string $summaryLanguage = null)
    {
        $this->summaryLanguage = $summaryLanguage;
    }

    public function handle(
        ?PdfTextExtractor $pdfExtractor = null,
        ?OcrExtractor $ocrExtractor = null,
        ?PageCounter $pageCounter = null,
    ): void {
        $pdfExtractor = $pdfExtractor ?? app(PdfTextExtractor::class);
        $ocrExtractor = $ocrExtractor ?? app(OcrExtractor::class);
        $pageCounter = $pageCounter ?? app(PageCounter::class);

        // 1. Mark status as extracting so frontend polling shows Stage 2 "Reading document"
        $this->document->update([
            'status' => DocumentStatus::EXTRACTING,
        ]);

        $disk = Storage::disk('s3');
        if (! $disk->exists($this->document->storage_key)) {
            $this->markFailedAsUnreadable();

            return;
        }

        $fileContent = $disk->get($this->document->storage_key);
        if ($fileContent === null) {
            $this->markFailedAsUnreadable();

            return;
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'bayanuk_extract_');
        if ($tmpPath === false) {
            $this->markFailedAsUnreadable();

            return;
        }

        file_put_contents($tmpPath, $fileContent);

        try {
            $totalPages = $this->document->page_count ?? $pageCounter->count($tmpPath, $this->document->mime_type);
            if ($totalPages <= 0) {
                $this->markFailedAsUnreadable();

                return;
            }

            if ($this->document->page_count === null) {
                $this->document->update(['page_count' => $totalPages]);
            }

            /** @var array<int, ExtractedPage> $extractedPages */
            $extractedPages = [];
            $hasAnyReadableText = false;

            for ($page = 1; $page <= $totalPages; $page++) {
                $extractedPages[$page] = $pdfExtractor->extractPage($tmpPath, $page);
            }

            // The pages without a text layer are read by OCR, several at a time.
            $scannedPages = array_keys(array_filter($extractedPages, fn (ExtractedPage $page): bool => $page->needsOcr));
            if ($scannedPages !== []) {
                $extractedPages = array_replace($extractedPages, $ocrExtractor->extractPages($tmpPath, $scannedPages, $this->document));

                // If daily AI budget was reached during Gemini Vision fallback, pause processing
                $this->document->refresh();
                if ($this->document->status_detail === 'ai_budget_reached') {
                    return;
                }
            }

            foreach ($extractedPages as $extractedPage) {
                if ($extractedPage->charCount > 0 && trim($extractedPage->text) !== '') {
                    $hasAnyReadableText = true;
                }
            }

            // If no readable text could be extracted across all pages, mark as failed
            if (! $hasAnyReadableText) {
                $this->markFailedAsUnreadable();

                return;
            }

            // Persist all extracted pages to document_pages table
            $pdfExtractor->saveAllPages($this->document, $extractedPages);

            // Mark document as scanned if any page required OCR / Vision
            $isScanned = false;
            foreach ($extractedPages as $extractedPage) {
                if ($extractedPage->extractionMethod !== ExtractionMethod::TEXT_LAYER) {
                    $isScanned = true;
                    break;
                }
            }

            if ($isScanned && ! $this->document->is_scanned) {
                $this->document->update(['is_scanned' => true]);
            }
        } catch (AiBudgetReachedException) {
            $this->document->update(['status_detail' => 'ai_budget_reached']);

            return;
        } catch (Throwable $e) {
            // The message of a parsing error can quote the page text: log the ID and class only.
            // COMPLIANCE: SEC-06
            Log::error('ExtractText failed', ['document_id' => $this->document->id, 'exception' => $e::class]);

            $this->markFailedAsUnreadable();

            return;
        } finally {
            if (file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        // Dispatch Step 3: ClassifyDocument
        ClassifyDocument::dispatch($this->document, $this->summaryLanguage);
    }

    /**
     * Called by the queue after the last try, or on a timeout. Without it, the document would stay
     * at "extracting" for ever.
     */
    public function failed(?Throwable $e): void
    {
        // On the sync queue a later step runs inside this one, and its failure ends here too.
        // That step has already saved its own reason.
        if ($this->document->refresh()->status !== DocumentStatus::EXTRACTING) {
            return;
        }

        Log::error('ExtractText failed', ['document_id' => $this->document->id, 'exception' => $e === null ? null : $e::class]);

        $this->markFailedAsUnreadable();
    }

    protected function markFailedAsUnreadable(): void
    {
        $this->document->update([
            'status' => DocumentStatus::FAILED,
            'status_detail' => 'file_unreadable',
            'processing_finished_at' => now(),
        ]);
    }
}
