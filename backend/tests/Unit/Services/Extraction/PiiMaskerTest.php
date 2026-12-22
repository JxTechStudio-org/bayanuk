<?php

use App\Services\Extraction\PiiMasker;
use App\Services\Extraction\TextNormalizer;

beforeEach(function () {
    $this->masker = new PiiMasker(new TextNormalizer);
});

describe('Saudi National ID and Iqama masking', function () {
    it('masks 10-digit Saudi national ID starting with 1', function () {
        $text = 'رقم السجل المدني للطرف الثاني: 1087654321 مسجل في الرياض.';
        expect($this->masker->mask($text))->toBe('رقم السجل المدني للطرف الثاني: [NATIONAL_ID] مسجل في الرياض.');
    });

    it('masks formatted Saudi national ID with dashes or spaces', function () {
        $text = 'الهوية الوطنية: 1-08765432-1 أو 1087 654 321.';
        expect($this->masker->mask($text))->toBe('الهوية الوطنية: [NATIONAL_ID] أو [NATIONAL_ID].');
    });

    it('masks Saudi national ID written in Eastern Arabic numerals', function () {
        $text = 'الهوية الوطنية: ١٠٨٧٦٥٤٣٢١.';
        expect($this->masker->mask($text))->toBe('الهوية الوطنية: [NATIONAL_ID].');
    });

    it('masks 10-digit Saudi resident Iqama starting with 2', function () {
        $text = 'رقم الإقامة للموظف: 2098765432 الصادرة من جوازات جدة.';
        expect($this->masker->mask($text))->toBe('رقم الإقامة للموظف: [IQAMA] الصادرة من جوازات جدة.');
    });

    it('masks formatted Iqama with dashes or spaces', function () {
        $text = 'Iqama Number: 2-09876543-2 or 2098 765 432.';
        expect($this->masker->mask($text))->toBe('Iqama Number: [IQAMA] or [IQAMA].');
    });

    it('masks Iqama written in Eastern Arabic numerals', function () {
        $text = 'رقم الإقامة: ٢٠٩٨٧٦٥٤٣٢.';
        expect($this->masker->mask($text))->toBe('رقم الإقامة: [IQAMA].');
    });
});

describe('Email address masking', function () {
    it('masks standard and corporate email addresses', function () {
        $text = 'للتواصل عبر البريد: hr@company.com.sa أو mohammed.ali@domain.org.';
        expect($this->masker->mask($text))->toBe('للتواصل عبر البريد: [EMAIL] أو [EMAIL].');
    });

    it('does not corrupt emails that contain ID numbers or phone numbers inside them', function () {
        $text = 'User email: employee1087654321@test.com and candidate0501234567@corp.com';
        expect($this->masker->mask($text))->toBe('User email: [EMAIL] and [EMAIL]');
    });
});

describe('IBAN masking', function () {
    it('masks continuous Saudi IBAN', function () {
        $text = 'الراتب يحول إلى الحساب البنكي رقم SA0380000000608010167519 في بنك الراجحي.';
        expect($this->masker->mask($text))->toBe('الراتب يحول إلى الحساب البنكي رقم [IBAN] في بنك الراجحي.');
    });

    it('masks Saudi IBAN separated by spaces', function () {
        $text = 'IBAN: SA03 8000 0000 6080 1016 7519 at Alinma Bank.';
        expect($this->masker->mask($text))->toBe('IBAN: [IBAN] at Alinma Bank.');
    });

    it('masks International IBAN', function () {
        $text = 'UAE Account: AE070331234567890123456 and UK: GB29NWBK60161331926819.';
        expect($this->masker->mask($text))->toBe('UAE Account: [IBAN] and UK: [IBAN].');
    });

    it('masks reversed Saudi IBAN with SA03 at the end resulting from RTL OCR reading', function () {
        $text = 'رقم الآيبان: 7519 1016 6080 0000 8000 SA03 لدى البنك الأهلي.';
        expect($this->masker->mask($text))->toBe('رقم الآيبان: [IBAN] لدى البنك الأهلي.');
    });

    it('masks reversed Saudi IBAN with leading dot before SA03 as seen in RTL OCR sentence end', function () {
        $text = 'ويحول الراتب إلى الحساب البنكي رقم الآيبان 7519 1016 6080 0000 8000 .SA03';
        expect($this->masker->mask($text))->toBe('ويحول الراتب إلى الحساب البنكي رقم الآيبان [IBAN]');
    });

    it('masks reversed Saudi IBAN with 03SA or 30AS at the end', function () {
        $text = 'رقم الآيبان: 7519 1016 6080 0000 8000 03SA والآخر 7519 1016 6080 0000 8000 30AS.';
        expect($this->masker->mask($text))->toBe('رقم الآيبان: [IBAN] والآخر [IBAN].');
    });

    it('masks continuous reversed Saudi IBAN', function () {
        $text = 'IBAN: 75191016608000008000SA03 or 7519101660800000800003SA.';
        expect($this->masker->mask($text))->toBe('IBAN: [IBAN] or [IBAN].');
    });

    it('masks Saudi IBANs with arbitrary check digits (e.g. SA44) in both forward and reversed OCR order', function () {
        $forward = 'حساب الراجحي: SA44 8000 0432 6080 1016 7519 للتحويل.';
        $reversed = 'حساب الراجحي: 7519 1016 6080 0432 8000 SA44 للتحويل.';

        expect($this->masker->mask($forward))->toBe('حساب الراجحي: [IBAN] للتحويل.')
            ->and($this->masker->mask($reversed))->toBe('حساب الراجحي: [IBAN] للتحويل.');
    });

    it('masks Saudi IBANs by pattern even when the check digits are invalid or OCR misread a character', function () {
        $wrongCheckDigits = 'SA99 8000 0000 6080 1016 7519';
        $ocrMisread = 'SA03 8000 0000 6O80 1016 7519';
        $reversedWrongCheck = '7519 1016 6080 0000 8000 SA99';

        expect($this->masker->mask("a {$wrongCheckDigits} b"))->toBe('a [IBAN] b')
            ->and($this->masker->mask("a {$ocrMisread} b"))->toBe('a [IBAN] b')
            ->and($this->masker->mask("a {$reversedWrongCheck} b"))->toBe('a [IBAN] b');
    });
});

describe('Phone number masking', function () {
    it('masks Saudi local mobile numbers (05xxxxxxxx)', function () {
        $text = 'رقم جوال الموظف: 0501234567 للتواصل السريع.';
        expect($this->masker->mask($text))->toBe('رقم جوال الموظف: [PHONE] للتواصل السريع.');
    });

    it('masks Saudi international mobile numbers (+966, 00966, 966)', function () {
        $text = 'الاتصال على +966501234567 أو 00966551234567 أو 966591234567.';
        expect($this->masker->mask($text))->toBe('الاتصال على [PHONE] أو [PHONE] أو [PHONE].');
    });

    it('masks Saudi mobile numbers with spaces or hyphens', function () {
        $text = 'Mobile: +966 50 123 4567 or 050-123-4567.';
        expect($this->masker->mask($text))->toBe('Mobile: [PHONE] or [PHONE].');
    });

    it('masks Saudi landline phone numbers', function () {
        $text = 'هاتف المكتب في الرياض: 0112345678 أو +966 11 234 5678.';
        expect($this->masker->mask($text))->toBe('هاتف المكتب في الرياض: [PHONE] أو [PHONE].');
    });

    it('masks phone numbers written in Eastern Arabic numerals', function () {
        $text = 'جوال الموظف: ٠٥٥١٢٣٤٥٦٧.';
        expect($this->masker->mask($text))->toBe('جوال الموظف: [PHONE].');
    });

    it('masks general international phone numbers', function () {
        $text = 'International support: +1 555 234 5678 or +44 20 7946 0919.';
        expect($this->masker->mask($text))->toBe('International support: [PHONE] or [PHONE].');
    });
});

describe('Preservation of non-PII numbers and contract data', function () {
    it('preserves salaries, bonuses, and allowance numbers', function () {
        $text = 'الراتب الأساسي 12000 ريال، وبدل السكن 3000 ريال، وبدل النقل 1000 ريال.';
        expect($this->masker->mask($text))->toBe($text);
    });

    it('preserves contract clause numbers and day counts', function () {
        $text = 'المادة 14: فترة التجربة 90 يوماً وتمدد إلى 180 يوماً باتفاق الطرفين.';
        expect($this->masker->mask($text))->toBe($text);
    });

    it('preserves dates and years', function () {
        $text = 'يبدأ العقد بتاريخ 2026-11-01 وينتهي في 2027-10-31 ميلادي.';
        expect($this->masker->mask($text))->toBe($text);
    });
});

describe('Realistic full contract samples', function () {
    it('masks all personal identifiers in an Arabic contract clause', function () {
        $clause = 'الطرف الثاني: سارة خالد، رقم الهوية الوطنية: ١٠٨٧٦٥٤٣٢١، جوال: 0551234567، بريد: sarah@example.com، حساب آيبان: SA0380000000608010167519، الراتب الأساسي: 9500 ريال.';
        $masked = $this->masker->mask($clause);

        expect($masked)->toContain('[NATIONAL_ID]')
            ->toContain('[PHONE]')
            ->toContain('[EMAIL]')
            ->toContain('[IBAN]')
            ->toContain('الراتب الأساسي: 9500 ريال')
            ->not->toContain('1087654321')
            ->not->toContain('0551234567')
            ->not->toContain('sarah@example.com')
            ->not->toContain('SA0380000000608010167519');
    });

    it('masks all personal identifiers in an English job offer clause', function () {
        $clause = 'Candidate: John Smith, Resident ID: 2098765432, Contact: +966 50 987 6543, Email: j.smith@enterprise.sa, Bank Account: SA4410000000123456789012, Offer Basic: 18000 SAR.';
        $masked = $this->masker->mask($clause);

        expect($masked)->toContain('[IQAMA]')
            ->toContain('[PHONE]')
            ->toContain('[EMAIL]')
            ->toContain('[IBAN]')
            ->toContain('Offer Basic: 18000 SAR')
            ->not->toContain('2098765432')
            ->not->toContain('+966 50 987 6543')
            ->not->toContain('j.smith@enterprise.sa')
            ->not->toContain('SA4410000000123456789012');
    });
});

// COMPLIANCE: XFER-06. Names and addresses are masked before the text is stored or sent to the
// AI providers. The employer is a term of the analysis, so its name always stays.
describe('Names and addresses', function () {
    it('masks the employee name after its label', function (string $text, string $expected) {
        expect($this->masker->mask($text))->toBe($expected);
    })->with([
        'second party' => ['الطرف الثاني: سارة خالد، الجنسية: سعودية', 'الطرف الثاني: [NAME]، الجنسية: سعودية'],
        'stops at nationality' => ['الطرف الثاني: محمد خالد العتيبي سعودي الجنسية', 'الطرف الثاني: [NAME] سعودي الجنسية'],
        'title after the label' => ['الطرف الثاني: السيدة/ نورة سعد', 'الطرف الثاني: السيدة/ [NAME]'],
        'employee name' => ["اسم الموظف: عبد الله فهد\nالمسمى الوظيفي: محاسب", "اسم الموظف: [NAME]\nالمسمى الوظيفي: محاسب"],
        'title in the text' => ['السيدة سارة محمد (الطرف الثاني)', 'السيدة [NAME] (الطرف الثاني)'],
        'english second party' => ['Second Party: John Doe, Iqama: 2098765432', 'Second Party: [NAME], Iqama: [IQAMA]'],
        'english employee' => ['Employee Name: Ahmed Ali shall report to the manager.', 'Employee Name: [NAME] shall report to the manager.'],
        'english title' => ['represented by Mr. Khalid Saad, CEO', 'represented by Mr. [NAME], CEO'],
    ]);

    it('keeps the employer name', function (string $text) {
        expect($this->masker->mask($text))->toBe($text);
    })->with([
        'الطرف الأول: شركة الأمل للتقنية، سجل تجاري',
        'First Party: Bayanuk Technology Co.',
        'Company Name: Al Amal Trading',
        'اسم الشركة: مؤسسة النخبة',
        'name label under the first party' => "الطرف الأول:\nالاسم: شركة الأمل للتقنية\nالسجل التجاري: 1010",
        'name label under first party, not a company word' => "الطرف الأول:\nالاسم: الأمل للتقنية",
        'english name under first party' => "First Party:\nName: Al Amal Trading",
        'first party on the next line' => "الطرف الأول:\nشركة الأمل للتقنية",
        'company after an employee label' => 'Employee: Bayanuk Company',
        'co. after a title' => 'represented by Mr. Amal Co. Ltd',
        'establishment after the second party' => 'الطرف الثاني: مؤسسة النخبة للمقاولات',
    ]);

    it('masks a name label in the employee block after the employer block', function () {
        $text = "الطرف الأول:\nالاسم: شركة الأمل للتقنية\nالطرف الثاني:\nالاسم: سارة خالد";

        expect($this->masker->mask($text))
            ->toBe("الطرف الأول:\nالاسم: شركة الأمل للتقنية\nالطرف الثاني:\nالاسم: [NAME]");
    });

    it('masks the employee name on the line after the second party', function () {
        expect($this->masker->mask("الطرف الثاني:\nسارة خالد\nالجنسية: سعودية"))
            ->toBe("الطرف الثاني:\n[NAME]\nالجنسية: سعودية");
    });

    it('reads a details heading as the start of the employee block', function (string $text, string $expected) {
        expect($this->masker->mask($text))->toBe($expected);
    })->with([
        'بيانات الموظف' => ["الطرف الأول:\nالاسم: الأمل للتقنية\nبيانات الموظف\nالاسم: سارة خالد", "الطرف الأول:\nالاسم: الأمل للتقنية\nبيانات الموظف\nالاسم: [NAME]"],
        'بيانات الطرف الثاني' => ["الطرف الأول:\nالاسم: الأمل للتقنية\nبيانات الطرف الثاني\nالاسم: سارة خالد", "الطرف الأول:\nالاسم: الأمل للتقنية\nبيانات الطرف الثاني\nالاسم: [NAME]"],
        'Employee Details' => ["First Party:\nName: Al Amal Trading\nEmployee Details\nName: John Smith", "First Party:\nName: Al Amal Trading\nEmployee Details\nName: [NAME]"],
        'بيانات صاحب العمل keeps the employer' => ["بيانات صاحب العمل\nالاسم: الأمل للتقنية", "بيانات صاحب العمل\nالاسم: الأمل للتقنية"],
        'Employer Details keeps the employer' => ["Employer Details\nName: Al Amal Trading", "Employer Details\nName: Al Amal Trading"],
    ]);

    it('reads a party heading alone on its line, without a colon', function (string $text, string $expected) {
        expect($this->masker->mask($text))->toBe($expected);
    })->with([
        'arabic' => ["الطرف الأول\nالاسم: الأمل للتقنية\nالطرف الثاني\nالاسم: سارة خالد", "الطرف الأول\nالاسم: الأمل للتقنية\nالطرف الثاني\nالاسم: [NAME]"],
        'english' => ["First Party\nName: Al Amal Trading\nSecond Party\nName: John Smith", "First Party\nName: Al Amal Trading\nSecond Party\nName: [NAME]"],
    ]);

    it('does not take a word with an attached preposition for a name', function (string $text) {
        expect($this->masker->mask($text))->toBe($text);
    })->with([
        'يلتزم الطرف الثاني: بالحضور في الموعد',
        'الطرف الثاني: للعمل لدى الشركة',
        'الطرف الثاني: كالمعتاد في كل شهر',
        'الموظف: لأداء المهام',
    ]);

    it('still masks names that start with ب, ل or ك', function (string $name) {
        expect($this->masker->mask("الطرف الثاني: {$name}، الجنسية: سعودية"))->toBe('الطرف الثاني: [NAME]، الجنسية: سعودية');
    })->with(['بدر سعد', 'لمى خالد', 'كريم علي', 'بلال أحمد']);

    it('does not take a preposition after a label for a name', function (string $text) {
        expect($this->masker->mask($text))->toBe($text);
    })->with([
        'يعمل الموظف: في مقر الشركة',
        'الموظف: على رأس العمل',
        'الموظف: من تاريخ المباشرة',
        'الموظف: لدى الطرف الأول',
    ]);

    // A name ends before the first verb: what follows it is a term of the contract, and stays.
    it('stops the name before a verb', function (string $text, string $expected) {
        expect($this->masker->mask($text))->toBe($expected);
    })->with([
        'تعمل after one word' => ['الموظف: سارة تعمل بدوام كامل', 'الموظف: [NAME] تعمل بدوام كامل'],
        'تعمل after two words' => ['الطرف الثاني: سارة خالد تعمل بدوام كامل', 'الطرف الثاني: [NAME] تعمل بدوام كامل'],
        'يعمل' => ['الموظف: محمد خالد يعمل بدوام كامل', 'الموظف: [NAME] يعمل بدوام كامل'],
        'تلتزم' => ['الموظفة: نورة سعد تلتزم بأنظمة الشركة', 'الموظفة: [NAME] تلتزم بأنظمة الشركة'],
        'يلتزم' => ['الطرف الثاني: فهد علي يلتزم بساعات العمل', 'الطرف الثاني: [NAME] يلتزم بساعات العمل'],
        'يستحق' => ['الموظف: عبد الله يستحق راتبا شهريا قدره 8000 ريال', 'الموظف: [NAME] يستحق راتبا شهريا قدره 8000 ريال'],
        'تستحق' => ['الموظفة: لمى خالد تستحق إجازة سنوية 30 يوما', 'الموظفة: [NAME] تستحق إجازة سنوية 30 يوما'],
        'يتقاضى' => ['الطرف الثاني: بدر سعد يتقاضى بدل سكن', 'الطرف الثاني: [NAME] يتقاضى بدل سكن'],
        'تتقاضى' => ['الموظفة: سارة تتقاضى بدل نقل', 'الموظفة: [NAME] تتقاضى بدل نقل'],
        'يباشر' => ['الموظف: يوسف أحمد يباشر العمل في 2027-01-01', 'الموظف: [NAME] يباشر العمل في 2027-01-01'],
        'تباشر' => ['المرشحة: تهاني سعد تباشر العمل في 2027-01-01', 'المرشحة: [NAME] تباشر العمل في 2027-01-01'],
        'verb with و' => ['الطرف الثاني: سارة خالد وتعمل بدوام كامل', 'الطرف الثاني: [NAME] وتعمل بدوام كامل'],
        'after a title' => ['السيد/ خالد سعد يعمل بدوام كامل', 'السيد/ [NAME] يعمل بدوام كامل'],
        'english works' => ['Employee: Sara works full time', 'Employee: [NAME] works full time'],
        'english shall' => ['Second Party: Sara Khalid shall work full time', 'Second Party: [NAME] shall work full time'],
        'english commits' => ['Employee Name: Fahad Ali commits to the working hours', 'Employee Name: [NAME] commits to the working hours'],
        'english is entitled' => ['Employee: Lama Khalid is entitled to 30 days of leave', 'Employee: [NAME] is entitled to 30 days of leave'],
        'english receives' => ['Candidate: Badr Saad receives a housing allowance', 'Candidate: [NAME] receives a housing allowance'],
        'english starts' => ['Employee: Yousef Ahmed starts work on 2027-01-01', 'Employee: [NAME] starts work on 2027-01-01'],
    ]);

    // Names that look like verbs (يوسف، يزيد، تركي) are names, and stay masked in full.
    it('keeps masking names that start like a verb', function (string $name) {
        expect($this->masker->mask("الطرف الثاني: {$name}، الجنسية: سعودية"))->toBe('الطرف الثاني: [NAME]، الجنسية: سعودية');
    })->with(['يوسف أحمد', 'يزيد خالد', 'تركي سعد', 'تهاني علي', 'نايف محمد', 'يحيى عمر']);

    it('leaves the parties in normal sentences alone', function (string $text) {
        expect($this->masker->mask($text))->toBe($text);
    })->with([
        'لا يجوز نقل الطرف الثاني إلا بموافقة كتابية',
        'يلتزم الطرف الثاني بعدم المنافسة لمدة سنة',
        'The Employee shall give 30 days notice.',
    ]);

    it('masks a home address up to the next label', function (string $text, string $expected) {
        expect($this->masker->mask($text))->toBe($expected);
    })->with([
        'arabic' => ['العنوان: حي النرجس، الرياض 13325، جوال: 0551234567', 'العنوان: [ADDRESS]، جوال: [PHONE]'],
        'national address' => ["العنوان الوطني: RRRD2929\nالراتب: 8000 ريال", "العنوان الوطني: [ADDRESS]\nالراتب: 8000 ريال"],
        'english' => ['Address: 12 King Fahd Road, Riyadh. Basic salary: 9000 SAR', 'Address: [ADDRESS]. Basic salary: 9000 SAR'],
        'po box' => ['ص.ب 12345 الرياض', '[ADDRESS] الرياض'],
        'email address label' => ['Email Address: a@b.co', 'Email Address: [EMAIL]'],
    ]);
});
