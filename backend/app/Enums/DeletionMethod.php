<?php

namespace App\Enums;

/**
 * How data was deleted (COMPLIANCE: RET-05).
 */
enum DeletionMethod: string
{
    // The rows (and the file, for a document) are removed.
    case HARD_DELETE = 'hard_delete';

    // The rows stay, without what links them to the person (user_id set to null).
    case UNLINK = 'unlink';
}
