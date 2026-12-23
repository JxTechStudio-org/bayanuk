<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\AuditDataType;
use Illuminate\Database\Eloquent\Model;

/**
 * Who viewed, changed or deleted personal data, when, and which kind (COMPLIANCE: SEC-04).
 * Never the data itself. The database refuses any update of a row.
 */
class AuditLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'actor',
        'action',
        'data_type',
        'subject_id',
    ];

    protected $casts = [
        'action' => AuditAction::class,
        'data_type' => AuditDataType::class,
    ];
}
