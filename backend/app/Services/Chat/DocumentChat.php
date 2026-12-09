<?php

namespace App\Services\Chat;

use App\Enums\DocumentStatus;
use App\Exceptions\ApiException;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Document;
use App\Services\AI\AIService;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Analysis\QuoteVerifier;
use App\Services\Extraction\PiiMasker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * "Ask your document" (Technical Plan section 6.3). Answers come from the document only, and an answer
 * without a quote that exists in the text sent to the model is not shown.
 *
 * @phpstan-import-type FoundChunk from ChunkSearch
 *
 * @phpstan-type Citation array{page: int, chunk_id: string, quote: string}
 * @phpstan-type Answer array{content: string, citations: list<Citation>, answer_found: bool}
 */
class DocumentChat
{
    private const MAX_QUOTE = 500;

    private const MAX_CITATIONS = 3;

    public function __construct(
        private readonly AIService $ai,
        private readonly ChunkSearch $search,
        private readonly QuoteVerifier $quotes,
        private readonly PiiMasker $masker,
    ) {}

    public function remaining(Document $document): int
    {
        return max(0, $this->limit($document) - (int) $document->chatSessions()->value('question_count'));
    }

    public function ask(Document $document, string $question): ChatMessage
    {
        if ($document->status !== DocumentStatus::READY || ! $this->search->isReady($document)) {
            throw new ApiException('chat_unavailable', 409);
        }

        $question = $this->masker->mask($question);
        $session = $this->reserveQuestion($document);

        try {
            return $this->reply($document, $session, $question);
        } catch (Throwable $e) {
            // A question without an answer is not counted.
            ChatSession::query()->whereKey($session->id)->decrement('question_count');

            throw $e instanceof AiBudgetReachedException ? new ApiException('ai_budget_reached', 429) : $e;
        }
    }

    /**
     * Count the question before the AI calls, so questions sent at the same moment cannot pass the limit.
     */
    private function reserveQuestion(Document $document): ChatSession
    {
        return DB::transaction(function () use ($document): ChatSession {
            // One session per document: the lock stops two first questions from creating two.
            Document::query()->whereKey($document->id)->lockForUpdate()->first();
            $session = $document->chatSessions()->firstOrCreate([], ['question_count' => 0]);

            if ($session->question_count >= $this->limit($document)) {
                throw new ApiException('question_limit_reached', 429);
            }

            // A guest document keeps its count after sign-in, and gets the higher limit.
            $session->update(['user_id' => $document->user_id, 'question_count' => $session->question_count + 1]);

            return $session;
        });
    }

    private function reply(Document $document, ChatSession $session, string $question): ChatMessage
    {
        $embedding = $this->ai->embed($document, [$question], isQuestion: true);
        $chunks = $this->search->find($document, $question, $embedding->vectors[0]);

        $inputTokens = $embedding->tokens;
        $outputTokens = 0;
        $cost = $embedding->costUsd;
        if ($chunks === []) {
            $answer = $this->fixedAnswer('not_found', $question);
        } else {
            $result = $this->ai->answer($document, $question, $chunks);
            $inputTokens += $result->inputTokens;
            $outputTokens = $result->outputTokens;
            $cost += $result->costUsd;
            $answer = $this->validate($result->data, $chunks, $question);
        }

        return DB::transaction(function () use ($session, $question, $answer, $inputTokens, $outputTokens, $cost): ChatMessage {
            $session->messages()->create(['role' => 'user', 'content' => $question, 'citations' => []]);

            return $session->messages()->create([
                'role' => 'assistant',
                ...$answer,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'cost_usd' => $cost,
            ]);
        });
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<FoundChunk>  $chunks
     * @return Answer
     */
    private function validate(array $data, array $chunks, string $question): array
    {
        $validator = Validator::make($data, [
            'type' => ['required', Rule::in(['answer', 'not_found', 'legal'])],
            'answer' => ['present', 'nullable', 'string', 'required_if:type,answer', 'max:3000'],
            'citations' => ['present', 'list'],
            'citations.*.page' => ['required', 'integer'],
            'citations.*.quote' => ['present', 'nullable', 'string'],
        ]);
        if ($validator->fails()) {
            throw new InvalidAiOutputException('Invalid fields: '.implode(', ', $validator->errors()->keys()));
        }

        if ($data['type'] !== 'answer') {
            return $this->fixedAnswer($data['type'], $question);
        }

        $citations = [];
        foreach ($data['citations'] as $citation) {
            $quote = mb_substr(trim((string) $citation['quote']), 0, self::MAX_QUOTE);
            foreach ($chunks as $chunk) {
                if ($chunk['page'] === (int) $citation['page'] && $this->quotes->exists($quote, $chunk['content'])) {
                    $citations[] = ['page' => $chunk['page'], 'chunk_id' => $chunk['id'], 'quote' => $quote];
                    break;
                }
            }
        }

        return $citations === []
            ? $this->fixedAnswer('not_found', $question)
            : ['content' => trim((string) $data['answer']), 'citations' => array_slice($citations, 0, self::MAX_CITATIONS), 'answer_found' => true];
    }

    /**
     * Our own text, in the language of the question (MVP Definition section 8).
     *
     * @return Answer
     */
    private function fixedAnswer(string $type, string $question): array
    {
        $language = preg_match('/\p{Arabic}/u', $question) === 1 ? 'ar' : 'en';

        return ['content' => __("chat.{$type}", [], $language), 'citations' => [], 'answer_found' => false];
    }

    private function limit(Document $document): int
    {
        return (int) config($document->user_id === null ? 'bayanuk.chat.guest_max_questions' : 'bayanuk.chat.user_max_questions');
    }
}
