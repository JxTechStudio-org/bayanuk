<?php

namespace App\Services\Privacy;

use App\Enums\AuditAction;
use App\Enums\AuditDataType;
use App\Models\AuditLog;
use App\Models\User;

/**
 * Records who viewed, changed or deleted personal data, when, and which kind. Never the data
 * itself: only the user id (null for a guest) and the id of the document or account.
 * COMPLIANCE: SEC-04.
 */
class AuditLogger
{
    public function record(?User $user, AuditAction $action, AuditDataType $dataType, ?string $subjectId = null): void
    {
        AuditLog::create([
            'user_id' => $user?->id,
            'actor' => $user === null ? 'guest' : 'user',
            'action' => $action,
            'data_type' => $dataType,
            'subject_id' => $subjectId,
        ]);
    }
}
