<?php

namespace App\Models;

use App\Enums\DataSubjectRequestType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DataSubjectRequest extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'type',
        'channel',
        'verified_at',
        'received_at',
        'due_at',
        'closed_at',
    ];

    protected $casts = [
        'type' => DataSubjectRequestType::class,
        'verified_at' => 'datetime',
        'received_at' => 'datetime',
        'due_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    /**
     * Record a request made and answered in the app, by a signed-in user, at once.
     * COMPLIANCE: RGT-02 (due within 30 days), RGT-04 (every request is logged).
     */
    public static function recordAnswered(User $user, DataSubjectRequestType $type): self
    {
        $now = now();

        return self::create([
            'user_id' => $user->id,
            'type' => $type,
            'channel' => 'in_app',
            'verified_at' => $now,
            'received_at' => $now,
            'due_at' => $now->copy()->addDays(30),
            'closed_at' => $now,
        ]);
    }
}
