<?php

namespace App\Services\AI;

use App\Enums\AiTask;
use App\Enums\DocumentLanguage;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\UsageEvent;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\AiUnavailableException;
use App\Services\AI\Exceptions\InvalidAiOutputException;
use App\Services\Analysis\TermCatalog;
use Illuminate\Http\Client\ConnectionException;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\RawSchema;
use Prism\Prism\ValueObjects\Embedding;
use Prism\Prism\ValueObjects\Media\Image;

/**
 * AIService on top of Prism. Provider, model and prices come from config/bayanuk.php.
 */
class PrismAIService implements AIService
{
    /** Values of usage_events.event (Database Schema section 3.13). */
    private const ANALYSIS_EVENT = 'analysis';

    private const CHAT_EVENT = 'chat_question';

    public function __construct(
        private readonly BudgetGuard $budgetGuard,
        private readonly PriceTable $prices,
        private readonly PromptRepository $prompts,
    ) {}

    public function classify(Document $document, array $pages): AIResult
    {
        return $this->structured(
            $this->prompts->get('classify'),
            $this->wrapPages($pages),
            new RawSchema('classification', [
                'type' => 'object',
                'properties' => [
                    'document_type' => ['type' => 'string', 'enum' => array_column(DocumentType::cases(), 'value')],
                    'language' => ['type' => 'string', 'enum' => array_column(DocumentLanguage::cases(), 'value')],
                ],
                'required' => ['document_type', 'language'],
            ]),
            $document,
            AiTask::CLASSIFY,
        );
    }

    public function extract(Document $document, array $pages, string $summaryLanguage): AIResult
    {
        return $this->structured(
            $this->prompts->get('extract', ['summary_language' => $summaryLanguage === 'en' ? 'English' : 'Arabic']),
            $this->wrapPages($pages),
            new RawSchema('extraction', TermCatalog::jsonSchema()),
            $document,
            AiTask::EXTRACT,
        );
    }

    public function ocrFallback(string $imagePath, ?Document $document = null): string
    {
        $result = $this->structured(
            $this->prompts->get('ocr'),
            'Read this page.',
            new RawSchema('page', [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string']],
                'required' => ['text'],
            ]),
            $document,
            AiTask::OCR,
            [Image::fromLocalPath($imagePath)],
        );

        return is_string($result->data['text'] ?? null) ? $result->data['text'] : '';
    }

    public function detectClauses(Document $document, array $chunks, array $categories): AIResult
    {
        return $this->structured(
            $this->prompts->get('clauses', ['categories' => '`'.implode('`, `', $categories).'`']),
            $this->wrapChunks($chunks),
            new RawSchema('clauses', [
                'type' => 'object',
                'properties' => ['clauses' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'category' => ['type' => 'string', 'enum' => $categories],
                        'page' => ['type' => 'integer'],
                        'quote' => ['type' => 'string'],
                    ],
                    'required' => ['category', 'page', 'quote'],
                ]]],
                'required' => ['clauses'],
            ]),
            $document,
            AiTask::FINDINGS,
        );
    }

    public function answer(Document $document, string $question, array $chunks): AIResult
    {
        return $this->structured(
            $this->prompts->get('answer'),
            $this->wrapChunks($chunks)."\n<question>\n".$this->escape($question)."\n</question>",
            new RawSchema('answer', [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['answer', 'not_found', 'legal']],
                    'answer' => ['type' => 'string'],
                    'citations' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['page' => ['type' => 'integer'], 'quote' => ['type' => 'string']],
                        'required' => ['page', 'quote'],
                    ]],
                ],
                'required' => ['type', 'answer', 'citations'],
            ]),
            $document,
            AiTask::CHAT,
            event: self::CHAT_EVENT,
        );
    }

    public function embed(Document $document, array $texts, bool $isQuestion = false): EmbeddingResult
    {
        $provider = (string) config('bayanuk.ai.embedding_provider');
        $model = (string) config('bayanuk.ai.embedding_model');
        $dimensions = (int) config('bayanuk.ai.embedding_dimensions');
        $key = (string) config('services.voyage.key');
        $event = $isQuestion ? self::CHAT_EVENT : self::ANALYSIS_EVENT;

        $response = $this->send($provider, $model, $key, fn () => Prism::embeddings()
            ->using($provider, $model, ['api_key' => $key])
            ->fromArray($texts)
            ->withProviderOptions(['inputType' => $isQuestion ? 'query' : 'document', 'outputDimension' => $dimensions])
            ->withClientOptions($this->clientOptions($event))
            ->asEmbeddings());

        $tokens = (int) $response->usage->tokens;
        $cost = $this->saveUsage($model, $tokens, 0, $document, $event, AiTask::EMBED);

        $vectors = array_values(array_map(fn (Embedding $item): array => $item->embedding, $response->embeddings));
        if (count($vectors) !== count($texts) || array_filter($vectors, fn (array $vector): bool => count($vector) !== $dimensions) !== []) {
            throw new InvalidAiOutputException('Unexpected number or size of embeddings');
        }

        return new EmbeddingResult($vectors, $tokens, $cost);
    }

    /**
     * @param  array<int, Image>  $images
     */
    private function structured(string $system, string $prompt, RawSchema $schema, ?Document $document, AiTask $task, array $images = [], string $event = self::ANALYSIS_EVENT): AIResult
    {
        $provider = (string) config('bayanuk.ai.provider');
        $model = (string) config('bayanuk.ai.model');

        $response = $this->send($provider, $model, (string) config("prism.providers.{$provider}.api_key"), fn () => Prism::structured()
            ->using($provider, $model)
            ->withSystemPrompt($system)
            ->withPrompt($prompt, $images)
            ->withSchema($schema)
            ->usingTemperature((float) config('bayanuk.ai.temperature'))
            ->withMaxTokens((int) config('bayanuk.ai.max_output_tokens'))
            ->withProviderOptions($provider === 'gemini' ? ['thinkingLevel' => config('bayanuk.ai.thinking_level')] : [])
            ->withClientOptions($this->clientOptions($event))
            ->asStructured());

        $inputTokens = $response->usage->promptTokens + (int) $response->usage->cacheReadInputTokens;
        $outputTokens = $response->usage->completionTokens;
        // Saved before the output is checked: an invalid answer costs the same.
        $cost = $this->saveUsage($model, $inputTokens, $outputTokens, $document, $event, $task);

        // A cut-off answer decodes to nothing; an empty result then fails validation and is repeated.
        $data = $response->finishReason === FinishReason::Length ? [] : ($response->structured ?? []);

        return new AIResult($data, $inputTokens, $outputTokens, $cost);
    }

    /**
     * Make one call to a provider: the budget first, then the call, with its errors as our own exceptions.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function send(string $provider, string $model, string $key, callable $call): mixed
    {
        if ($this->budgetGuard->isBudgetReached()) {
            throw new AiBudgetReachedException('Daily AI budget reached');
        }

        // Both are checked before the call, so nothing is sent that could not be paid for or counted.
        $this->prices->current($model);
        if ($key === '') {
            throw new AiRequestException("No API key is configured for {$provider}");
        }

        try {
            return $call();
        } catch (PrismRateLimitedException|PrismProviderOverloadedException|ConnectionException $e) {
            throw new AiUnavailableException(class_basename($e), previous: $e);
        } catch (PrismException $e) {
            // Prism puts the HTTP status in the exception code. Without one, the provider answered
            // but the answer is cut off or empty.
            throw match (true) {
                $e->getCode() >= 500 => new AiUnavailableException("Provider error {$e->getCode()}", previous: $e),
                $e->getCode() >= 400 => new AiRequestException("Provider error {$e->getCode()}", previous: $e),
                default => new InvalidAiOutputException('Unusable provider response', previous: $e),
            };
        }
    }

    private function saveUsage(string $model, int $inputTokens, int $outputTokens, ?Document $document, string $event, AiTask $task): float
    {
        $cost = $this->prices->cost($model, $inputTokens, $outputTokens);

        UsageEvent::create([
            'user_id' => $document?->user_id,
            'guest_token_hash' => $document?->guest_token_hash,
            'event' => $event,
            'task' => $task,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cost_usd' => $cost,
            'created_at' => now(),
        ]);

        return $cost;
    }

    /**
     * A chat question has a user waiting for it, so it gives up sooner than a queue job.
     *
     * @return array{timeout: int, connect_timeout: int}
     */
    private function clientOptions(string $event): array
    {
        $timeout = $event === self::CHAT_EVENT ? 'bayanuk.ai.chat_timeout' : 'bayanuk.ai.request_timeout';

        return ['timeout' => (int) config($timeout), 'connect_timeout' => 10];
    }

    /**
     * @param  array<int, string>  $pages
     */
    private function wrapPages(array $pages): string
    {
        return $this->wrapChunks(array_map(
            fn (int $number, string $text): array => ['page' => $number, 'content' => $text],
            array_keys($pages),
            $pages,
        ));
    }

    /**
     * Document text is passed as data inside clear delimiters (Technical Plan section 8).
     *
     * @param  list<array{page: int, content: string}>  $chunks
     */
    private function wrapChunks(array $chunks): string
    {
        $text = '';
        foreach ($chunks as $chunk) {
            $text .= "<page number=\"{$chunk['page']}\">\n".$this->escape($chunk['content'])."\n</page>\n";
        }

        return "<document>\n{$text}</document>";
    }

    /**
     * Angle brackets are replaced, so a document or question cannot close its own delimiter.
     */
    private function escape(string $text): string
    {
        return str_replace(['<', '>'], ['‹', '›'], $text);
    }
}
