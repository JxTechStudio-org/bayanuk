<?php

use App\Enums\FindingSource;
use App\Models\Analysis;
use App\Services\Findings\FindingRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A contract no rule has anything to say about. */
const CALM_CONTRACT = [
    'contract.type' => 'fixed_term',
    'contract.duration_months' => 12,
    'probation_days' => 90,
    'notice.employee_days' => 60,
    'compensation.basic_salary' => 8000,
    'working_time.hours_per_week' => 48,
    'annual_leave_days' => 21,
    'non_compete.exists' => 'no',
];

/**
 * @param  array<string, string|int|null>  $changes  null removes a term
 * @return array<string, array<string, mixed>> Findings by rule
 */
function runRules(array $changes, ?float $computedTotal = null, ?string $currency = 'SAR', string $language = 'ar'): array
{
    $analysis = Analysis::factory()->create([
        'summary_language' => $language,
        'result' => ['compensation' => ['computed_total' => $computedTotal]],
    ]);
    foreach (array_filter([...CALM_CONTRACT, ...$changes], fn ($value) => $value !== null) as $key => $value) {
        $analysis->extractedTerms()->create([
            'key' => $key, 'found' => true, 'page_number' => 4, 'source_quote' => "اقتباس {$key}",
            'value_text' => is_string($value) ? $value : null,
            'value_number' => is_int($value) ? $value : null,
            'unit' => str_starts_with($key, 'compensation.') ? $currency : null,
        ]);
    }

    return collect((new FindingRules)->run($analysis))->keyBy('rule_id')->all();
}

it('finds nothing at the thresholds', function () {
    expect(runRules([]))->toBe([]);
});

it('fires one rule with its category, severity, page and quote', function (array $changes, string $rule, string $category, string $severity, string $key) {
    $findings = runRules($changes);

    expect(array_keys($findings))->toBe([$rule]);
    $finding = $findings[$rule];
    expect($finding['category']->value)->toBe($category)
        ->and($finding['severity']->value)->toBe($severity)
        ->and($finding['source'])->toBe(FindingSource::RULE)
        ->and($finding['page_number'])->toBe(4)
        ->and($finding['source_quote'])->toBe("اقتباس {$key}");
})->with([
    'non-compete' => [['non_compete.exists' => 'yes'], 'non_compete', 'non_compete', 'attention', 'non_compete.exists'],
    'employer notice' => [['notice.employer_days' => 61], 'long_notice', 'long_notice', 'attention', 'notice.employer_days'],
    'long probation' => [['probation_days' => 180], 'long_probation', 'long_probation', 'attention', 'probation_days'],
    'extendable probation' => [['probation_extension_allowed' => 'yes'], 'extendable_probation', 'long_probation', 'attention', 'probation_extension_allowed'],
    'long and extendable' => [['probation_days' => 91, 'probation_extension_allowed' => 'yes'], 'long_probation', 'long_probation', 'attention', 'probation_days'],
    'penalties' => [['termination.penalties' => 'خصم أجر يومين'], 'penalties', 'penalties', 'attention', 'termination.penalties'],
    'training' => [['termination.training_repayment' => 'رد التكلفة'], 'training_repayment', 'penalties', 'attention', 'termination.training_repayment'],
    'working time' => [['working_time.hours_per_week' => 54], 'working_time', 'working_time', 'attention', 'working_time.hours_per_week'],
]);

it('reads the thresholds from the config', function () {
    config(['bayanuk.thresholds.long_notice_period_days' => 30]);

    expect(runRules([]))->toHaveKey('long_notice')
        ->and(runRules([])['long_notice']['explanation'])->toContain('60')->toContain('30');
});

it('reports a total that does not match its parts, and ignores rounding', function () {
    $finding = runRules(['compensation.total_monthly' => 12000], 10000.0)['salary_mismatch'];

    expect($finding['severity']->value)->toBe('high')
        ->and($finding['explanation'])->toContain('10,000')->toContain('12,000')
        ->and(runRules(['compensation.total_monthly' => 12000], 11999.5))->toBe([])
        ->and(runRules(['compensation.total_monthly' => 12000], null))->toBe([]);
});

it('reports an amount without a currency', function () {
    expect(array_keys(runRules([], currency: null)))->toBe(['currency_unclear']);
});

it('reports a missing salary as high', function () {
    $findings = runRules(['compensation.basic_salary' => null]);

    expect($findings['missing_salary']['severity']->value)->toBe('high')
        ->and($findings['missing_salary']['category']->value)->toBe('missing_info');
});

it('lists other missing information in one point', function () {
    $findings = runRules(['annual_leave_days' => null, 'working_time.hours_per_week' => null, 'contract.duration_months' => null], language: 'en');

    expect(array_keys($findings))->toBe(['missing_info'])
        ->and($findings['missing_info']['severity']->value)->toBe('info')
        ->and($findings['missing_info']['explanation'])->toContain('annual leave days, working hours, contract duration');
});

it('does not call information missing when the contract does not need it or states it another way', function (array $changes) {
    expect(runRules($changes))->toBe([]);
})->with([
    'indefinite contract' => [['contract.type' => 'indefinite', 'contract.duration_months' => null]],
    'hours stated per day' => [['working_time.hours_per_week' => null, 'working_time.working_days' => 'من الأحد إلى الخميس']],
]);

it('never calls a clause illegal or unfair, in both languages', function () {
    $arabic = implode(' ', Arr::flatten(require lang_path('ar/findings.php')));
    $english = implode(' ', Arr::flatten(require lang_path('en/findings.php')));

    expect($arabic)->not->toMatch('/قانوني|نظامي|مخالف|باطل|ظالم|مجحف|تعسف|جائر/u')
        ->and($english)->not->toMatch('/illegal|unlawful|unfair|invalid|abusive|violat/i')
        ->and(array_keys(Arr::dot(require lang_path('ar/findings.php'))))->toBe(array_keys(Arr::dot(require lang_path('en/findings.php'))));
});
