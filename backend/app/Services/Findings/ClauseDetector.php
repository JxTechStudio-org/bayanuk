<?php

namespace App\Services\Findings;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingSource;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Analysis\QuoteVerifier;
use App\Services\Indexing\TextChunker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The attention points rules cannot see in the extracted terms (Technical Plan section 5, step 5).
 *
 * The AI only points to a clause: its category, page and quote. The title and explanation are our own
 * texts (lang/{ar,en}/findings.php), so a finding can never call a clause illegal or unfair.
 *
 * The relevant chunks are found by words, not by embeddings: IndexChunks runs at the same time.
 *
 * @phpstan-import-type FindingRow from FindingRules
 * @phpstan-import-type Chunk from TextChunker
 */
class ClauseDetector
{
    private const MAX_CHUNKS = 8;

    private const MAX_FINDINGS = 5;

    /** A shorter quote does not show a clause. */
    private const MIN_QUOTE = 10;

    private const MAX_QUOTE = 500;

    /** Matched against QuoteVerifier::simplify(), so alef and yaa forms do not matter. */
    private const WORDS = [
        'non_compete' => '/منافس|استقطاب|\bcompet(e|ing|itor|ition)|solicit/u',
        'penalties' => '/غرام|خصم|حسم|جزاء|جزائي|تعويض|استرداد|يلتزم برد|penalt|deduct|\bfines?\b|repay|reimburs|liquidated|clawback/u',
        'one_sided_change' => '/نقل|تعديل|تغيير|تكليف|دون موافق|وفق تقدير|منفرد|discretion|transfer|relocat|reassign|amend|modif|\b(may|right to|can) change|without (the )?(employee|prior|your)/u',
    ];

    public function __construct(
        private readonly TextChunker $chunker,
        private readonly QuoteVerifier $quotes,
    ) {}

    /**
     * The categories worth an AI check: those the rules did not already find.
     *
     * @param  list<FindingRow>  $ruleFindings
     * @return list<string>
     */
    public function openCategories(array $ruleFindings): array
    {
        $found = array_map(fn (array $row): string => $row['category']->value, $ruleFindings);

        return array_values(array_diff(array_keys(self::WORDS), $found));
    }

    /**
     * @param  array<int, string>  $pages  Masked page text by page number
     * @param  list<string>  $categories
     * @return list<Chunk> In document order. Empty when no page has a related word
     */
    public function relevantChunks(array $pages, array $categories): array
    {
        $scored = [];
        foreach ($this->chunker->chunk($pages) as $chunk) {
            $text = $this->quotes->simplify($chunk['content']);
            $score = 0;
            foreach ($categories as $category) {
                $score += (int) preg_match_all(self::WORDS[$category], $text);
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'chunk' => $chunk];
            }
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $chunks = array_column(array_slice($scored, 0, self::MAX_CHUNKS), 'chunk');
        usort($chunks, fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return $chunks;
    }

    /**
     * Keep the clauses whose quote is in the chunks that were sent.
     *
     * @param  array<mixed>  $data
     * @param  list<Chunk>  $chunks
     * @param  list<string>  $categories
     * @return list<FindingRow>
     */
    public function validate(array $data, array $chunks, array $categories, string $language): array
    {
        $validator = Validator::make($data, [
            'clauses' => ['present', 'list'],
            'clauses.*.category' => ['required', 'string', Rule::in($categories)],
            'clauses.*.page' => ['required', 'integer'],
            'clauses.*.quote' => ['present', 'nullable', 'string'],
        ]);
        if ($validator->fails()) {
            throw new InvalidAiOutputException('Invalid fields: '.implode(', ', $validator->errors()->keys()));
        }

        $rows = [];
        foreach ($data['clauses'] as $clause) {
            $quote = mb_substr(trim((string) $clause['quote']), 0, self::MAX_QUOTE);
            $page = (int) $clause['page'];
            if (mb_strlen($quote) < self::MIN_QUOTE || ! $this->isSent($quote, $page, $chunks)) {
                continue;
            }

            $rows[$clause['category'].$this->quotes->simplify($quote)] = [
                'category' => FindingCategory::from($clause['category']),
                'severity' => FindingSeverity::ATTENTION,
                'source' => FindingSource::AI,
                'rule_id' => null,
                'title' => __("findings.{$clause['category']}.title", [], $language),
                'explanation' => __("findings.{$clause['category']}.explanation", [], $language),
                'page_number' => $page,
                'source_quote' => $quote,
            ];
        }

        return array_slice(array_values($rows), 0, self::MAX_FINDINGS);
    }

    /**
     * @param  list<Chunk>  $chunks
     */
    private function isSent(string $quote, int $page, array $chunks): bool
    {
        foreach ($chunks as $chunk) {
            if ($chunk['page'] === $page && $this->quotes->exists($quote, $chunk['content'])) {
                return true;
            }
        }

        return false;
    }
}
