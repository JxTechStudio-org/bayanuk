<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Carbon|null $last_active_at The last visit, written at most once a day by RecordUserActivity (COMPLIANCE: RET-03).
 * @property Carbon|null $kept_documents_warned_at The last email before the deletion of kept documents, void after a later visit (COMPLIANCE: RET-03).
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'email_verified_at',
        'google_id',
        'locale',
        'terms_version',
        'terms_accepted_at',
        'ai_training_opt_in',
        'keep_documents',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'ai_training_opt_in' => 'boolean',
            'keep_documents' => 'boolean',
            'last_active_at' => 'datetime',
            'kept_documents_warned_at' => 'datetime',
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => mb_strtolower($value));
    }

    /**
     * The account with this email, whatever its letter case. Null for an empty email.
     */
    public static function findByEmail(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return $email === '' ? null : self::query()->where('email', $email)->first();
    }

    /**
     * Get the documents for the user.
     *
     * @return HasMany<Document, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Get the chat sessions for the user.
     *
     * @return HasMany<ChatSession, $this>
     */
    public function chatSessions(): HasMany
    {
        return $this->hasMany(ChatSession::class);
    }

    /**
     * Every consent the user gave, with its withdrawal date (COMPLIANCE: CON-03).
     *
     * @return HasMany<Consent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /**
     * Get the comparisons for the user.
     *
     * @return HasMany<Comparison, $this>
     */
    public function comparisons(): HasMany
    {
        return $this->hasMany(Comparison::class);
    }
}
