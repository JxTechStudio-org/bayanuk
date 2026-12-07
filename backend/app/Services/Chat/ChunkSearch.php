<?php

namespace App\Services\Chat;

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\Analysis\QuoteVerifier;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the parts of one document that fit a question (Technical Plan section 6.3): the closest chunks by
 * meaning, plus chunks that share its numbers and words.
 *
 * A document has at most a few hundred chunks, so all of them are compared. The HNSW index searches all
 * documents first and filters after, which could leave out chunks of this one.
 *
 * @phpstan-type FoundChunk array{id: string, page: int, content: string}
 */
class ChunkSearch
{
    private const CLOSEST = 6;

    private const BY_WORDS = 2;

    private const MIN_WORD = 4;

    public function __construct(private readonly QuoteVerifier $quotes) {}

    public function isReady(Document $document): bool
    {
        return $this->chunks($document)->exists();
    }

    /**
     * @param  array<int, int|float>  $vector  The embedding of the question
     * @return list<FoundChunk> In document order. Empty when nothing is similar enough
     */
    public function find(Document $document, string $question, array $vector): array
    {
        $chunks = $this->chunks($document)
            ->select(['id', 'page_number', 'chunk_index', 'content'])
            ->selectRaw('1 - (embedding <=> ?::vector) as similarity', [json_encode($vector)])
            ->get()
            ->sortByDesc(fn (DocumentChunk $chunk): float => (float) $chunk->getAttribute('similarity'))
            ->values();

        $best = $chunks->first();
        if ($best === null || (float) $best->getAttribute('similarity') < (float) config('bayanuk.chat.min_similarity')) {
            return [];
        }

        $words = $this->words($question);
        $byWords = $chunks->slice(self::CLOSEST)
            ->map(fn (DocumentChunk $chunk): array => ['chunk' => $chunk, 'score' => $this->score($chunk->content, $words)])
            ->where('score', '>', 0)
            ->sortByDesc('score')
            ->take(self::BY_WORDS)
            ->pluck('chunk');

        return array_values($chunks->take(self::CLOSEST)->concat($byWords)
            ->sortBy('chunk_index')
            ->map(fn (DocumentChunk $chunk): array => [
                'id' => $chunk->id, 'page' => $chunk->page_number, 'content' => $chunk->content,
            ])
            ->all());
    }

    /**
     * Only chunks of the model that embeds the question can be compared with it.
     *
     * @return Builder<DocumentChunk>
     */
    private function chunks(Document $document): Builder
    {
        return DocumentChunk::query()
            ->where('document_id', $document->id)
            ->where('embedding_model', (string) config('bayanuk.ai.embedding_model'));
    }

    /**
     * Numbers, and words long enough to mean something. The Arabic "ال" is dropped, so "الإشعار" finds "إشعار".
     *
     * @return list<string>
     */
    private function words(string $question): array
    {
        $words = [];
        foreach (explode(' ', $this->quotes->simplify($question)) as $word) {
            $word = (string) preg_replace('/^ال(?=.{3})/u', '', $word);
            if (preg_match('/^\d/', $word) === 1 || mb_strlen($word) >= self::MIN_WORD) {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * @param  list<string>  $words
     */
    private function score(string $content, array $words): int
    {
        $text = $this->quotes->simplify($content);

        return count(array_filter($words, fn (string $word): bool => preg_match('/^\d/', $word) === 1
            ? preg_match('/(?<!\d)'.preg_quote($word, '/').'(?!\d)/u', $text) === 1
            : str_contains($text, $word)));
    }
}
