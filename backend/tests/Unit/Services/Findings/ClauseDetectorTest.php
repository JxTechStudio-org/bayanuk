<?php

use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Findings\ClauseDetector;
use Tests\TestCase;

uses(TestCase::class);

const TRANSFER = 'يحق للطرف الأول نقل الطرف الثاني إلى أي فرع آخر دون موافقته';
const ALL_CATEGORIES = ['non_compete', 'penalties', 'one_sided_change'];

function validateClauses(array $clauses, array $categories = ALL_CATEGORIES): array
{
    $detector = app(ClauseDetector::class);

    return $detector->validate(['clauses' => $clauses], $detector->relevantChunks([3 => TRANSFER], ALL_CATEGORIES), $categories, 'ar');
}

it('picks only the parts with related words', function (string $text) {
    $chunks = app(ClauseDetector::class)->relevantChunks([1 => 'الراتب الأساسي 8000 ريال', 2 => $text, 3 => 'Annual leave is 21 days'], ALL_CATEGORIES);

    expect(array_column($chunks, 'page'))->toBe([2]);
})->with([
    TRANSFER,
    'لا يجوز للموظف العمل لدى أي منافس',
    'يخصم من أجر الموظف قيمة أي تلف',
    'The Company may change the place of work at its sole discretion',
    'The Employee shall repay the signing bonus',
    'The Employee shall not solicit clients',
]);

it('keeps a clause with our own text and its page and quote', function () {
    $clause = ['category' => 'one_sided_change', 'page' => 3, 'quote' => 'نقل الطرف الثاني إلى أي فرع آخر'];
    $rows = validateClauses([$clause, $clause]);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['title'])->toBe(__('findings.one_sided_change.title', [], 'ar'))
        ->and($rows[0]['page_number'])->toBe(3)
        ->and($rows[0]['source']->value)->toBe('ai');
});

it('drops a clause whose quote was not sent', function (int $page, string $quote) {
    expect(validateClauses([['category' => 'penalties', 'page' => $page, 'quote' => $quote]]))->toBe([]);
})->with([
    'invented' => [3, 'يدفع الموظف غرامة 5000 ريال'],
    'wrong page' => [2, 'نقل الطرف الثاني إلى أي فرع آخر'],
    'too short' => [3, 'نقل'],
]);

it('refuses a category it did not ask for', function () {
    validateClauses([['category' => 'non_compete', 'page' => 3, 'quote' => TRANSFER]], ['one_sided_change']);
})->throws(InvalidAiOutputException::class);
