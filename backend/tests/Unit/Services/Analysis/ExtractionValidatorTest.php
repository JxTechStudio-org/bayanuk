<?php

use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Analysis\ExtractionResult;
use App\Services\Analysis\ExtractionValidator;
use App\Services\Analysis\TermCatalog;
use Tests\TestCase;

uses(TestCase::class);

const PAGES = [
    1 => 'عقد عمل محدد المدة بين شركة الأفق والموظف. يبدأ العقد في 2026-11-01.',
    2 => 'الراتب الأساسي 8000 ريال، بدل سكن 2000 ريال، بدل نقل 500 ريال، بدل طعام 300 ريال. الإجمالي 10800 ريال. بدل هاتف 5% من الأساسي.',
];

function aiTerm(string $key, ?string $value, int $page, ?string $quote): array
{
    return compact('key', 'value', 'page', 'quote');
}

function salaryTerms(string $total = '10800'): array
{
    return [
        aiTerm('compensation.basic_salary', '8000', 2, 'الراتب الأساسي 8000 ريال'),
        aiTerm('compensation.housing', '2000', 2, 'بدل سكن 2000 ريال'),
        aiTerm('compensation.transportation', '500', 2, 'بدل نقل 500 ريال'),
        aiTerm('compensation.total_monthly', $total, 2, 'الإجمالي 10800 ريال'),
    ];
}

const FOOD = ['name' => 'بدل طعام', 'amount' => 300, 'page' => 2, 'quote' => 'بدل طعام 300 ريال'];

function validateExtraction(array $data): ExtractionResult
{
    return app(ExtractionValidator::class)->validate($data + [
        'terms' => [],
        'allowances' => [],
        'currency' => 'SAR',
        'summary' => 'هذا عقد عمل محدد المدة مع شركة الأفق.',
    ], PAGES);
}

it('keeps a value with a quote that is in its page', function () {
    $result = validateExtraction(['terms' => salaryTerms()]);

    expect($result->terms['compensation.basic_salary'])->toBe([
        'value' => 8000.0, 'unit' => 'SAR', 'page' => 2, 'quote' => 'الراتب الأساسي 8000 ريال',
    ]);
});

it('turns a value into not found', function (array $term) {
    expect(validateExtraction(['terms' => [$term]])->terms)->toBe([]);
})->with([
    'invented quote' => [aiTerm('probation_days', '90', 1, 'فترة التجربة 90 يوماً')],
    'quote from another page' => [aiTerm('compensation.basic_salary', '8000', 1, 'الراتب الأساسي 8000 ريال')],
    'page that does not exist' => [aiTerm('compensation.basic_salary', '8000', 9, 'الراتب الأساسي 8000 ريال')],
    'no quote' => [aiTerm('employer_name', 'شركة الأفق', 1, '')],
    'number in words' => [aiTerm('compensation.basic_salary', 'ثمانية آلاف', 2, 'الراتب الأساسي 8000 ريال')],
    'unknown code' => [aiTerm('contract.type', 'permanent', 1, 'عقد عمل محدد المدة')],
    'date that does not exist' => [aiTerm('contract.start_date', '2026-02-30', 1, 'يبدأ العقد في 2026-11-01')],
    'empty value' => [aiTerm('employer_name', null, 1, 'شركة الأفق')],
]);

it('refuses output with the wrong structure', function (array $data) {
    validateExtraction($data);
})->with([
    'terms missing' => [['terms' => null]],
    'unknown key' => [['terms' => [aiTerm('salary', '8000', 2, 'الراتب الأساسي 8000 ريال')]]],
    'term without a page' => [['terms' => [['key' => 'job_title', 'value' => 'محاسب', 'quote' => 'محاسب']]]],
    'no summary' => [['summary' => '']],
])->throws(InvalidAiOutputException::class);

it('never puts document content in the error message', function () {
    expect(fn () => validateExtraction(['terms' => [aiTerm('سري للغاية', 'سري', 1, 'سري')]]))
        ->toThrow(fn (InvalidAiOutputException $e) => expect($e->getMessage())->not->toContain('سري'));
});

it('accepts a total that matches its parts', function () {
    $result = validateExtraction(['terms' => salaryTerms(), 'allowances' => [FOOD]]);

    expect($result->computedTotal())->toBe(10800.0)
        ->and($result->hasSalaryMismatch())->toBeFalse()
        ->and($result->terms[TermCatalog::OTHER_ALLOWANCES]['value'])->toBe('بدل طعام: 300 SAR');
});

it('reports a total that does not match its parts and keeps the stated total', function () {
    $result = validateExtraction(['terms' => salaryTerms()]);

    expect($result->hasSalaryMismatch())->toBeTrue()
        ->and($result->computedTotal())->toBe(10500.0)
        ->and($result->amount('compensation.total_monthly'))->toBe(10800.0);
});

it('does not judge the total when a part is unknown', function (array $data) {
    $result = validateExtraction($data);

    expect($result->computedTotal())->toBeNull()
        ->and($result->hasSalaryMismatch())->toBeFalse();
})->with([
    'a part was thrown away' => [['terms' => [
        ...array_slice(salaryTerms(), 0, 1),
        aiTerm('compensation.housing', '2000', 2, 'اقتباس مخترع'),
        ...array_slice(salaryTerms(), 3),
    ]]],
    'an allowance was thrown away' => [['terms' => salaryTerms(), 'allowances' => [['quote' => 'اقتباس مخترع'] + FOOD]]],
    'an allowance has no amount' => [['terms' => salaryTerms(), 'allowances' => [
        FOOD, ['name' => 'بدل هاتف', 'amount' => null, 'page' => 2, 'quote' => 'بدل هاتف 5% من الأساسي'],
    ]]],
    'no basic salary' => [['terms' => array_slice(salaryTerms(), 1)]],
]);

it('explains every key the model may return in the extraction prompt', function () {
    $prompt = file_get_contents(resource_path('prompts/v1/extract.md'));

    foreach ([...TermCatalog::modelKeys(), ...TermCatalog::CONTRACT_TYPES, ...TermCatalog::PAY_FREQUENCIES] as $word) {
        expect($prompt)->toContain("`{$word}`");
    }
});
