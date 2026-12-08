<?php

use App\Services\Analysis\ExtractionValidator;
use App\Services\Analysis\TermCatalog;
use App\Services\Analysis\ValueVerifier;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

function valueIsInQuote(string $key, string $value, string $quote): bool
{
    return app(ValueVerifier::class)->matches($key, TermCatalog::parse($key, $value), $quote);
}

it('accepts a value that is written in its quote', function (string $key, string $value, string $quote) {
    expect(valueIsInQuote($key, $value, $quote))->toBeTrue();
})->with([
    ['compensation.basic_salary', '8000', 'الراتب الأساسي 8,000 ريال'],
    ['compensation.basic_salary', '8000', 'الراتب الأساسي ٨٬٠٠٠٫٠٠ ريال'],
    ['compensation.basic_salary', '8000', 'راتب أساسي 8.000 ريال'],
    ['compensation.basic_salary', '10000', 'Basic salary: SAR 10 000'],
    ['compensation.basic_salary', '8000', 'راتب قدره 8 آلاف ريال'],
    ['compensation.basic_salary', '8500', 'ثمانية آلاف وخمسمائة ريال'],
    ['compensation.basic_salary', '8500', 'راتب قدره 8 آلاف و500 ريال'],
    ['compensation.housing', '500', 'بدل السكن والنقل 500 و 30 ريالاً'],
    ['compensation.basic_salary', '25750', 'خمسة وعشرون ألفاً وسبعمئة وخمسون ريالاً'],
    ['compensation.basic_salary', '15000', 'خمسة عشر ألف ريال'],
    ['compensation.basic_salary', '2000', 'راتب قدره ألفا ريال'],
    ['compensation.basic_salary', '12500', 'twelve thousand five hundred riyals'],
    ['compensation.housing', '1250.5', 'Housing allowance 1,250.50 SAR'],
    ['compensation.housing', '1500', 'بدل سكن ألف وخمسمائة ريال'],
    ['working_time.hours_per_week', '48', 'ثمان وأربعون ساعة أسبوعياً'],
    ['working_time.hours_per_week', '48', 'forty-eight (48) hours per week'],
    ['working_time.hours_per_week', '37.5', '37.5 hours per week'],
    ['probation_days', '90', 'فترة التجربة 90 يوماً'],
    ['probation_days', '90', 'فترة تجربة مدتها تسعون (90) يومًا'],
    ['probation_days', '90', 'probation period of three (3) months'],
    ['probation_days', '90', 'فترة تجربة لمدة ثلاثة أشهر'],
    ['probation_days', '90', 'فترة تجربة لمدة ثالثة أشهر'],
    ['probation_days', '180', '180 (one hundred and eighty) days'],
    ['probation_days', '45', 'فترة التجربة شهر ونصف'],
    ['notice.employee_days', '60', 'إشعار كتابي قبل شهرين'],
    ['notice.employee_days', '30', "one month's written notice"],
    ['notice.employee_days', '30', 'إشعار مدته شهر واحد'],
    ['notice.employer_days', '60', 'ثلاثين يوماً من الموظف وستين يوماً من الشركة'],
    ['notice.employer_days', '14', 'two weeks notice'],
    ['notice.employer_days', '30', '30 calendar days'],
    ['annual_leave_days', '21', 'واحد وعشرون يوماً'],
    ['annual_leave_days', '30', '30 days of paid leave per year'],
    ['contract.duration_months', '12', 'مدة العقد سنة ميلادية واحدة'],
    ['contract.duration_months', '24', 'مدة العقد سنتان'],
    ['contract.duration_months', '24', 'a term of two (2) years'],
    ['contract.duration_months', '18', 'سنة وستة أشهر'],
    ['contract.duration_months', '18', 'one and a half years'],
    ['contract.duration_months', '12', '365 يوماً'],
    ['contract.start_date', '2026-11-01', 'يبدأ العقد في 2026/11/01'],
    ['contract.start_date', '2026-11-01', 'يبدأ العقد في ١/١١/٢٠٢٦م'],
    ['contract.start_date', '2026-11-01', 'starting 01.11.2026'],
    ['contract.start_date', '2026-11-01', 'starting November 1, 2026'],
    ['contract.start_date', '2026-11-01', 'في الأول من نوفمبر 2026'],
    ['contract.start_date', '2027-01-15', 'on 15th Jan 2027'],
    ['contract.type', 'fixed_term', 'عقد عمل محدد المدة'],
    ['contract.type', 'fixed_term', 'مدة هذا العقد سنتان'],
    ['contract.type', 'indefinite', 'عقد عمل غير محدد المدة'],
    ['contract.type', 'indefinite', 'This is an open-ended contract'],
    ['contract.type', 'specific_task', 'عقد لإنجاز عمل معين'],
    ['contract.type', 'other', 'عقد موسمي'],
    ['compensation.pay_frequency', 'monthly', 'يدفع الراتب نهاية كل شهر'],
    ['compensation.pay_frequency', 'biweekly', 'paid every two weeks'],
    ['compensation.pay_frequency', 'weekly', 'يصرف الأجر أسبوعياً'],
    ['compensation.pay_frequency', 'daily', 'أجر يومي'],
    ['employer_name', 'شركة الواحة للتجارة', 'بين شركة الواحه للتجارة (الطرف الأول)'],
    ['job_title', 'محاسب', 'يعمل الموظف بوظيفة المحاسب'],
    ['job_title', 'Sales Associate', 'the position of SALES ASSOCIATE'],
    ['termination.penalties', 'خصم راتب شهرين', 'يخصم راتب شهرين عند المخالفة'],
    ['working_time.working_days', 'من الأحد إلى الخميس، 8:00 إلى 17:00', 'من الأحد إلى الخميس من 8 إلى 17'],
    ['compensation.basic_salary', '8000', 'SAR 8k'],
    ['compensation.basic_salary', '8500', '8 آلاف ونصف ريال'],
    ['working_time.hours_per_week', '42.5', '42 ساعة ونصف'],
    ['probation_days', '90', 'الأشهر الثلاثة الأولى فترة تجربة'],
    ['probation_days', '180', 'فترة التجربة نصف سنة'],
    ['probation_days', '90', '3 mths probation'],
    ['contract.duration_months', '24', 'Term: 2 yrs'],
    ['contract.duration_months', '6', 'half a year'],
    ['contract.type', 'fixed_term', 'عقد عمل سنوي'],
    ['contract.type', 'fixed_term', 'يبدأ العقد في 2026/11/01 وينتهي في 2027/10/31'],
    ['contract.type', 'indefinite', 'عقد مفتوح المدة'],
    ['contract.type', 'indefinite', 'a contract without a fixed term'],
    ['contract.type', 'specific_task', 'عقد لأداء عمل محدد'],
    ['contract.type', 'specific_task', 'to complete a specific piece of work'],
    ['compensation.pay_frequency', 'biweekly', 'paid every 14 days'],
    ['job_title', 'مسؤول مبيعات', 'بوظيفة مسئول مبيعات'],
    ['non_compete.exists', 'yes', 'لا يعمل الموظف لدى منافس'],
]);

it('refuses a value that is not written in its quote', function (string $key, string $value, string $quote) {
    expect(valueIsInQuote($key, $value, $quote))->toBeFalse();
})->with([
    ['compensation.basic_salary', '9000', 'الراتب الأساسي 8,000 ريال'],
    ['compensation.basic_salary', '800', 'الراتب الأساسي 8,000 ريال'],
    ['compensation.basic_salary', '8', 'راتب قدره 8 آلاف ريال'],
    ['compensation.basic_salary', '8000', 'ثمانية آلاف وخمسمائة ريال'],
    ['compensation.basic_salary', '8000', 'الراتب السنوي 96000 ريال'],
    ['compensation.basic_salary', '8000', 'يستحق الموظف راتباً أساسياً'],
    ['working_time.hours_per_week', '48', 'ثماني ساعات يومياً'],
    ['probation_days', '180', 'فترة تجربة لمدة ثلاثة أشهر'],
    ['probation_days', '3', 'فترة تجربة لمدة ثلاثة أشهر'],
    ['probation_days', '3', 'three (3) months'],
    ['notice.employer_days', '90', 'ثلاثين يوماً من الموظف وستين يوماً من الشركة'],
    ['notice.employee_days', '30', 'إشعار كتابي قبل شهرين'],
    ['contract.duration_months', '12', 'مدة العقد سنتان'],
    ['contract.duration_months', '2', 'a term of two (2) years'],
    ['contract.start_date', '2026-12-01', 'يبدأ العقد في 2026/11/01'],
    ['contract.start_date', '2027-11-01', 'starting November 1, 2026'],
    ['contract.start_date', '2026-11-01', 'تاريخ المباشرة يحدد لاحقاً'],
    ['contract.duration_months', '12', 'مدة العقد نصف سنة'],
    ['contract.type', 'fixed_term', 'عقد عمل غير محدد المدة'],
    ['contract.type', 'fixed_term', 'a contract without a fixed term'],
    ['contract.type', 'indefinite', 'عقد عمل محدد المدة'],
    ['contract.type', 'specific_task', 'عقد عمل محدد المدة'],
    ['compensation.pay_frequency', 'weekly', 'يدفع الراتب نهاية كل شهر'],
    ['compensation.pay_frequency', 'weekly', 'paid every two weeks'],
    ['compensation.pay_frequency', 'daily', 'يدفع في آخر يوم عمل من كل شهر'],
    ['employer_name', 'شركة الأفق', 'بين شركة الواحة للتجارة'],
    ['job_title', 'مدير مالي', 'يعمل الموظف بوظيفة محاسب'],
    ['termination.penalties', 'خصم 5000 ريال', 'يخصم مبلغ 3000 ريال عند المخالفة'],
]);

it('logs the key of a dropped value, without the document content', function () {
    Log::spy();

    app(ExtractionValidator::class)->validate([
        'terms' => [['key' => 'probation_days', 'value' => '180', 'page' => 1, 'quote' => 'فترة التجربة ثلاثة أشهر']],
        'allowances' => [], 'currency' => null, 'summary' => 'هذا عقد عمل فيه فترة تجربة ثلاثة أشهر.',
    ], [1 => 'فترة التجربة ثلاثة أشهر.']);

    Log::shouldHaveReceived('info')->once()
        ->with('Extracted value is not written in its quote', ['key' => 'probation_days']);
});

it('turns a term or an allowance that does not match its quote into not found', function () {
    $result = app(ExtractionValidator::class)->validate([
        'terms' => [
            ['key' => 'compensation.basic_salary', 'value' => '8000', 'page' => 1, 'quote' => 'الراتب الأساسي 8000 ريال'],
            ['key' => 'probation_days', 'value' => '180', 'page' => 1, 'quote' => 'فترة التجربة ثلاثة أشهر'],
        ],
        'allowances' => [
            ['name' => 'بدل طعام', 'amount' => 500, 'page' => 1, 'quote' => 'بدل طعام 300 ريال'],
            ['name' => 'بدل سكن (30% من الأساسي)', 'amount' => null, 'page' => 1, 'quote' => 'بدل سكن 25% من الأساسي'],
        ],
        'currency' => 'SAR',
        'summary' => 'هذا عقد عمل براتب أساسي 8000 ريال.',
    ], [1 => 'الراتب الأساسي 8000 ريال. بدل طعام 300 ريال. بدل سكن 25% من الأساسي. فترة التجربة ثلاثة أشهر.']);

    expect(array_keys($result->terms))->toBe(['compensation.basic_salary'])
        ->and($result->allowances)->toBe([])
        // A part of the pay is unknown, so the total is not judged.
        ->and($result->computedTotal())->toBeNull();
});
