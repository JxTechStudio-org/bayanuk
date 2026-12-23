<?php

namespace App\Models;

use App\Enums\DeletedDataCategory;
use App\Enums\DeletionMethod;
use App\Enums\DeletionReason;
use Illuminate\Database\Eloquent\Model;

/**
 * One deletion: what (the category, never the content), when, how and why (COMPLIANCE: RET-05).
 * document_id is set for a document only. record_count is the number of rows a purge removed.
 */
class DeletionLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'data_category',
        'document_id',
        'reason',
        'method',
        'file_deleted',
        'record_count',
        'deleted_at',
    ];

    protected $casts = [
        'data_category' => DeletedDataCategory::class,
        'reason' => DeletionReason::class,
        'method' => DeletionMethod::class,
        'file_deleted' => 'boolean',
        'record_count' => 'integer',
        'deleted_at' => 'datetime',
    ];
}
