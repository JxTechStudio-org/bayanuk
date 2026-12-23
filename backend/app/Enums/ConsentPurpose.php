<?php

namespace App\Enums;

/**
 * Optional uses of a user's data that rest on consent (COMPLIANCE: CON-01, CON-02).
 * Each purpose is given and withdrawn on its own, and none is ticked by default.
 */
enum ConsentPurpose: string
{
    // The user's documents may be used to improve the AI. Not used in the MVP.
    // COMPLIANCE: AI-10. Nothing trains on user data today. Any future training code must read
    // users.ai_training_opt_in (kept in step by ConsentRecorder) and skip everyone without it.
    case AI_TRAINING = 'ai_training';

    // The user's documents are kept until the user deletes them, or until a year without a visit.
    // COMPLIANCE: RET-03, applied by DocumentRetention.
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
