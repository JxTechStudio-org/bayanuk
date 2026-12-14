<?php

use App\Services\Extraction\ArabicFallbackWords;

beforeEach(function () {
    $this->fallback = new ArabicFallbackWords;
});

it('repairs a common broken word', function (string $broken, string $expected) {
    expect($this->fallback->repairWord($broken))->toBe($expected);
})->with([
    'إال' => ['إال', 'إلا'],
    'خالل' => ['خالل', 'خلال'],
    'وال' => ['وال', 'ولا'],
    'لاير (whole word reversed)' => ['لاير', 'ريال'],
    'الئحة' => ['الئحة', 'لائحة'],
    'ألنظمة' => ['ألنظمة', 'لأنظمة'],
    'أعاله' => ['أعاله', 'أعلاه'],
    'اطالع' => ['اطالع', 'اطلاع'],
    'إبالغ' => ['إبالغ', 'إبلاغ'],
    'الإبالغ' => ['الإبالغ', 'الإبلاغ'],
    'خالفات' => ['خالفات', 'خلافات'],
    'استقالل' => ['استقالل', 'استقلال'],
    'أخالق' => ['أخالق', 'أخلاق'],
    'تالعب' => ['تالعب', 'تلاعب'],
]);

it('does not list broken forms that are also real words', function (string $word) {
    expect($this->fallback->repairWord($word))->toBe($word);
})->with(['بالغ', 'ثالثة', 'مثال', 'فعال', 'عالمات']);

it('repairs a common broken word after a clitic prefix', function (string $broken, string $expected) {
    expect($this->fallback->repairWord($broken))->toBe($expected);
})->with([
    'وال + عالوة' => ['والعالوة', 'والعلاوة'],
    'وب + الئحة' => ['وبالئحة', 'وبلائحة'],
    'ل + الئحة' => ['لالئحة', 'للائحة'],
    'ب + خالل' => ['بخالل', 'بخلال'],
]);

it('does not repair after a prefix when the rest is shorter than 3 letters', function () {
    // "ل" + "ال" and "ب" + "ال": the rest is too short to be a reliable match.
    expect($this->fallback->repairWord('لال'))->toBe('لال')
        ->and($this->fallback->repairWord('بال'))->toBe('بال');
});

it('leaves words that are not in the list unchanged', function (string $word) {
    expect($this->fallback->repairWord($word))->toBe($word);
})->with([
    'correct word' => 'العلاوة',
    'لا' => 'لا',
    'unknown word' => 'الصنعاني',
    'ألف (a correct word starting with أل)' => 'ألف',
]);
