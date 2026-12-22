<?php

namespace App\Enums;

/**
 * What a deletion_logs row says was deleted: the category, never the content (COMPLIANCE: RET-05).
 */
enum DeletedDataCategory: string
{
    // One document: its file, pages, chunks, analyses, findings, chat and feedback.
    case DOCUMENT = 'document';

    // The file and everything read from a document, while its status row stays (DATA-05).
    case DOCUMENT_CONTENT = 'document_content';

    // The users row, with its consents, sessions and deletion code.
    case ACCOUNT = 'account';

    case USAGE_EVENTS = 'usage_events';
    case LOGIN_TOKENS = 'login_tokens';
    case ACCOUNT_DELETION_CODES = 'account_deletion_codes';
    case DELETION_LOGS = 'deletion_logs';
    case DATA_SUBJECT_REQUESTS = 'data_subject_requests';
    case AUDIT_LOGS = 'audit_logs';
}
