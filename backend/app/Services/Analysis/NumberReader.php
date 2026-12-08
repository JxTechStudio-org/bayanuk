<?php

namespace App\Services\Analysis;

/**
 * Reads the numbers and periods written in Arabic or English text, in digits or in words:
 * "8,000", "ثمانية آلاف وخمسمائة", "forty-eight", "سنة ونصف", "three (3) months".
 *
 * @phpstan-type ReadNumber array{value: float, start: int, end: int}
 */
class NumberReader
{
    /** The words after the slash are how some PDFs give "ثلاث" and "آلاف" (لا read as ال). */
    private const WORDS = [
        1 => 'واحد واحده احد احدي one',
        2 => 'اثنان اثنين اثنا اثني اثنتان اثنتين اثنتا اثنتي two',
        3 => 'ثلاث ثلاثه three / ثالث ثالثه',
        4 => 'اربع اربعه four',
        5 => 'خمس خمسه five',
        6 => 'ست سته six',
        7 => 'سبع سبعه seven',
        8 => 'ثمان ثماني ثمانيه eight',
        9 => 'تسع تسعه nine',
        10 => 'عشر عشره ten',
        11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen', 15 => 'fifteen',
        16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen',
        20 => 'عشرون عشرين twenty',
        30 => 'ثلاثون ثلاثين thirty / ثالثون ثالثين',
        40 => 'اربعون اربعين forty',
        50 => 'خمسون خمسين fifty',
        60 => 'ستون ستين sixty',
        70 => 'سبعون سبعين seventy',
        80 => 'ثمانون ثمانين eighty',
        90 => 'تسعون تسعين ninety',
        100 => 'مايه ميه hundred',
        200 => 'مايتان مايتين مايتا مايتي ميتان ميتين ميتا ميتي',
        300 => 'ثلاثمايه ثلاثميه / ثالثمايه ثالثميه',
        400 => 'اربعمايه اربعميه',
        500 => 'خمسمايه خمسميه',
        600 => 'ستمايه ستميه',
        700 => 'سبعمايه سبعميه',
        800 => 'ثمانمايه ثمانميه ثمانيمايه ثمانيميه',
        900 => 'تسعمايه تسعميه',
        1000 => 'الف الاف الفا thousand k / االف',
        2000 => 'الفان الفين الفي',
    ];

    /** Word => [unit, count]. The count is for a word with no number before it. */
    private const PERIODS = [
        'يوم' => ['day', 1], 'يوما' => ['day', 1], 'ايام' => ['day', 0], 'يومان' => ['day', 2], 'يومين' => ['day', 2],
        'day' => ['day', 1], 'days' => ['day', 0],
        'اسبوع' => ['week', 1], 'اسبوعا' => ['week', 1], 'اسابيع' => ['week', 0], 'اسبوعان' => ['week', 2], 'اسبوعين' => ['week', 2],
        'week' => ['week', 1], 'weeks' => ['week', 0],
        'شهر' => ['month', 1], 'شهرا' => ['month', 1], 'اشهر' => ['month', 0], 'شهور' => ['month', 0], 'شهران' => ['month', 2], 'شهرين' => ['month', 2],
        'month' => ['month', 1], 'months' => ['month', 0], 'mth' => ['month', 1], 'mths' => ['month', 0], 'mos' => ['month', 0],
        'سنه' => ['year', 1], 'سنوات' => ['year', 0], 'سنين' => ['year', 0], 'سنتان' => ['year', 2], 'سنتين' => ['year', 2],
        'عام' => ['year', 1], 'عاما' => ['year', 1], 'اعوام' => ['year', 0], 'عامان' => ['year', 2], 'عامين' => ['year', 2],
        'year' => ['year', 1], 'years' => ['year', 0], 'yr' => ['year', 1], 'yrs' => ['year', 0],
    ];

    /** Words that may stand between a number and its period: "30 calendar days". */
    private const BETWEEN = ['calendar', 'working', 'business', 'consecutive', 'continuous', 'full', 'complete', 'paid', 'gregorian'];

    private const HOURS = ['ساعه', 'ساعات', 'hour', 'hours'];

    /** @var array<string, int> */
    private array $words = [];

    public function __construct(private readonly QuoteVerifier $quotes = new QuoteVerifier)
    {
        foreach (self::WORDS as $value => $words) {
            foreach (explode(' ', str_replace('/ ', '', $words)) as $word) {
                $this->words[$word] = $value;
            }
        }
    }

    /**
     * One spelling for each word, on top of what QuoteVerifier ignores: ة = ه, ئ = ي, and مسئول = مسؤول.
     */
    public function simplify(string $text): string
    {
        return str_replace(['ئو', 'ؤ', 'ة', 'ئ'], ['وو', 'و', 'ه', 'ي'], $this->quotes->simplify($text));
    }

    /**
     * @return list<float>
     */
    public function numbers(string $text): array
    {
        return array_column($this->read($this->tokens($text)), 'value');
    }

    /**
     * Like numbers(), and "10 000" is also read as 10000.
     *
     * @return list<float>
     */
    public function amounts(string $text): array
    {
        preg_match_all('/(?<![\d.,])\d{1,3}(?: \d{3})+(?![\d.,])/', $this->simplify($text), $spaced);

        return [
            ...$this->numbers($text),
            ...array_map(fn (string $number): float => (float) str_replace(' ', '', $number), $spaced[0]),
        ];
    }

    /**
     * Every period in the text, in days. A month is 30 days. A number without a unit is kept as it is.
     *
     * @return list<float>
     */
    public function days(string $text): array
    {
        return [
            ...$this->convert($text, ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 360]),
            ...$this->convert($text, ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365]),
        ];
    }

    /**
     * Every period in the text, in months. A number without a unit is kept as it is.
     *
     * @return list<float>
     */
    public function months(string $text): array
    {
        return [
            ...$this->convert($text, ['day' => 1 / 30, 'month' => 1, 'year' => 12]),
            ...$this->convert($text, ['day' => 12 / 365, 'month' => 1, 'year' => 12]),
        ];
    }

    public function hasPeriod(string $text): bool
    {
        return array_filter($this->periods($text), fn (array $period): bool => $period['unit'] !== null) !== [];
    }

    /**
     * @param  array<string, int|float>  $factors
     * @return list<float>
     */
    private function convert(string $text, array $factors): array
    {
        $values = [];
        $previous = null;

        foreach ($this->periods($text) as $period) {
            $unit = $period['unit'];
            if ($unit !== null && ! isset($factors[$unit])) {
                $previous = null;

                continue;
            }

            $value = round($period['value'] * ($unit === null ? 1 : $factors[$unit]), 2);
            $values[] = $value;

            // "سنة وستة أشهر" is also one period of 18 months.
            if ($unit !== null && $previous !== null && $period['joined'] && $factors[$previous['unit']] > $factors[$unit]) {
                $values[] = $previous['value'] + $value;
            }
            $previous = $unit === null ? null : ['unit' => $unit, 'value' => $value];
        }

        return $values;
    }

    /**
     * @return list<array{value: float, unit: string|null, joined: bool}>
     */
    private function periods(string $text): array
    {
        $tokens = $this->tokens($text);
        $numbers = $this->read($tokens);
        $periods = [];
        $used = [];

        foreach ($numbers as $number) {
            $at = $number['end'];
            // "three (3) months": both numbers belong to "months".
            while (isset($tokens[$at]) && (in_array($tokens[$at], self::BETWEEN, true) || $this->isSameNumber($numbers, $at, $number['value']))) {
                $at++;
            }

            // "الأشهر الثلاثة الأولى": the number comes after its period.
            $before = $number['start'] - 1;
            if (str_starts_with($tokens[$number['start']], 'ال') && preg_match('/^(ب|ل|و|ف)?(ال|ل)(اشهر|شهور|ايام|اسابيع|سنوات)$/u', $tokens[$before] ?? '') === 1) {
                $at = $before;
            }

            $unit = $this->period($tokens[$at] ?? '')[0] ?? null;
            if ($unit !== null) {
                $used[$at] = true;
            }
            $periods[$number['start']] = [
                'value' => $number['value'] + ($unit !== null && $this->halfLength($tokens, $at + 1) > 0 ? 0.5 : 0),
                'unit' => $unit,
                'joined' => $this->isJoined($tokens, $number['start']),
            ];
        }

        foreach ($tokens as $at => $token) {
            [$unit, $count] = $this->period($token) ?? [null, 0];
            if ($count > 0 && ! isset($used[$at])) {
                // "نصف سنة", "half a year"
                $isHalfOf = preg_match('/(^| )(نصف|half( an?)?)$/u', implode(' ', array_slice($tokens, max(0, $at - 2), min(2, $at)))) === 1;
                $periods[$at] = [
                    'value' => ($isHalfOf ? 0.5 : $count) + ($this->halfLength($tokens, $at + 1) > 0 ? 0.5 : 0),
                    'unit' => $unit,
                    'joined' => $this->isJoined($tokens, $at),
                ];
            }
        }

        ksort($periods);

        return array_values($periods);
    }

    /**
     * @param  list<string>  $tokens
     * @return list<ReadNumber>
     */
    private function read(array $tokens): array
    {
        $numbers = [];
        $count = count($tokens);

        for ($at = 0; $at < $count; $at++) {
            $first = $this->value($tokens[$at]);
            if ($first === null) {
                continue;
            }

            $start = $at;
            $total = 0.0;       // Closed thousands
            $current = $first;  // The part still being read
            $last = $first;
            // "ألفا ريال" is 2000, while "عشرون ألفاً" ends in the same letters.
            if ($this->strip($tokens[$at]) === 'الفا') {
                $current = 2000.0;
            }
            if ($current === 1000.0 || $current === 2000.0) {
                [$total, $current] = ctype_digit($tokens[$at][0]) ? [0.0, $current] : [$current, 0.0];
            }

            while ($at + 1 < $count) {
                $skip = $tokens[$at + 1] === 'and' || $tokens[$at + 1] === 'و' ? 2 : 1;
                $next = $tokens[$at + $skip] ?? '';
                $value = $this->value($next);
                if ($value === null) {
                    break;
                }

                $isDigits = ctype_digit($next[0]);
                $isArabic = preg_match('/^\p{Arabic}/u', $next) === 1;
                // Digits are whole numbers: "500 و 30" is two. Only "8 آلاف و500" continues with digits.
                $isWhole = ctype_digit($tokens[$at][0]) || ($isDigits && $current > 0);
                $joined = $skip === 2 || ($isArabic && ! isset($this->words[$next]) && str_starts_with($next, 'و'));

                if (! $isDigits && ! $joined && $value === 1000.0 && $total === 0.0 && $current > 0) {
                    $total = $current * 1000;
                    $current = 0.0;
                } elseif (! $isDigits && ! $joined && $value === 100.0 && $current > 0 && $current < 100) {
                    $current *= 100;
                } elseif (! $isDigits && ! $joined && $isArabic && $value === 10.0 && $last < 10 && ! ctype_digit($tokens[$at][0])) {
                    $current += 10; // خمسة عشر
                } elseif (! $isWhole && ($joined || (! $isArabic && ! $isDigits)) && $this->canAdd($total, $current, $last, $value, $isArabic || $isDigits)) {
                    $current += $value;
                } else {
                    break;
                }

                $last = $value;
                $at += $skip;
            }

            // "42 ساعة ونصف"
            if (in_array($tokens[$at + 1] ?? '', self::HOURS, true) && $this->halfLength($tokens, $at + 2) > 0) {
                $at++;
            }
            $half = $this->halfLength($tokens, $at + 1);
            $at += $half;
            $numbers[] = [
                // "8 آلاف ونصف" is 8500.
                'value' => $total + $current + ($half === 0 ? 0 : ($total > 0 && $current === 0.0 ? 500 : 0.5)),
                'start' => $start,
                'end' => $at + 1,
            ];
        }

        return $numbers;
    }

    /**
     * Whether the next word continues the number: "خمسة وعشرون" does, "ثلاثين وستين" is two numbers.
     */
    private function canAdd(float $total, float $current, float $last, float $value, bool $isArabic): bool
    {
        return match (true) {
            $current === 0.0 => $total > 0 && $value < 1000,
            $value >= 100 => false,
            $last >= 100 => fmod($current, 100) === 0.0 && $total + $current < 1_000_000 && $current < 1000,
            $isArabic => $last < 10 && $value >= 20 && fmod($value, 10) === 0.0,
            default => $last >= 20 && fmod($last, 10) === 0.0 && $value < 10,
        };
    }

    private function value(string $token): ?float
    {
        if ($token === '') {
            return null;
        }
        if (! ctype_digit($token[0])) {
            return isset($this->words[$this->strip($token)]) ? (float) $this->words[$this->strip($token)] : null;
        }

        // One or two digits after the last dot or comma are decimals: 37.5, 8,000.00. Three are thousands: 8.000.
        preg_match('/^(.*?)(?:[.,](\d{1,2}))?$/', $token, $parts);

        return (float) (str_replace([',', '.'], '', $parts[1]).'.'.($parts[2] ?? '0'));
    }

    /**
     * @return array{string, int}|null
     */
    private function period(string $token): ?array
    {
        return self::PERIODS[$this->strip($token)] ?? null;
    }

    /**
     * The word without و، ب، ل، ف، ك or ال before it, when what is left is a known word.
     */
    private function strip(string $token): string
    {
        if (isset($this->words[$token]) || isset(self::PERIODS[$token])) {
            return $token;
        }

        foreach (['/^و/u', '/^ال/u', '/^وال/u', '/^و?[بلفك]/u', '/^و?[بفك]ال/u', '/^و?لل/u'] as $prefix) {
            $word = (string) preg_replace($prefix, '', $token);
            if (isset($this->words[$word]) || isset(self::PERIODS[$word])) {
                return $word;
            }
        }

        return $token;
    }

    /**
     * How many words "and a half" takes here, or 0.
     *
     * @param  list<string>  $tokens
     */
    private function halfLength(array $tokens, int $at): int
    {
        $found = preg_match('/^(ونصف|و نصف|and a half|and half)\b/u', implode(' ', array_slice($tokens, $at, 3)), $half);

        return $found === 1 ? substr_count($half[1], ' ') + 1 : 0;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function isJoined(array $tokens, int $at): bool
    {
        return str_starts_with($tokens[$at], 'و') || in_array($tokens[$at - 1] ?? '', ['and', 'و'], true);
    }

    /**
     * @param  list<ReadNumber>  $numbers
     */
    private function isSameNumber(array $numbers, int $at, float $value): bool
    {
        foreach ($numbers as $number) {
            if ($number['value'] === $value && $at >= $number['start'] && $at < $number['end']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*|[^\s\d]+/u', $this->simplify($text), $matches);

        return $matches[0];
    }
}
