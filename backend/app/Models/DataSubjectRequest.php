<?php

namespace App\Models;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DataSubjectRequest extends Model
{
    use HasUuids;

    /** Days to answer a request (COMPLIANCE: RGT-02). */
    public const DUE_DAYS = 30;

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
        'channel' => DataSubjectRequestChannel::class,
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
            'channel' => DataSubjectRequestChannel::IN_APP,
            'verified_at' => $now,
            'received_at' => $now,
            'due_at' => $now->copy()->addDays(self::DUE_DAYS),
            'closed_at' => $now,
        ]);
    }

    /**
     * A request that came by email and still waits for an answer.
     */
    public static function findOpenEmailRequest(string $id): ?self
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return self::query()->whereKey($id)
            ->where('channel', DataSubjectRequestChannel::EMAIL)
            ->whereNull('closed_at')
            ->first();
    }
}
