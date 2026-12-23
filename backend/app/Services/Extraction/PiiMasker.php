<?php

namespace App\Services\Extraction;

class PiiMasker
{
    public function __construct(
        private readonly TextNormalizer $normalizer = new TextNormalizer
    ) {}

    /**
     * Mask personal identifiers (Email, IBAN, Phone, National ID, Iqama) from text.
     */
    public function mask(string $text): string
    {
        // 1. Normalize numerals first so Eastern/Arabic-Indic digits (٠-٩) are accurately recognized
        $text = $this->normalizer->normalizeNumerals($text);

        // 2. Mask emails first to protect numbers/names inside email addresses
        $text = $this->maskEmails($text);

        // 3. Mask IBANs (Saudi and International) before general phone/ID numbers
        $text = $this->maskIbans($text);

        // 4. Mask phone numbers (Saudi and International) before 10-digit IDs
        $text = $this->maskPhones($text);

        // 5. Mask Saudi National IDs (10 digits starting with 1)
        $text = $this->maskNationalIds($text);

        // 6. Mask Saudi Iqama numbers (10 digits starting with 2)
        $text = $this->maskIqamas($text);

        // 7. Mask the names of people and home addresses. The employer (الطرف الأول, First Party)
        //    is never masked: its name is a term of the analysis.
        // COMPLIANCE: XFER-06 (identifiers removed before the text reaches Gemini and Voyage)
        $text = $this->maskNames($text);

        return $this->maskAddresses($text);
    }

    /**
     * Labels and titles that are followed by the name of a person, never by the employer.
     */
    private const NAME_LABELS = '(?<!\p{L})(?:الطرف\s+الثاني|اسم\s+(?:الموظفة?|المرشحة?|المتعاقدة?)|الموظفة?|المرشحة?|الاسم'
        .'|Second\s+Party|Employee(?:\'s)?\s+Name|Employee|Full\s+Name|Candidate(?:\'s)?\s+Name|Candidate|(?<![A-Za-z][ \t])Name)'
        .'\s*[:：\/]\s*(?:(?:السيدة?|المكرمة?|الأستاذة?)\s*\/?\s*|(?:Mr|Mrs|Ms|Miss)\.?\s+)?';

    private const NAME_TITLES = '(?:(?:السيدة?|المكرمة?|الأستاذة?)\s*\/\s*|(?:السيدة?|المكرمة?)\s+|\b(?:Mr|Mrs|Ms|Miss)\.?\s+)';

    /**
     * Words that end a name: what follows a name in a contract, and the labels of the parties.
     */
    private const NAME_STOP_WORDS = [
        'سعودي', 'سعودية', 'سعودي.', 'الجنسية', 'الجنسيه', 'الجنسية:', 'رقم', 'هوية', 'الهوية', 'ويشار', 'ويُشار', 'المقيم', 'المقيمة',
        'بموجب', 'وعنوانه', 'العنوان', 'جوال', 'الطرف', 'الموظف', 'الموظفة', 'صاحب', 'و',
        'nationality', 'national', 'saudi', 'id', 'iqama', 'holder', 'residing', 'hereinafter', 'second', 'first', 'party',
        'employee', 'employer', 'address', 'phone', 'email', 'and',
        // Prepositions: "يعمل الموظف: في مقر الشركة" has no name after the label.
        'في', 'على', 'من', 'لدى', 'إلى', 'الى', 'عن', 'مع', 'حتى', 'خلال', 'عند',
    ];

    /**
     * Verbs that follow the employee's name in a contract: the name ends before them
     * ("الموظف: سارة تعمل بدوام كامل"). Present tense, both genders. A list, not the ي/ت prefix:
     * many names start with those letters (يوسف، يزيد، تركي، تهاني). English verbs are lower case
     * and already end a name.
     */
    private const NAME_VERBS = [
        'يعمل', 'تعمل', 'يلتزم', 'تلتزم', 'يستحق', 'تستحق', 'يتقاضى', 'تتقاضى', 'يباشر', 'تباشر',
        'يتعهد', 'تتعهد', 'يقر', 'تقر', 'يوافق', 'توافق', 'يقوم', 'تقوم', 'يشغل', 'تشغل', 'يخضع', 'تخضع',
        'يحصل', 'تحصل', 'يكون', 'تكون', 'يحق', 'يلتحق', 'تلتحق', 'يمنح', 'تمنح', 'يشار', 'تشار', 'يُشار', 'تُشار',
    ];

    /**
     * A name with one of these words is an organization, never a person: it is never masked.
     */
    private const ORGANIZATION_WORDS = ['شركة', 'مؤسسة', 'company', 'co', 'corporation', 'llc', 'ltd', 'inc', 'est'];

    /**
     * Labels that name a person only when they are not in the employer's block.
     */
    private const GENERIC_NAME_LABEL = '/^(?:الاسم|Full\s+Name|Name)\s*[:：\/]/u';

    // Party headings, with or without a colon, alone on a line or not: "الطرف الثاني",
    // "بيانات الموظف", "Employee Details".
    private const EMPLOYER_HEADING = '/الطرف\s+الأول|First\s+Party|بيانات\s+صاحب\s+العمل|صاحب\s+العمل\s*[:：]'
        .'|Employer\s+Details|Employer\s*[:：]/u';

    private const EMPLOYEE_HEADING = '/الطرف\s+الثاني|Second\s+Party|بيانات\s+(?:الموظفة?|المرشحة?)'
        .'|(?:Employee|Candidate)\s+Details|(?:الموظفة?|المرشحة?|Employee|Candidate)\s*[:：]/u';

    /**
     * Mask the name that follows a label of the employee (الطرف الثاني:, Employee Name:) or a
     * title (السيد/, Mr.). At most four words, stopping at punctuation or at a stop word.
     */
    private function maskNames(string $text): string
    {
        $word = '[\p{L}\p{M}\'’.-]+';
        // A word followed by a colon is the next label ("الطرف الثاني:\nالاسم: ..."), not a name.
        $notLabel = '(?![^\s:：]+[ \t]*[:：])';
        $patterns = [
            '/('.self::NAME_LABELS.')('.$notLabel.$word.'(?:[ \t]+'.$word.'){0,3})/u',
            '/('.self::NAME_TITLES.')('.$notLabel.$word.'(?:[ \t]+'.$word.'){0,3})/u',
        ];

        foreach ($patterns as $pattern) {
            $text = preg_replace_callback($pattern, function (array $captured) use ($text): string {
                [$whole, $offset] = $captured[0];
                $match = [$whole, $captured[1][0], $captured[2][0]];

                // "الطرف الأول:\nالاسم: شركة الأمل": a plain name label in the employer's block.
                if (preg_match(self::GENERIC_NAME_LABEL, $match[1]) === 1 && $this->inEmployerBlock(substr($text, 0, $offset))) {
                    return $match[0];
                }

                $kept = [];

                foreach (preg_split('/[ \t]+/u', $match[2]) ?: [] as $token) {
                    // A Latin word in lower case is not part of a name ("Ahmed Ali shall ..."), and neither
                    // is an Arabic word with an attached preposition (بالحضور، للعمل، كالمعتاد، لأداء).
                    if (in_array(mb_strtolower(trim($token, '.')), self::NAME_STOP_WORDS, true)
                        || $this->isVerb($token)
                        || preg_match('/^[a-z]/', $token) === 1
                        || preg_match('/^(?:[بك]ال|لل|[لب][أإ])/u', $token) === 1) {
                        break;
                    }

                    $kept[] = $token;
                }

                $organization = array_filter($kept, fn (string $token): bool => in_array(mb_strtolower(trim($token, '.')), self::ORGANIZATION_WORDS, true));

                if ($kept === [] || $organization !== []) {
                    return $match[0];
                }

                $name = implode(' ', $kept);

                return $match[1].'[NAME]'.mb_substr($match[2], mb_strlen($name));
            }, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;
        }

        return $text;
    }

    /**
     * True for a verb that ends a name, also with و or ف before it (وتعمل، فيلتزم).
     */
    private function isVerb(string $token): bool
    {
        // A regex, not trim(): trim() works on bytes, and the bytes of ، are also in ت.
        $word = preg_replace('/^[.,،]+|[.,،]+$/u', '', $token) ?? $token;

        return in_array($word, self::NAME_VERBS, true)
            || in_array(preg_replace('/^[وف]/u', '', $word), self::NAME_VERBS, true);
    }

    /**
     * True when the last party heading before this point is the employer's (الطرف الأول, First Party).
     */
    private function inEmployerBlock(string $before): bool
    {
        $last = function (string $pattern) use ($before): int {
            if (preg_match_all($pattern, $before, $matches, PREG_OFFSET_CAPTURE) < 1) {
                return -1;
            }

            return (int) end($matches[0])[1];
        };

        $employer = $last(self::EMPLOYER_HEADING);

        return $employer >= 0 && $employer > $last(self::EMPLOYEE_HEADING);
    }

    /**
     * Mask a home or national address after its label, up to the end of the line or the next
     * label, and post office boxes. Masked before the text leaves the server (XFER-06).
     */
    private function maskAddresses(string $text): string
    {
        $label = '(?<![A-Za-z][ \t])(?<!\p{L})(?:العنوان(?:\s+الوطني)?|عنوان\s+(?:السكن|الإقامة|الاقامة|الموظفة?|المراسلات)|مقر\s+السكن'
            .'|(?:Home\s+|Residential\s+|National\s+)?Address)\s*[:：]\s*';
        $end = '(?=[ \t]*(?:\R|$|[;؛]|\.(?:\s|$)|[،,][ \t]*[^\s،,:：.]+(?:[ \t]+[^\s،,:：.]+){0,2}[ \t]*[:：]))';

        $text = preg_replace('/('.$label.')[^\r\n;؛]{1,150}?'.$end.'/u', '$1[ADDRESS]', $text) ?? $text;

        return preg_replace('/(?:ص\s*\.?\s*ب|P\.?\s*O\.?\s*Box)\s*[:：]?\s*\d+/iu', '[ADDRESS]', $text) ?? $text;
    }

    /**
     * Mask email addresses.
     */
    private function maskEmails(string $text): string
    {
        return preg_replace(
            '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/u',
            '[EMAIL]',
            $text
        ) ?? $text;
    }

    /**
     * Mask International and Saudi IBANs (both standard and OCR-reversed orientations).
     * Saudi IBAN forward: SA + 2 digits + 20 alphanumeric chars (with optional spaces).
     * Saudi IBAN reversed: 20 alphanumeric chars + SA/check-digits (resulting from RTL OCR reading).
     * General IBAN: 2 uppercase letters + 2 digits + 11 to 30 alphanumeric characters.
     */
    private function maskIbans(string $text): string
    {
        // 1. Forward Saudi IBAN with any 2 check digits (continuous or formatted with spaces)
        // E.g. SA03 8000 0000 6080 1016 7519 or SA44 1234 5678 9012 3456 7890
        $text = preg_replace(
            '/\bSA\s*\d{2}(?:[ ]?[0-9A-Z]{4}){5}\b|\bSA\s*\d{22}\b/i',
            '[IBAN]',
            $text
        ) ?? $text;

        // 2. Reversed Saudi IBAN with any 2 check digits (common in RTL OCR scanning of Arabic contracts)
        // E.g. 7519 1016 6080 0000 8000 SA03 or ... 8000 .SA03 or ... 7890 SA44 or ... 44SA
        $text = preg_replace(
            '/\b(?:[0-9A-Z]{4}[ ]?){5}[\s.]*(?:SA\s*\d{2}|\d{2}\s*SA|\d{2}\s*AS|AS\s*\d{2})\b|\b[0-9A-Z]{20}[\s.]*(?:SA\s*\d{2}|\d{2}\s*SA|\d{2}\s*AS|AS\s*\d{2})\b/i',
            '[IBAN]',
            $text
        ) ?? $text;

        // 3. General International IBANs without absorbing arbitrary words/spaces
        return preg_replace(
            '/\b[A-Z]{2}\d{2}(?:[ ]?[0-9A-Z]{4}){2,7}(?:[ ]?[0-9A-Z]{1,4})?\b|\b[A-Z]{2}\d{2}[0-9A-Z]{11,30}\b/',
            '[IBAN]',
            $text
        ) ?? $text;
    }

    /**
     * Mask Saudi and international phone numbers.
     */
    private function maskPhones(string $text): string
    {
        // 1. Saudi mobile numbers:
        // Formats:
        // - Local: 0501234567, 050 123 4567, 050-123-4567
        // - International: +966501234567, +966 50 123 4567, 00966501234567, 966501234567
        $saudiMobile = '/(?<!\d)(?:(?:\+966|00966|966)[ \t-]?)?0?5\d(?:[ \t-]?\d{3}[ \t-]?\d{4}|\d{7})(?!\d)/u';
        $text = preg_replace($saudiMobile, '[PHONE]', $text) ?? $text;

        // 2. Saudi landline numbers (011..., 012..., etc.)
        // Formats: 0112345678, +966 11 234 5678, 011-234-5678
        $saudiLandline = '/(?<!\d)(?:(?:\+966|00966|966)[ \t-]?)?0?1[1-7](?:[ \t-]?\d{3}[ \t-]?\d{4}|\d{6,7})(?!\d)/u';
        $text = preg_replace($saudiLandline, '[PHONE]', $text) ?? $text;

        // 3. General international phone numbers with + or 00 prefix
        // E.g. +1 555 234 5678, +44 20 7946 0919, +971 50 123 4567
        $intlPhone = '/(?<!\d)(?:\+|00)[1-9]\d{0,2}[ \t-]?(?:\(?\d{1,4}\)?[ \t-]?)?\d{2,4}[ \t-]?\d{3,4}(?:[ \t-]?\d{1,4})?(?!\d)/u';
        $text = preg_replace($intlPhone, '[PHONE]', $text) ?? $text;

        return $text;
    }

    /**
     * Mask Saudi Citizen National ID numbers (10 digits starting with 1).
     * Formats: 1012345678, 1-01234567-8, 1012 345 678
     */
    private function maskNationalIds(string $text): string
    {
        return preg_replace(
            '/(?<!\d)(?:1\d{9}|1-\d{8}-\d|1\d{3}[ \t]\d{3}[ \t]\d{3})(?!\d)/u',
            '[NATIONAL_ID]',
            $text
        ) ?? $text;
    }

    /**
     * Mask Saudi Resident Iqama numbers (10 digits starting with 2).
     * Formats: 2012345678, 2-01234567-8, 2012 345 678
     */
    private function maskIqamas(string $text): string
    {
        return preg_replace(
            '/(?<!\d)(?:2\d{9}|2-\d{8}-\d|2\d{3}[ \t]\d{3}[ \t]\d{3})(?!\d)/u',
            '[IQAMA]',
            $text
        ) ?? $text;
    }
}
