<?php

use App\Services\Extraction\ArabicLigatureRepairer;
use App\Services\Extraction\ArabicWordList;
use App\Services\Extraction\TextNormalizer;

beforeEach(function () {
    $wordList = new ArabicWordList(__DIR__.'/../../../Fixtures/arabic_wordlist_test.tsv');
    $this->repairer = new ArabicLigatureRepairer($wordList);
    $this->normalizer = new TextNormalizer($this->repairer);
});

it('repairs the common contract words reported in the PR review screenshot', function (string $broken, string $expected) {
    expect($this->normalizer->normalize($broken))->toBe($expected);
})->with([
    'العالوة السنوية' => ['العالوة السنوية', 'العلاوة السنوية'],
    'صالحية العقد' => ['صالحية العقد', 'صلاحية العقد'],
    'الئحة تنظيم العمل' => ['الئحة تنظيم العمل', 'لائحة تنظيم العمل'],
    'شهادة إخالء طرف' => ['شهادة إخالء طرف', 'شهادة إخلاء طرف'],
    'السالمة المهنية' => ['السالمة المهنية', 'السلامة المهنية'],
    'في حال الخالف' => ['في حال الخالف', 'في حال الخلاف'],
    'إعالن' => ['إعالن', 'إعلان'],
    'وال تحتسب فترة التجربة (page with broken ligatures)' => ['وال تحتسب فترة التجربة إال بموافقة', 'ولا تحتسب فترة التجربة إلا بموافقة'],
    'ال تقل عن (page with broken ligatures)' => ['خالل مدة ال تقل عن', 'خلال مدة لا تقل عن'],
    'مالحظات' => ['مالحظات', 'ملاحظات'],
    'عالقة العمل' => ['عالقة العمل', 'علاقة العمل'],
    'العالج الطبي' => ['العالج الطبي', 'العلاج الطبي'],
    'االستقالة' => ['االستقالة', 'الاستقالة'],
    'لاير سعودي' => ['لاير سعودي', 'ريال سعودي'],
    'خالل ثالثين يوما' => ['خالل ثالثين يوما', 'خلال ثلاثين يوما'],
    'استالم' => ['استالم', 'استلام'],
    'ألي طرف' => ['ألي طرف', 'لأي طرف'],
    'Allah (reversed)' => ['عبدهللا وهللا', 'عبدالله والله'],
]);

it('does not touch valid words even when a swapped form also exists in the word list', function (string $valid) {
    expect($this->normalizer->normalize($valid))->toBe($valid);
})->with([
    'الكتاب' => 'الكتاب',
    'العمل' => 'العمل',
    'الله' => 'الله',
    'حال' => 'حال',
    'عمال' => 'عمال',
    'سالم (a real word, only slightly rarer than سلام)' => 'سالم',
    'unknown words' => 'الصنعاني والمهندسة',
]);

it('leaves the text untouched and does not fail when no word list is installed', function () {
    $repairer = new ArabicLigatureRepairer(new ArabicWordList(__DIR__.'/does-not-exist.tsv'));

    expect($repairer->repair('العالوة وال تقل'))->toBe('العالوة وال تقل');
});

it('never changes a correct word on a page without broken ligatures', function (string $valid) {
    expect($this->normalizer->normalize($valid))->toBe($valid);
})->with([
    'مهل (reversed is لهم)' => 'مهل',
    'موقت (reversed is تقوم)' => 'موقت',
    'لوح (reversed is حول)' => 'لوح',
    'العب (swapped is لاعب)' => 'العب',
    'لطالب' => 'لطالب',
    'الطالب (swapped is الطلاب)' => 'الطالب',
    'والفضل (swapped is ولافضل)' => 'والفضل',
    'وال (a governor, not only a broken ولا)' => 'وال المنطقة',
]);

it('does not turn ال, وال or فال into a negation on a page without a strong marker', function (string $text) {
    expect($this->normalizer->normalize($text))->toBe($text);
})->with([
    'تلتزم ال شركة' => 'تلتزم ال شركة بدفع الأجر',
    'وال and فال' => 'عين وال المنطقة فال',
]);

it('keeps common correct words unchanged (regression)', function () {
    $text = 'لا يجوز للطالب أن يلعب إلا خلال ثلاثين يوما، ولا تقل العلاوة عن ريال، وعلى اللاعب أن يمهل الطلاب وقتا موقتا لهم حول اللوح.';

    expect($this->normalizer->normalize($text))->toBe($text);
});

it('never reverses a whole word unless it contains lam-alif, even on a page with broken ligatures', function () {
    expect($this->normalizer->normalize('إال مهل موقت لوح وال لاير'))->toBe('إلا مهل موقت لوح ولا ريال');
});

it('keeps correct words that are in the word list, even on a page with broken ligatures', function () {
    // لطالب/لطلاب, العب/لاعب and والفضل/ولافضل: the swap is not clearly enough the real word.
    expect($this->normalizer->normalize('إال لطالب العب والفضل'))->toBe('إلا لطالب العب والفضل');
});

it('detects pages with broken lam-alif ligatures from markers correct Arabic never contains', function (string $text, bool $broken) {
    expect($this->repairer->hasBrokenLigatures($text))->toBe($broken);
})->with([
    'article + hamza (األول)' => ['الطرف األول', true],
    'article + hamza below (اإلشعار)' => ['تاريخ اإلشعار', true],
    'article + madda (اآلخر)' => ['الطرف اآلخر', true],
    'double alif (االلتزام)' => ['هذا االلتزام', true],
    'double alif after a clitic (واالتفاق)' => ['تم واالتفاق', true],
    'double alif inside a name (عطاالله) is not a marker' => ['حضر عطاالله', false],
    'إال' => ['لا يجوز إال بموافقة', true],
    'خالل' => ['خالل ثلاثين يوما', true],
    'ال alone is not enough' => ['تلتزم ال شركة بدفع الأجر', false],
    'وال and فال alone are not enough' => ['وال المنطقة فال', false],
    'ال with a strong marker' => ['ال تقل عن ثالثين يوما خالل السنة', true],
    'هللا' => ['عبدهللا', true],
    'correct text' => ['الطرف الأول لا يجوز إلا خلال ثلاثين يوما', false],
    'correct text with وال and العب' => ['وال المنطقة العب', false],
]);

describe('without an installed word list (production today)', function () {
    beforeEach(function () {
        $this->bare = new TextNormalizer(new ArabicLigatureRepairer(new ArabicWordList(__DIR__.'/does-not-exist.tsv')));
    });

    it('still fixes common broken words on a page with broken ligatures', function (string $broken, string $expected) {
        expect($this->bare->normalize($broken))->toBe($expected);
    })->with([
        'contract clause' => [
            'وفترة التجربة تسعون يوما، وال يجوز تمديدها إال باتفاق خالل ثالثين يوما',
            'وفترة التجربة تسعون يوما، ولا يجوز تمديدها إلا باتفاق خلال ثلاثين يوما',
        ],
        'ال تقل' => ['ال تقل العالوة عن ألف لاير خالل السنة', 'لا تقل العلاوة عن ألف ريال خلال السنة'],
        'clitic prefixes' => ['إال والعالوة وبالئحة', 'إلا والعلاوة وبلائحة'],
        'أعاله, االطالع, إبالغ' => [
            'المذكور أعاله وبعد االطالع يجب إبالغ الطرف الثاني إال بموافقة',
            'المذكور أعلاه وبعد الاطلاع يجب إبلاغ الطرف الثاني إلا بموافقة',
        ],
        'more contract words' => [
            'األجر وفق الئحة السالمة وعالقة العمل ومالحظات االستقالة',
            'الأجر وفق لائحة السلامة وعلاقة العمل وملاحظات الاستقالة',
        ],
    ]);

    it('does not turn ال into a negation when it is the only sign of broken ligatures', function () {
        $text = 'تلتزم ال شركة بدفع الأجر';

        expect($this->bare->normalize($text))->toBe($text);
    });

    it('leaves a page without broken ligatures untouched', function () {
        $text = 'وال المنطقة العب مع الطالب حال ثالث';

        expect($this->bare->normalize($text))->toBe($text);
    });
});

it('only swaps alif+lam pairs, so words are rebuilt from their own letters', function () {
    expect($this->repairer->repairWord('العالوة'))->toBe('العلاوة')
        ->and($this->repairer->repairWord('االستقالة'))->toBe('الاستقالة');
});
