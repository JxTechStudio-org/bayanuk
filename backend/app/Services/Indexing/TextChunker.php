<?php

namespace App\Services\Indexing;

/**
 * Splits pages into chunks of about 500 tokens with 15% overlap (Technical Plan section 5, step 6).
 * A chunk never crosses a page, so every answer can cite one page.
 *
 * @phpstan-type Chunk array{page: int, index: int, content: string, tokens: int}
 */
class TextChunker
{
    /** An estimate for Arabic and English together. The exact count is only known to the provider. */
    private const CHARS_PER_TOKEN = 3;

    private const MAX_CHARS = 500 * self::CHARS_PER_TOKEN;

    private const OVERLAP_CHARS = 75 * self::CHARS_PER_TOKEN;

    /**
     * @param  array<int, string>  $pages  Page text by page number
     * @return list<Chunk>
     */
    public function chunk(array $pages): array
    {
        $chunks = [];
        foreach ($pages as $number => $text) {
            foreach ($this->split($text) as $content) {
                $chunks[] = [
                    'page' => $number,
                    'index' => count($chunks),
                    'content' => $content,
                    'tokens' => (int) ceil(mb_strlen($content) / self::CHARS_PER_TOKEN),
                ];
            }
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function split(string $text): array
    {
        // Words with the spaces after them. Text without any space is cut every 100 characters.
        preg_match_all('/\S{1,100}\s*/u', trim($text), $matches);

        $parts = [];
        $current = [];
        $length = 0;
        foreach ($matches[0] as $word) {
            if ($length + mb_strlen($word) > self::MAX_CHARS && $current !== []) {
                $parts[] = trim(implode('', $current));
                $current = $this->overlap($current);
                $length = mb_strlen(implode('', $current));
            }
            $current[] = $word;
            $length += mb_strlen($word);
        }
        if ($current !== []) {
            $parts[] = trim(implode('', $current));
        }

        return $parts;
    }

    /**
     * The last words of a chunk, repeated at the start of the next one.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private function overlap(array $words): array
    {
        $length = 0;
        $start = count($words);
        while ($start > 0 && $length + mb_strlen($words[$start - 1]) <= self::OVERLAP_CHARS) {
            $start--;
            $length += mb_strlen($words[$start]);
        }

        return array_slice($words, $start);
    }
}
