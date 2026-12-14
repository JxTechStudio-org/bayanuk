<?php

namespace App\Services\Extraction;

use App\Enums\ExtractionMethod;
use App\Models\Document;
use App\Services\AI\AIService;
use App\Services\AI\BudgetGuard;
use Symfony\Component\Process\Process;
use Throwable;

class OcrExtractor
{
    public function __construct(
        private readonly ArabicTextChecker $textChecker = new ArabicTextChecker,
        private readonly TextNormalizer $normalizer = new TextNormalizer,
        private readonly PiiMasker $piiMasker = new PiiMasker,
        private readonly BudgetGuard $budgetGuard = new BudgetGuard,
        private readonly ?AIService $aiService = null,
    ) {}

    /**
     * The long side of a page image, in pixels: an A4 page at 200 dpi. A fixed size, and not a fixed dpi,
     * because some scans have very large pages, which made images of 3,445 x 4,873 pixels and a slow OCR.
     */
    private const IMAGE_SIZE = 2339;

    /**
     * Extract text from a page using local Tesseract OCR, falling back to Gemini Vision.
     */
    public function extractPage(string $pdfPath, int $page, ?Document $document = null): ExtractedPage
    {
        $imagePath = $this->renderPageToImage($pdfPath, $page);
        if ($imagePath === null || ! file_exists($imagePath)) {
            return new ExtractedPage($page, '', 0, null, true);
        }

        return $this->readImage($page, $imagePath, $this->runTesseract($imagePath), $document);
    }

    /**
     * Like extractPage(), for many pages: the images are made and read by Tesseract several pages at a time
     * (bayanuk.ocr.parallel_pages), so a scanned file of 30 pages stays within the time target.
     *
     * @param  list<int>  $pages
     * @return array<int, ExtractedPage> By page number
     */
    public function extractPages(string $pdfPath, array $pages, ?Document $document = null): array
    {
        $results = [];
        $size = max(1, (int) config('bayanuk.ocr.parallel_pages', 4));

        foreach (array_chunk($pages, $size) as $batch) {
            foreach ($this->readImagesAtOnce($pdfPath, $batch) as $page => [$imagePath, $tesseractOutput]) {
                $results[$page] = $imagePath === null
                    ? new ExtractedPage($page, '', 0, null, true)
                    : $this->readImage($page, $imagePath, $tesseractOutput, $document);

                // The vision fallback paused the document: the next pages would only call it again.
                if ($document?->status_detail === 'ai_budget_reached') {
                    return $results;
                }
            }
        }

        return $results;
    }

    /**
     * Make the images of the pages and run Tesseract on them, all pages of the batch at the same time.
     *
     * @param  list<int>  $pages
     * @return array<int, array{string|null, string}> Page number => [image path or null, Tesseract output]
     */
    protected function readImagesAtOnce(string $pdfPath, array $pages): array
    {
        $prefixes = [];
        foreach ($pages as $page) {
            $prefix = tempnam(sys_get_temp_dir(), "bayanuk_page_{$page}_");
            if ($prefix !== false) {
                @unlink($prefix);
                $prefixes[$page] = $prefix;
            }
        }

        $renders = $this->runAtOnce(array_map(
            fn (int $page): Process => new Process($this->renderCommand($pdfPath, $page, $prefixes[$page])),
            array_combine(array_keys($prefixes), array_keys($prefixes)),
        ));

        $images = [];
        foreach ($renders as $page => $process) {
            $matches = $process->isSuccessful() ? glob($prefixes[$page].'-*.png') : false;
            $images[$page] = $matches !== false && $matches !== [] ? $matches[0] : null;
        }

        $readings = $this->runAtOnce(array_map(
            fn (string $image): Process => new Process($this->tesseractCommand($image), env: ['OMP_THREAD_LIMIT' => '1']),
            array_filter($images),
        ));

        $results = [];
        foreach ($pages as $page) {
            $process = $readings[$page] ?? null;
            $results[$page] = [$images[$page] ?? null, $process !== null && $process->isSuccessful() ? $process->getOutput() : ''];
        }

        return $results;
    }

    /**
     * @param  array<int, Process>  $processes
     * @return array<int, Process>
     */
    private function runAtOnce(array $processes): array
    {
        foreach ($processes as $process) {
            $process->setTimeout(120);
            $process->start();
        }
        foreach ($processes as $process) {
            try {
                $process->wait();
            } catch (Throwable) {
                // A page that times out is read as empty.
            }
        }

        return $processes;
    }

    /**
     * Use the text Tesseract found, or ask Gemini Vision when it is not readable. Deletes the image.
     */
    private function readImage(int $page, string $imagePath, string $tesseractOutput, ?Document $document): ExtractedPage
    {
        try {

            if ($this->textChecker->hasSufficientText($tesseractOutput) && ! $this->textChecker->isGarbled($tesseractOutput)) {
                $cleaned = str_replace("\f", '', $tesseractOutput);
                $normalized = $this->normalizer->normalize($cleaned);
                $masked = $this->piiMasker->mask($normalized);

                if ($document !== null) {
                    $document->update(['is_scanned' => true]);
                }

                return new ExtractedPage(
                    pageNumber: $page,
                    text: $masked,
                    charCount: mb_strlen($masked),
                    extractionMethod: ExtractionMethod::OCR,
                    needsOcr: false,
                );
            }

            // Tier 2: Gemini Vision Fallback, only when it is turned on (config/bayanuk.php, ai)
            if (! config('bayanuk.ai.vision_fallback_enabled')) {
                return new ExtractedPage($page, '', 0, null, true);
            }

            // Before any AI call, check the daily AI budget ($2.00)
            if ($this->budgetGuard->isBudgetReached()) {
                if ($document !== null) {
                    $document->update([
                        'status_detail' => 'ai_budget_reached',
                    ]);
                }

                return new ExtractedPage(
                    pageNumber: $page,
                    text: '',
                    charCount: 0,
                    extractionMethod: null,
                    needsOcr: true,
                );
            }

            // AI budget is available: resolve AIService and invoke vision OCR fallback
            /** @var AIService|null $ai */
            $ai = $this->aiService ?? (app()->bound(AIService::class) ? app(AIService::class) : null);
            if ($ai === null) {
                return new ExtractedPage($page, '', 0, null, true);
            }

            $visionOutput = $ai->ocrFallback($imagePath, $document);

            if ($this->textChecker->hasSufficientText($visionOutput) && ! $this->textChecker->isGarbled($visionOutput)) {
                $cleaned = str_replace("\f", '', $visionOutput);
                $normalized = $this->normalizer->normalize($cleaned);
                $masked = $this->piiMasker->mask($normalized);

                if ($document !== null) {
                    $document->update(['is_scanned' => true]);
                }

                return new ExtractedPage(
                    pageNumber: $page,
                    text: $masked,
                    charCount: mb_strlen($masked),
                    extractionMethod: ExtractionMethod::VISION,
                    needsOcr: false,
                );
            }

            return new ExtractedPage($page, '', 0, null, true);
        } finally {
            @unlink($imagePath);
        }
    }

    /**
     * Render a single PDF page into a PNG image using pdftoppm.
     */
    protected function renderPageToImage(string $pdfPath, int $page): ?string
    {
        $tempPrefix = tempnam(sys_get_temp_dir(), "bayanuk_page_{$page}_");
        if ($tempPrefix === false) {
            return null;
        }
        @unlink($tempPrefix);

        try {
            $process = new Process($this->renderCommand($pdfPath, $page, $tempPrefix));

            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $matches = glob($tempPrefix.'-*.png');
            if ($matches !== false && ! empty($matches)) {
                return $matches[0];
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Execute local Tesseract OCR on a page image.
     */
    protected function runTesseract(string $imagePath): string
    {
        try {
            $process = new Process($this->tesseractCommand($imagePath));

            $process->run();

            if (! $process->isSuccessful()) {
                return '';
            }

            return $process->getOutput();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @return list<string>
     */
    private function renderCommand(string $pdfPath, int $page, string $prefix): array
    {
        return ['pdftoppm', '-png', '-scale-to', (string) self::IMAGE_SIZE, '-f', (string) $page, '-l', (string) $page, $pdfPath, $prefix];
    }

    /**
     * @return list<string>
     */
    private function tesseractCommand(string $imagePath): array
    {
        return ['tesseract', $imagePath, 'stdout', '-l', 'ara+eng'];
    }
}
