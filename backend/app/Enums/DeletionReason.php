<?php

namespace App\Enums;

enum DeletionReason: string
{
    case USER_REQUEST = 'user_request';
    case RETENTION_EXPIRED = 'retention_expired';
    case ACCOUNT_DELETED = 'account_deleted';

    // Not a job offer or an employment contract: not kept (COMPLIANCE: DATA-05).
    case DOCUMENT_REJECTED = 'document_rejected';

    // Kept with the keep_documents consent, by a user who did not open the account for a year
    // (COMPLIANCE: RET-03).
    case ACCOUNT_INACTIVE = 'account_inactive';
}
