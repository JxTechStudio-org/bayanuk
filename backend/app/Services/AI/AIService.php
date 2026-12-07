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
 *
 * answer() and embed() are added with the chat and indexing steps.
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
     * Read the text of a page image when local OCR fails.
     *
     * @throws AiBudgetReachedException|AiUnavailableException|AiRequestException|InvalidAiOutputException
     */
    public function ocrFallback(string $imagePath): string;
}
