<?php

namespace App\Services\AI;

use App\Models\Document;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\AiUnavailableException;
use App\Services\AI\Exceptions\InvalidAiOutputException;

/**
 * Every AI call goes through this interface (Technical Plan section 6.1).
 * No code outside Services/AI knows which provider is used.
 *
 * Each call checks the daily AI budget first and saves its cost in usage_events.
 */
interface AIService
{
    /**
     * Find the document type and language from the first pages.
     *
     * @param  array<int, string>  $pages  Masked page text by page number
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function classify(Document $document, array $pages): AIResult;

    /**
     * Extract the key terms and write the summary from the full text.
     *
     * @param  array<int, string>  $pages  Masked page text by page number
     * @param  'ar'|'en'  $summaryLanguage
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function extract(Document $document, array $pages, string $summaryLanguage): AIResult;

    /**
     * Find clauses of the given categories in parts of the document.
     *
     * @param  list<array{page: int, content: string}>  $chunks  Masked text
     * @param  list<string>  $categories
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function detectClauses(Document $document, array $chunks, array $categories): AIResult;

    /**
     * Answer a question from parts of the document.
     *
     * @param  list<array{page: int, content: string}>  $chunks  Masked text
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function answer(Document $document, string $question, array $chunks): AIResult;

    /**
     * Turn texts into vectors for the search. A chat question is embedded as a query.
     *
     * @param  non-empty-list<string>  $texts  Masked text
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function embed(Document $document, array $texts, bool $isQuestion = false): EmbeddingResult;

    /**
     * Read the text of a page image when local OCR fails. The cost is saved for the document, when given.
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function ocrFallback(string $imagePath, ?Document $document = null): string;
}
