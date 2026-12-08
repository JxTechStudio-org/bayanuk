<?php

namespace App\Services\AI;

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
use Prism\Prism\ValueObjects\Media\Image;

/**
 * AIService on top of Prism. Provider, model and prices come from config/bayanuk.php.
 */
class PrismAIService implements AIService
{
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
        );
    }

    public function extract(Document $document, array $pages, string $summaryLanguage): AIResult
    {
        return $this->structured(
            $this->prompts->get('extract', ['summary_language' => $summaryLanguage === 'en' ? 'English' : 'Arabic']),
            $this->wrapPages($pages),
            new RawSchema('extraction', TermCatalog::jsonSchema()),
            $document,
        );
    }

    public function ocrFallback(string $imagePath): string
    {
        $result = $this->structured(
            $this->prompts->get('ocr'),
            'Read this page.',
            new RawSchema('page', [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string']],
                'required' => ['text'],
            ]),
            null,
            [Image::fromLocalPath($imagePath)],
        );

        return is_string($result->data['text'] ?? null) ? $result->data['text'] : '';
    }

    /**
     * @param  array<int, Image>  $images
     */
    private function structured(string $system, string $prompt, RawSchema $schema, ?Document $document, array $images = []): AIResult
    {
        $provider = (string) config('bayanuk.ai.provider');
        $model = (string) config('bayanuk.ai.model');

        if ($this->budgetGuard->isBudgetReached()) {
            throw new AiBudgetReachedException('Daily AI budget reached');
        }

        // Both are checked before the call, so nothing is sent that could not be paid for or counted.
        $this->prices->current($model);
        if ((string) config("prism.providers.{$provider}.api_key") === '') {
            throw new AiRequestException("No API key is configured for {$provider}");
        }

        try {
            $response = Prism::structured()
                ->using($provider, $model)
                ->withSystemPrompt($system)
                ->withPrompt($prompt, $images)
                ->withSchema($schema)
                ->usingTemperature((float) config('bayanuk.ai.temperature'))
                ->withMaxTokens((int) config('bayanuk.ai.max_output_tokens'))
                ->withProviderOptions($provider === 'gemini' ? ['thinkingLevel' => config('bayanuk.ai.thinking_level')] : [])
                ->withClientOptions(['timeout' => (int) config('bayanuk.ai.request_timeout'), 'connect_timeout' => 10])
                ->asStructured();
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

        $inputTokens = $response->usage->promptTokens + (int) $response->usage->cacheReadInputTokens;
        $outputTokens = $response->usage->completionTokens;
        $cost = $this->prices->cost($model, $inputTokens, $outputTokens);

        // Saved before the output is checked: an invalid answer costs the same.
        UsageEvent::create([
            'user_id' => $document?->user_id,
            'guest_token_hash' => $document?->guest_token_hash,
            'event' => 'analysis',
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cost_usd' => $cost,
            'created_at' => now(),
        ]);

        // A cut-off answer decodes to nothing; an empty result then fails validation and is repeated.
        $data = $response->finishReason === FinishReason::Length ? [] : ($response->structured ?? []);

        return new AIResult($data, $inputTokens, $outputTokens, $cost);
    }

    /**
     * Document text is passed as data inside clear delimiters (Technical Plan section 8).
     * Angle brackets in the text are replaced, so a document cannot close its own delimiter.
     *
     * @param  array<int, string>  $pages
     */
    private function wrapPages(array $pages): string
    {
        $text = '';
        foreach ($pages as $number => $page) {
            $text .= "<page number=\"{$number}\">\n".str_replace(['<', '>'], ['‹', '›'], $page)."\n</page>\n";
        }

        return "<document>\n{$text}</document>";
    }
}
