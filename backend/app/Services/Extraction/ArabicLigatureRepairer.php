<?php

namespace App\Services\Extraction;

/**
 * Repairs Arabic words broken by PDF fonts that store the lam-alif ligature in reversed order.
 *
 * In affected PDFs every "لا" is extracted as "ال" (and "لأ" as "أل", "لإ" as "إل", "لآ" as "آل"),
 * e.g. العلاوة -> العالوة, لائحة -> الئحة, ثلاث -> ثالث, ريال -> لاير (whole word reversed).
 *
 * Every word gets candidates (each alif+lam pair swapped, plus the whole word reversed) and the word
 * list decides. Many broken forms are also real words (العب/لاعب, الطالب/الطلاب, وال/ولا), so how
 * far the repair goes depends on the page:
 * - A page with markers that correct Arabic never contains (األ, اإل, اآل, اال, إال, خالل, هللا) is broken:
 *   a candidate wins when it is clearly more frequent than the extracted word.
 * - "ال", "وال" and "فال" alone are not markers: they also appear in correct text ("تلتزم ال شركة",
 *   "وال المنطقة"), and turning them into لا/ولا/فلا adds a negation. They are only repaired on a broken page.
 * - On any other page a word that is itself in the word list is never changed; only words the list
 *   does not know (العالوة, الئحة) are repaired.
 * Whole-word reversal is only tried for words containing "لا" (لاير -> ريال, هللا -> الله), so real
 * words whose reversal is another word (مهل/لهم, لوح/حول, موقت/تقوم) are never reversed.
 *
 * On broken pages a small hand-written list of common broken words (FALLBACK_WORDS) is applied first,
 * so they are repaired even when no word list is installed (production today).
 */
class ArabicLigatureRepairer
{
    /**
     * Patterns that only appear in text whose lam-alif ligatures were extracted in reversed order.
     *
     * @var list<string>
     */
    private const BROKEN_MARKERS = [
        '/ا[أإآا]ل/u',                     // األول, اإلشعار, اآلخر, االلتزام (the article followed by a reversed لأ/لإ/لآ/لا)
        '/(?<!\p{L})(?:إال|خالل)(?!\p{L})/u', // إلا and خلال extracted reversed (not "ال" alone: see the class docblock)
        '/هللا(?!\p{L})/u',                 // الله reversed
    ];

    /**
     * Common broken words and their repair, applied on broken pages before the word list. Hand-written (not taken
     * from any third-party list) and limited to forms that are not real words, except those a broken page
     * makes unambiguous (ال, وال, فال). Applied to whole words, also after a clitic prefix (والعالوة).
     *
     * @var array<string, string>
     */
    private const FALLBACK_WORDS = [
        'ال' => 'لا',
        'وال' => 'ولا',
        'فال' => 'فلا',
        'إال' => 'إلا',
        'خالل' => 'خلال',
        'ثالثين' => 'ثلاثين',
        'ألي' => 'لأي',
        'ألن' => 'لأن',
        'ألنه' => 'لأنه',
        'لاير' => 'ريال',
        'عالوة' => 'علاوة',
        'الئحة' => 'لائحة',
        'صالحية' => 'صلاحية',
        'صالحيات' => 'صلاحيات',
        'السالمة' => 'السلامة',
        'الخالف' => 'الخلاف',
        'إعالن' => 'إعلان',
        'الإعالن' => 'الإعلان',
        'مالحظة' => 'ملاحظة',
        'مالحظات' => 'ملاحظات',
        'عالقة' => 'علاقة',
        'العالج' => 'العلاج',
        'استالم' => 'استلام',
        'االستالم' => 'الاستلام',
        'االستقالة' => 'الاستقالة',
        'إخالء' => 'إخلاء',
        'إخالل' => 'إخلال',
        'الإخالل' => 'الإخلال',
        'االلتزام' => 'الالتزام',
        'االلتزامات' => 'الالتزامات',
        'الختبار' => 'لاختبار',
    ];

    /**
     * Clitics tried in front of a FALLBACK_WORDS entry, longest first ("والعالوة" = "وال" + "عالوة").
     *
     * @var list<string>
     */
    private const FALLBACK_PREFIXES = ['وبال', 'وال', 'فال', 'بال', 'لل', 'ال', 'وب', 'ول', 'فب', 'و', 'ف', 'ب', 'ل'];

    /**
     * Broken forms of لا/ولا/فلا that are also correct text ("تلتزم ال شركة"). Repairing them adds a negation,
     * so they are never changed on a page without a strong marker, whatever the word list says.
     *
     * @var list<string>
     */
    private const NEGATION_LOOKALIKES = ['ال', 'وال', 'فال'];

    /** A swapped candidate must be at least this many times more frequent than the extracted word. */
    private const SWAP_RATIO = 5;

    /**
     * A word that is itself in the list (العب, لطالب, خالف) is often a real word whose swap is another real
     * word, so it needs a much stronger signal, and only from a candidate that is itself in the list.
     * Broken forms that are also in the list are usually far rarer than their repair (عالقة, ألي: 20x+).
     */
    private const KNOWN_WORD_SWAP_RATIO = 20;

    /** Whole-word reversal is riskier, so it needs a much stronger signal. */
    private const REVERSE_RATIO = 100;

    private const REVERSE_MIN_FREQUENCY_FACTOR = 10;

    /** Words with more alif+lam sites than this only try single swaps and the "swap all" variant. */
    private const MAX_SITES = 6;

    /** @var list<string> */
    private const ALIF_FORMS = ['ا', 'أ', 'إ', 'آ'];

    public function __construct(
        private readonly ArabicWordList $words = new ArabicWordList,
        private readonly ?int $minFrequency = null,
    ) {}

    /**
     * Whether the text shows lam-alif ligatures extracted in reversed order. Check the text as extracted,
     * before any other repair removes the markers.
     */
    public function hasBrokenLigatures(string $text): bool
    {
        foreach (self::BROKEN_MARKERS as $marker) {
            if (preg_match($marker, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  bool|null  $pageIsBroken  result of hasBrokenLigatures() on the text as extracted; detected from $text when null
     */
    public function repair(string $text, ?bool $pageIsBroken = null): string
    {
        $pageIsBroken ??= $this->hasBrokenLigatures($text);

        // The built-in list is applied first on broken pages, so common words (ال, وال, إال) are always
        // repaired, with or without an installed word list.
        if ($pageIsBroken) {
            $text = $this->repairWithFallbackWords($text);
        }

        if (! $this->words->isAvailable()) {
            $this->warnOnce();

            return $text;
        }

        return preg_replace_callback(
            '/(?:(?=\p{L})\p{Arabic})+/u',
            fn (array $match): string => $this->repairWord($match[0], $pageIsBroken),
            $text
        ) ?? $text;
    }

    public function repairWord(string $word, bool $pageIsBroken = true): string
    {
        $minFrequency = $this->minFrequency();
        $current = $this->words->frequency($word);

        // On a page without broken ligatures, a word the list knows is correct as it is (العب, الطالب, وال),
        // and ال/وال/فال are never turned into a negation.
        if (! $pageIsBroken && ($current >= $minFrequency || in_array($word, self::NEGATION_LOOKALIKES, true))) {
            return $word;
        }

        // On a broken page, a word the list itself knows only gives way to a candidate the list itself knows
        // (والفضل must not lose to ولافضل, which only scores through "ول" + "افضل").
        $known = $current >= $minFrequency && $this->words->contains($word);
        $ratio = $known ? self::KNOWN_WORD_SWAP_RATIO : self::SWAP_RATIO;

        $best = null;
        $bestFrequency = 0;

        foreach ($this->swapCandidates($word) as $candidate) {
            $frequency = $known && ! $this->words->contains($candidate) ? 0 : $this->words->frequency($candidate);

            if ($frequency > $bestFrequency) {
                $best = $candidate;
                $bestFrequency = $frequency;
            }
        }

        if ($best !== null && $bestFrequency >= $minFrequency && $bestFrequency >= $current * $ratio) {
            return $best;
        }

        // Only words drawn with the lam-alif ligature come out reversed (لاير, هللا), so a word without "لا"
        // is never reversed: that keeps مهل, لوح and موقت from turning into لهم, حول and تقوم.
        if (mb_strlen($word) >= 3 && str_contains($word, 'لا')) {
            $reversed = implode('', array_reverse(mb_str_split($word)));
            $frequency = $this->words->frequency($reversed);

            if ($frequency >= $minFrequency * self::REVERSE_MIN_FREQUENCY_FACTOR
                && $frequency >= $current * self::REVERSE_RATIO) {
                return $reversed;
            }
        }

        return $word;
    }

    /**
     * Every variant of the word with one or more "alif-form + lam" pairs swapped to "lam + alif-form".
     *
     * @return list<string>
     */
    private function swapCandidates(string $word): array
    {
        $chars = mb_str_split($word);
        $sites = [];

        for ($i = 0, $last = count($chars) - 1; $i < $last; $i++) {
            if ($chars[$i + 1] === 'ل' && in_array($chars[$i], self::ALIF_FORMS, true)) {
                $sites[] = $i;
            }
        }

        if ($sites === []) {
            return [];
        }

        $masks = [];
        $siteCount = count($sites);

        if ($siteCount <= self::MAX_SITES) {
            for ($mask = 1; $mask < (1 << $siteCount); $mask++) {
                $masks[] = $mask;
            }
        } else {
            for ($s = 0; $s < $siteCount; $s++) {
                $masks[] = 1 << $s;
            }
            $masks[] = (1 << $siteCount) - 1;
        }

        $candidates = [];

        foreach ($masks as $mask) {
            $variant = $chars;

            foreach ($sites as $index => $position) {
                if (($mask & (1 << $index)) !== 0) {
                    $variant[$position + 1] = $chars[$position];
                    $variant[$position] = 'ل';
                }
            }

            $candidates[] = implode('', $variant);
        }

        return $candidates;
    }

    private function repairWithFallbackWords(string $text): string
    {
        return preg_replace_callback(
            '/(?:(?=\p{L})\p{Arabic})+/u',
            static function (array $match): string {
                $word = $match[0];

                if (isset(self::FALLBACK_WORDS[$word])) {
                    return self::FALLBACK_WORDS[$word];
                }

                foreach (self::FALLBACK_PREFIXES as $prefix) {
                    if (! str_starts_with($word, $prefix)) {
                        continue;
                    }

                    $rest = substr($word, strlen($prefix));

                    if (mb_strlen($rest) >= 3 && isset(self::FALLBACK_WORDS[$rest])) {
                        return $prefix.self::FALLBACK_WORDS[$rest];
                    }
                }

                return $word;
            },
            $text
        ) ?? $text;
    }

    private function warnOnce(): void
    {
        static $warned = false;

        if ($warned) {
            return;
        }

        $warned = true;

        if (function_exists('app') && app()->bound('log')) {
            app('log')->warning('Arabic word list is not installed; skipping dictionary-based ligature repair. Run `php artisan wordlist:install`.');
        }
    }

    private function minFrequency(): int
    {
        if ($this->minFrequency !== null) {
            return $this->minFrequency;
        }

        if (function_exists('app') && app()->bound('config')) {
            $configured = config('bayanuk.extraction.wordlist_min_frequency');

            if (is_numeric($configured)) {
                return (int) $configured;
            }
        }

        return 50;
    }
}
