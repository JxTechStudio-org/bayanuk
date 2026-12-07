<?php

namespace App\Jobs\Pipeline;

use App\Enums\FindingSeverity;
use App\Models\Analysis;
use App\Services\AI\AIService;
use App\Services\Findings\ClauseDetector;
use App\Services\Findings\FindingRules;
use Illuminate\Support\Facades\DB;

/**
 * Step 5 in the document processing pipeline (Technical Plan section 5).
 *
 * The rules run first and are saved at once, so they are kept when the AI check fails.
 * The AI check covers only what the rules did not find, and only when the text has a related word.
 *
 * @phpstan-import-type FindingRow from FindingRules
 */
class DetectFindings extends FinishingJob
{
    protected function process(AIService $ai, Analysis $analysis): void
    {
        $detector = app(ClauseDetector::class);

        $findings = app(FindingRules::class)->run($analysis);
        $this->save($analysis, $findings);

        $categories = $detector->openCategories($findings);
        $chunks = $detector->relevantChunks($this->pages(), $categories);
        if ($chunks === []) {
            return;
        }

        $clauses = $this->callAi(
            $analysis,
            fn () => $ai->detectClauses($this->document, $chunks, $categories),
            fn (array $data) => $detector->validate($data, $chunks, $categories, $analysis->summary_language === 'en' ? 'en' : 'ar'),
        );
        $this->save($analysis, [...$findings, ...$clauses]);
    }

    /**
     * Replaces the findings, so the job can run again.
     *
     * @param  list<FindingRow>  $findings
     */
    private function save(Analysis $analysis, array $findings): void
    {
        $order = [FindingSeverity::HIGH, FindingSeverity::ATTENTION, FindingSeverity::INFO];
        $rank = fn (array $row): int => (int) array_search($row['severity'], $order, true);
        usort($findings, fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        DB::transaction(function () use ($analysis, $findings): void {
            $analysis->findings()->delete();
            foreach ($findings as $position => $finding) {
                $analysis->findings()->create([...$finding, 'sort_order' => $position]);
            }
        });
    }
}
