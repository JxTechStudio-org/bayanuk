<?php

namespace App\Services\Findings;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingSource;
use App\Models\Analysis;
use App\Models\ExtractedTerm;
use Illuminate\Support\Collection;

/**
 * The attention points that come from the extracted terms, without AI (MVP Definition section 7).
 * Thresholds are in config/bayanuk.php. The texts are in lang/{ar,en}/findings.php.
 *
 * @phpstan-type FindingRow array{category: FindingCategory, severity: FindingSeverity, source: FindingSource, rule_id: string|null, title: string, explanation: string, page_number: int|null, source_quote: string|null}
 */
class FindingRules
{
    private const AMOUNTS = [
        'compensation.basic_salary', 'compensation.housing', 'compensation.transportation', 'compensation.total_monthly',
    ];

    /** Contracts that have no length in months. */
    private const TYPES_WITHOUT_DURATION = ['indefinite', 'specific_task'];

    /**
     * @return list<FindingRow>
     */
    public function run(Analysis $analysis): array
    {
        /** @var Collection<string, ExtractedTerm> $terms Found terms by key */
        $terms = $analysis->extractedTerms()->where('found', true)->get()->toBase()->keyBy('key');
        $language = $analysis->summary_language === 'en' ? 'en' : 'ar';

        return array_values(array_filter([
            $this->salary($terms, $analysis, $language),
            $this->nonCompete($terms, $language),
            $this->notice($terms, $language),
            $this->probation($terms, $language),
            $this->present('penalties', 'termination.penalties', $terms, $language),
            $this->present('training_repayment', 'termination.training_repayment', $terms, $language),
            $this->workingTime($terms, $language),
            $this->missingInfo($terms, $language),
        ]));
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function salary(Collection $terms, Analysis $analysis, string $language): ?array
    {
        if (! $terms->hasAny(['compensation.basic_salary', 'compensation.total_monthly'])) {
            return $this->row('missing_salary', FindingCategory::MISSING_INFO, FindingSeverity::HIGH, $language);
        }

        // A stated total that does not match its parts. It is never corrected. A difference under 1 is rounding.
        $total = $terms->get('compensation.total_monthly');
        $computed = data_get($analysis->result, 'compensation.computed_total');
        if ($total !== null && $computed !== null && abs((float) $total->value_number - (float) $computed) >= 1) {
            return $this->row('salary_mismatch', FindingCategory::SALARY_MISMATCH, FindingSeverity::HIGH, $language, $total, [
                'computed' => $this->number((float) $computed),
                'stated' => $this->number((float) $total->value_number),
            ]);
        }

        $amount = $terms->only(self::AMOUNTS)->first();

        return $amount !== null && $amount->unit === null
            ? $this->row('currency_unclear', FindingCategory::SALARY_MISMATCH, FindingSeverity::HIGH, $language, $amount)
            : null;
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function nonCompete(Collection $terms, string $language): ?array
    {
        $term = $terms->get('non_compete.exists');

        return $term?->value_text === 'yes'
            ? $this->row('non_compete', FindingCategory::NON_COMPETE, FindingSeverity::ATTENTION, $language, $term)
            : null;
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function notice(Collection $terms, string $language): ?array
    {
        $term = $terms->only(['notice.employee_days', 'notice.employer_days'])
            ->sortByDesc(fn (ExtractedTerm $term): float => (float) $term->value_number)->first();

        return $this->above('long_notice', 'long_notice_period_days', FindingCategory::LONG_NOTICE, $term, $language);
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function probation(Collection $terms, string $language): ?array
    {
        $extension = $terms->get('probation_extension_allowed');

        return $this->above('long_probation', 'long_probation_days', FindingCategory::LONG_PROBATION, $terms->get('probation_days'), $language)
            ?? ($extension?->value_text === 'yes'
                ? $this->row('extendable_probation', FindingCategory::LONG_PROBATION, FindingSeverity::ATTENTION, $language, $extension)
                : null);
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function workingTime(Collection $terms, string $language): ?array
    {
        return $this->above('working_time', 'max_weekly_working_hours', FindingCategory::WORKING_TIME, $terms->get('working_time.hours_per_week'), $language);
    }

    /**
     * One point that lists everything missing, so the user does not get a card for each.
     *
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function missingInfo(Collection $terms, string $language): ?array
    {
        $missing = array_keys(array_filter([
            'leave' => ! $terms->has('annual_leave_days'),
            // Hours written per day ("8 hours, Sunday to Thursday") have no weekly number, but are not missing.
            'hours' => ! $terms->hasAny(['working_time.hours_per_week', 'working_time.working_days']),
            'duration' => ! $terms->has('contract.duration_months')
                && ! in_array($terms->get('contract.type')?->value_text, self::TYPES_WITHOUT_DURATION, true),
        ]));

        if ($missing === []) {
            return null;
        }

        $names = array_map(fn (string $name): string => __("findings.missing_info.names.{$name}", [], $language), $missing);

        return $this->row('missing_info', FindingCategory::MISSING_INFO, FindingSeverity::INFO, $language, null, [
            'names' => implode($language === 'ar' ? '، ' : ', ', $names),
        ]);
    }

    /**
     * @param  Collection<string, ExtractedTerm>  $terms
     * @return FindingRow|null
     */
    private function present(string $rule, string $key, Collection $terms, string $language): ?array
    {
        $term = $terms->get($key);

        return $term === null ? null : $this->row($rule, FindingCategory::PENALTIES, FindingSeverity::ATTENTION, $language, $term);
    }

    /**
     * @return FindingRow|null
     */
    private function above(string $rule, string $threshold, FindingCategory $category, ?ExtractedTerm $term, string $language): ?array
    {
        $limit = (int) config("bayanuk.thresholds.{$threshold}");

        return $term !== null && (float) $term->value_number > $limit
            ? $this->row($rule, $category, FindingSeverity::ATTENTION, $language, $term, [
                'value' => $this->number((float) $term->value_number),
                'limit' => (string) $limit,
            ])
            : null;
    }

    /**
     * @param  array<string, string>  $values
     * @return FindingRow
     */
    private function row(string $rule, FindingCategory $category, FindingSeverity $severity, string $language, ?ExtractedTerm $term = null, array $values = []): array
    {
        return [
            'category' => $category,
            'severity' => $severity,
            'source' => FindingSource::RULE,
            'rule_id' => $rule,
            'title' => __("findings.{$rule}.title", [], $language),
            'explanation' => __("findings.{$rule}.explanation", $values, $language),
            'page_number' => $term?->page_number,
            'source_quote' => $term?->source_quote,
        ];
    }

    private function number(float $value): string
    {
        return str_replace('.00', '', number_format($value, 2));
    }
}
