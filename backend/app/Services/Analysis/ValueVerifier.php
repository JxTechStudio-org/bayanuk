<?php

namespace App\Services\Analysis;

/**
 * Checks that a value is written in its own quote. QuoteVerifier checks that the quote is in its page.
 *
 * Yes/no values and the code `other` are the model's reading of a sentence, not words in it,
 * so there is nothing to compare and they pass.
 */
class ValueVerifier
{
    private const MONTHS = [
        1 => 'يناير|january|jan', 2 => 'فبراير|february|feb', 3 => 'مارس|march|mar', 4 => 'ابريل|april|apr',
        5 => 'مايو|may', 6 => 'يونيو|يونيه|june|jun', 7 => 'يوليو|يوليه|july|jul', 8 => 'اغسطس|august|aug',
        9 => 'سبتمبر|september|sept|sep', 10 => 'اكتوبر|october|oct', 11 => 'نوفمبر|november|nov', 12 => 'ديسمبر|december|dec',
    ];

    private const INDEFINITE = '/غير (ال)?(محدد|محدود)|مفتوح|دايم|\b(indefinite|unlimited|open ended|permanent|(non|no|not|without a) fixed)\b/u';

    private const FIXED_TERM = '/(?<!غير )(?<!غير ال)(محدد|محدود)|(?<!non )(?<!no )(?<!not )(?<!without a )\b(fixed|limited|definite)\b/u';

    /** "عقد سنوي" and a contract with an end date also state a fixed term. */
    private const HAS_END = '/سنوي|[يت]نتهي|\b(annual|ends?|ending|expires?)\b/u';

    private const SPECIFIC_TASK = '/عمل (معين|محدد(?!ه? (ال)?مده))|مهمه|مشروع|انجاز|\b(tasks?|projects?|assignment|specific (work|job)|piece of work)\b/u';

    private const BIWEEKLY = '/اسبوعين|\b(bi ?weekly|fortnight(ly)?|(two|2) weeks|14 days|(other|second) week)\b/u';

    public function __construct(private readonly NumberReader $reader) {}

    public function matches(string $key, string|float $value, string $quote): bool
    {
        if (is_float($value)) {
            return in_array($value, match (TermCatalog::unit($key, null)) {
                'days' => $this->reader->days($quote),
                'months' => $this->reader->months($quote),
                default => $this->reader->amounts($quote),
            }, true);
        }

        return match ($key) {
            'contract.start_date' => $this->hasDate($value, $quote),
            'contract.type' => $this->hasContractType($value, $quote),
            'compensation.pay_frequency' => $this->hasPayFrequency($value, $quote),
            'employer_name', 'job_title' => $this->hasWords($value, $quote),
            default => $this->hasNumbersOf($value, $quote),
        };
    }

    public function hasAmount(float $amount, string $quote): bool
    {
        return in_array($amount, $this->reader->amounts($quote), true);
    }

    /**
     * Every number in a free text is also in the quote. 0 and 1 are skipped: "8:00" may be written "8",
     * and "one" and "أحد" are often not numbers.
     */
    public function hasNumbersOf(string $text, string $quote): bool
    {
        $numbers = array_filter($this->reader->numbers($text), fn (float $number): bool => $number > 1);
        $written = [...$this->reader->amounts($quote), ...$this->reader->days($quote), ...$this->reader->months($quote)];

        return array_diff($numbers, $written) === [];
    }

    private function hasWords(string $text, string $quote): bool
    {
        $quote = $this->reader->simplify($quote);

        foreach (explode(' ', $this->reader->simplify($text)) as $word) {
            // "المحاسب" and "محاسب" are the same title.
            if (! str_contains($quote, (string) preg_replace('/^ال(?=.{3})/u', '', $word))) {
                return false;
            }
        }

        return true;
    }

    private function hasDate(string $date, string $quote): bool
    {
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));
        $text = (string) preg_replace('/(?<=\d)[.,](?=\d)/', ' ', $this->reader->simplify($quote));

        $y = "(?:{$year}|".substr((string) $year, 2).')';
        $numeric = "/(?<!\d)(?:{$year} 0?{$month} 0?{$day}|0?{$day} 0?{$month} {$y}|0?{$month} 0?{$day} {$y})(?!\d)/";
        if (preg_match($numeric, $text) === 1) {
            return true;
        }

        $hasDay = preg_match("/(?<!\d)0?{$day}(?!\d)/", $text) === 1
            || in_array((float) $day, $this->reader->numbers($text), true)
            || ($day === 1 && preg_match('/\b(الاول|اول|first)\b/u', $text) === 1);

        return $hasDay
            && preg_match("/(?<!\d){$year}(?!\d)/", $text) === 1
            && preg_match('/(?<!\p{L})(?:'.self::MONTHS[$month].')(?!\p{L})/u', $text) === 1;
    }

    private function hasContractType(string $type, string $quote): bool
    {
        $text = $this->reader->simplify($quote);

        return match ($type) {
            'indefinite' => preg_match(self::INDEFINITE, $text) === 1,
            // "مدة العقد سنتان" also states a fixed term.
            'fixed_term' => preg_match(self::FIXED_TERM, $text) === 1
                || (preg_match(self::INDEFINITE, $text) !== 1 && ($this->reader->hasPeriod($quote) || preg_match(self::HAS_END, $text) === 1)),
            'specific_task' => preg_match(self::SPECIFIC_TASK, $text) === 1,
            default => true,
        };
    }

    private function hasPayFrequency(string $frequency, string $quote): bool
    {
        $text = $this->reader->simplify($quote);

        return match ($frequency) {
            'monthly' => preg_match('/شهر|month/u', $text) === 1,
            'biweekly' => preg_match(self::BIWEEKLY, $text) === 1,
            'weekly' => preg_match('/اسبوع|week/u', $text) === 1 && preg_match(self::BIWEEKLY, $text) !== 1,
            'daily' => preg_match('/يومي|(كل|لكل|عن) يوم|\b(daily|(per|every|each|a) day)\b/u', $text) === 1,
            default => true,
        };
    }
}
