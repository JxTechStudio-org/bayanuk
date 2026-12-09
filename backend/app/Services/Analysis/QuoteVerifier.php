<?php

namespace App\Services\Analysis;

use App\Services\Extraction\TextNormalizer;

/**
 * Checks that a quote really appears in the text of its page (Technical Plan section 6.2).
 *
 * Differences that do not change the words are ignored: spaces and line breaks, punctuation,
 * letter case, Arabic diacritics, tatweel, alef and yaa forms, and Arabic numerals.
 */
class QuoteVerifier
{
    private const MIN_LENGTH = 2;

    public function __construct(private readonly TextNormalizer $normalizer = new TextNormalizer) {}

    public function exists(string $quote, string $pageText): bool
    {
        $quote = $this->simplify($quote);
        if (mb_strlen($quote) < self::MIN_LENGTH) {
            return false;
        }

        // A number is matched whole: "800" is not in "8000", and "30" is not in "30.5".
        $pattern = '/(?<!\d)(?<!\d[.,])'.preg_quote($quote, '/').'(?![.,]?\d)/u';

        return preg_match($pattern, $this->simplify($pageText)) === 1;
    }

    /**
     * The text without the differences listed above.
     */
    public function simplify(string $text): string
    {
        $text = $this->normalizer->stripInvisibleFormatting($text);
        $text = $this->normalizer->normalizeNumerals($text);
        $text = str_replace(['٬', '٫'], [',', '.'], $text);
        $text = mb_strtolower($text);

        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        $text = str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى'], ['ا', 'ا', 'ا', 'ا', 'ي'], $text);

        // Punctuation becomes a space, except a dot or comma inside a number.
        $text = (string) preg_replace('/(?<=\d)[.,](?=\d)(*SKIP)(*FAIL)|[\p{P}\p{S}\p{Z}\s]+?/u', ' ', $text);

        return trim((string) preg_replace('/ +/', ' ', $text));
    }
}
