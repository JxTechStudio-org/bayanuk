<?php

namespace App\Jobs\Pipeline;

use App\Enums\DocumentStatus;
use App\Models\Analysis;
use App\Services\AI\AIService;
use App\Services\Analysis\ExtractionResult;
use App\Services\Analysis\ExtractionValidator;
use App\Services\Analysis\TermCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Step 4 in the document processing pipeline (Technical Plan section 5).
 *
 * The only step that sends the full text. Saves the verified terms and the summary, then starts
 * DetectFindings and IndexChunks. The analysis stays running, and hidden, until both are done.
 */
class AnalyzeDocument extends AiPipelineJob
{
    protected function stage(): DocumentStatus
    {
        return DocumentStatus::ANALYZING;
    }

    protected function previousStage(): DocumentStatus
    {
        return DocumentStatus::CLASSIFYING;
    }

    protected function process(AIService $ai, Analysis $analysis): void
    {
        $startedAt = hrtime(true);
        $pages = $this->pages();
        $language = $analysis->summary_language === 'en' ? 'en' : 'ar';
        $validator = app(ExtractionValidator::class);

        $result = $this->callAi(
            $analysis,
            fn () => $ai->extract($this->document, $pages, $language),
            fn (array $data) => $validator->validate($data, $pages),
        );

        DB::transaction(function () use ($analysis, $result, $startedAt) {
            $this->saveTerms($analysis, $result);

            $analysis->update([
                'result' => $this->resultJson($result),
                'summary' => $result->summary,
                'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            ]);

            $this->document->update(['status' => DocumentStatus::INDEXING]);
        });

        FinishingSteps::start($this->document);
    }

    /**
     * One row for every key, so a term that is not in the document is saved as "not found".
     */
    private function saveTerms(Analysis $analysis, ExtractionResult $result): void
    {
        foreach (TermCatalog::keys() as $key) {
            $term = $result->terms[$key] ?? null;
            $value = $term['value'] ?? null;

            $analysis->extractedTerms()->create([
                'key' => $key,
                'found' => $term !== null,
                'value_text' => is_string($value) ? $value : null,
                'value_number' => is_float($value) ? $value : null,
                'unit' => $term['unit'] ?? null,
                'page_number' => $term['page'] ?? null,
                'source_quote' => $term['quote'] ?? null,
            ]);
        }
    }

    /**
     * analyses.result (Database Schema section 6).
     *
     * @return array<mixed>
     */
    private function resultJson(ExtractionResult $result): array
    {
        $terms = [];
        foreach (TermCatalog::keys() as $key) {
            $term = $result->terms[$key] ?? null;
            $terms[$key] = $term === null
                ? ['value' => null, 'found' => false]
                : ['value' => $term['value'], 'found' => true, 'page' => $term['page'], 'quote' => $term['quote']];
        }
        $terms[TermCatalog::OTHER_ALLOWANCES] = $result->allowances;

        return [
            'schema_version' => TermCatalog::SCHEMA_VERSION,
            'document_type' => $this->document->document_type?->value,
            'language' => $this->document->language?->value,
            ...Arr::undot([
                ...$terms,
                'compensation.currency' => $result->currency,
                'compensation.computed_total' => $result->computedTotal(),
            ]),
        ];
    }
}
