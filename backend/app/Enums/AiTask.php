<?php

namespace App\Enums;

/**
 * The pipeline step or chat part an AI call was made for (usage_events.task).
 * The daily cost per task shows where the budget goes.
 */
enum AiTask: string
{
    case CLASSIFY = 'classify';
    case EXTRACT = 'extract';
    case OCR = 'ocr';
    case FINDINGS = 'findings';
    /** Document chunks, and the question in the chat. usage_events.event tells them apart. */
    case EMBED = 'embed';
    case CHAT = 'chat';
}
