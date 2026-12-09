<?php

namespace App\Models;

use App\Enums\AiTask;
use Illuminate\Database\Eloquent\Model;

class UsageEvent extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'guest_token_hash',
        'ip_hash',
        'event',
        'task',
        'input_tokens',
        'output_tokens',
        'cost_usd',
        'created_at',
    ];

    protected $casts = [
        'task' => AiTask::class,
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cost_usd' => 'decimal:5',
    ];
}
