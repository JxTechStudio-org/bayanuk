<?php

namespace App\Enums;

/**
 * Which kind of personal data an audit_logs row is about (COMPLIANCE: SEC-04).
 */
enum AuditDataType: string
{
    // The uploaded file, opened through a signed URL.
    case DOCUMENT_FILE = 'document_file';

    // A document with everything made from it.
    case DOCUMENT = 'document';

    // The account: language, consents given through PATCH /me, the account itself.
    case ACCOUNT = 'account';

    case CONSENTS = 'consents';

    // The copy of all the user's data (GET /me/export).
    case ACCOUNT_DATA = 'account_data';
}
