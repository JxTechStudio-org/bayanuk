<?php

namespace App\Jobs\Pipeline;

use App\Enums\AnalysisStatus;
use App\Enums\DocumentStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingSource;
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
 * The only step that sends the full text. Saves the verified terms and the summary.
 * A stated total that does not match its parts becomes a finding; the total is never corrected.
 *
 * DetectFindings and IndexChunks (steps 5 and 6) are not built yet, so this step marks the
 * document ready. When they are, they start here and the last one marks it ready.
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
        $language = $this->summaryLanguage();
        $validator = app(ExtractionValidator::class);

        $result = $this->callAi(
            $analysis,
            fn () => $ai->extract($this->document, $pages, $language),
            fn (array $data) => $validator->validate($data, $pages),
        );

        DB::transaction(function () use ($analysis, $result, $language, $startedAt) {
            $this->saveTerms($analysis, $result);
            if ($result->hasSalaryMismatch()) {
                $this->saveSalaryMismatch($analysis, $result, $language);
            }

            $analysis->update([
                'status' => AnalysisStatus::SUCCEEDED,
                'result' => $this->resultJson($result),
                'summary' => $result->summary,
                'summary_language' => $language,
                'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            ]);

            $this->document->update([
                'status' => DocumentStatus::READY,
                'status_detail' => null,
                'processing_finished_at' => now(),
            ]);
        });
    }

    /**
     * The interface language at upload, whatever the document language (MVP Definition section 4.2).
     *
     * @return 'ar'|'en'
     */
    private function summaryLanguage(): string
    {
        $language = $this->document->summary_language ?? $this->document->user?->locale;

        return $language === 'en' ? 'en' : 'ar';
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

    private function saveSalaryMismatch(Analysis $analysis, ExtractionResult $result, string $language): void
    {
        $total = $result->terms['compensation.total_monthly'];
        $format = fn (?float $amount): string => str_replace('.00', '', number_format((float) $amount, 2));

        $analysis->findings()->create([
            'category' => FindingCategory::SALARY_MISMATCH,
            'severity' => FindingSeverity::HIGH,
            'source' => FindingSource::RULE,
            'rule_id' => 'salary_mismatch',
            'title' => __('findings.salary_mismatch.title', [], $language),
            'explanation' => __('findings.salary_mismatch.explanation', [
                'computed' => $format($result->computedTotal()),
                'stated' => $format($result->amount('compensation.total_monthly')),
            ], $language),
            'page_number' => $total['page'],
            'source_quote' => $total['quote'],
            'sort_order' => 0,
        ]);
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
