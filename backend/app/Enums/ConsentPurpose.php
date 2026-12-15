<?php

namespace App\Enums;

/**
 * Optional uses of a user's data that rest on consent (COMPLIANCE: CON-01, CON-02).
 * Each purpose is given and withdrawn on its own, and none is ticked by default.
 */
enum ConsentPurpose: string
{
    // The user's documents may be used to improve the AI. Not used in the MVP.
    case AI_TRAINING = 'ai_training';

    // The user's documents are kept past the usual 30 days.
    case KEEP_DOCUMENTS = 'keep_documents';

    /**
     * The users column that mirrors the current state of this consent.
     */
    public function userColumn(): string
    {
        return match ($this) {
            self::AI_TRAINING => 'ai_training_opt_in',
            self::KEEP_DOCUMENTS => 'keep_documents',
        };
    }
}
