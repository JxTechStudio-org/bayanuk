<?php

use App\Console\Commands\PurgeExpiredRecords;
use App\Enums\DataSubjectRequestType;
use App\Enums\DeletedDataCategory;
use App\Enums\DeletionMethod;
use App\Enums\DeletionReason;
use App\Models\Analysis;
use App\Models\AnalysisFeedback;
use App\Models\DataSubjectRequest;
use App\Models\DeletionLog;
use App\Models\Document;
use App\Models\LoginToken;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\Privacy\AccountDeletionCodes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: RET-01 (a period for each category), RET-02 (deleted by a scheduled job),
// RET-04 (every copy), RET-05 (each deletion logged without content).

function retentionLoginToken(array $attributes = []): LoginToken
{
    return LoginToken::create([
        'email' => 'sara@example.test',
        'token_hash' => hash('sha256', (string) random_int(1, PHP_INT_MAX)),
        'expires_at' => now()->addMinutes(15),
        ...$attributes,
    ]);
}

function retentionUsageEvent(array $attributes = []): UsageEvent
{
    return UsageEvent::create(['event' => 'upload', 'cost_usd' => 0, 'created_at' => now(), ...$attributes]);
}

function retentionDocument(User $user): Document
{
    return $user->documents()->create([
        'original_filename' => 'عقد عمل.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 1024,
        'sha256' => hash('sha256', (string) random_int(1, PHP_INT_MAX)),
        'storage_key' => 'documents/'.fake()->uuid().'.pdf',
        'status' => 'ready',
        'expires_at' => now()->addDays(30),
    ]);
}

it('deletes sign-in links one day after they expire, and logs it', function () {
    $old = retentionLoginToken(['expires_at' => now()->subDays(1)->subMinute()]);
    $recent = retentionLoginToken(['expires_at' => now()->subHours(23)]);
    $active = retentionLoginToken();

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(LoginToken::find($old->id))->toBeNull()
        ->and(LoginToken::find($recent->id))->not->toBeNull()
        ->and(LoginToken::find($active->id))->not->toBeNull();

    $log = DeletionLog::query()->where('data_category', DeletedDataCategory::LOGIN_TOKENS)->sole();
    expect($log->reason)->toBe(DeletionReason::RETENTION_EXPIRED)
        ->and($log->method)->toBe(DeletionMethod::HARD_DELETE)
        ->and($log->record_count)->toBe(1)
        ->and($log->document_id)->toBeNull();
});

it('deletes usage events after one year', function () {
    $old = retentionUsageEvent(['created_at' => now()->subDays(366)]);
    $recent = retentionUsageEvent(['created_at' => now()->subDays(364)]);

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(UsageEvent::find($old->id))->toBeNull()
        ->and(UsageEvent::find($recent->id))->not->toBeNull()
        ->and(DeletionLog::query()->where('data_category', DeletedDataCategory::USAGE_EVENTS)->sole()->record_count)->toBe(1);
});

it('deletes deletion logs and rights requests after five years', function () {
    $oldLog = DeletionLog::create([
        'data_category' => DeletedDataCategory::DOCUMENT, 'reason' => DeletionReason::USER_REQUEST,
        'method' => DeletionMethod::HARD_DELETE, 'document_id' => fake()->uuid(), 'file_deleted' => true,
        'record_count' => 1, 'deleted_at' => now()->subYears(5)->subDay(),
    ]);
    $recentLog = DeletionLog::create([
        'data_category' => DeletedDataCategory::DOCUMENT, 'reason' => DeletionReason::USER_REQUEST,
        'method' => DeletionMethod::HARD_DELETE, 'document_id' => fake()->uuid(), 'file_deleted' => true,
        'record_count' => 1, 'deleted_at' => now()->subYears(4),
    ]);
    $request = fn ($receivedAt) => DataSubjectRequest::create([
        'user_id' => fake()->uuid(), 'type' => DataSubjectRequestType::EXPORT, 'channel' => 'in_app',
        'received_at' => $receivedAt, 'due_at' => $receivedAt->copy()->addDays(30),
    ]);
    $oldRequest = $request(now()->subYears(5)->subDay());
    $recentRequest = $request(now()->subYears(4));

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(DeletionLog::find($oldLog->id))->toBeNull()
        ->and(DeletionLog::find($recentLog->id))->not->toBeNull()
        ->and(DataSubjectRequest::find($oldRequest->id))->toBeNull()
        ->and(DataSubjectRequest::find($recentRequest->id))->not->toBeNull()
        ->and(DeletionLog::query()->where('data_category', DeletedDataCategory::DELETION_LOGS)->sole()->record_count)->toBe(1)
        ->and(DeletionLog::query()->where('data_category', DeletedDataCategory::DATA_SUBJECT_REQUESTS)->sole()->record_count)->toBe(1);
});

it('reads every period from the config', function () {
    config([
        'bayanuk.retention.login_token_days' => 3,
        'bayanuk.retention.usage_event_days' => 10,
    ]);
    $token = retentionLoginToken(['expires_at' => now()->subDays(2)]);
    $event = retentionUsageEvent(['created_at' => now()->subDays(11)]);

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(LoginToken::find($token->id))->not->toBeNull()
        ->and(UsageEvent::find($event->id))->toBeNull();
});

it('writes no deletion log when nothing expired', function () {
    retentionLoginToken();

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(DeletionLog::query()->count())->toBe(0);
});

it('runs the records purge every day', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'records:purge-expired'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 3 * * *');
});

describe('account deletion', function () {
    beforeEach(function () {
        Storage::fake('s3');
        $this->user = User::factory()->create(['terms_version' => '1.0', 'terms_accepted_at' => now()]);
        Sanctum::actingAs($this->user, ['*'], 'web');
    });

    $deleteAccount = function () {
        $code = app(AccountDeletionCodes::class)->issue($this->user);

        return $this->deleteJson('/api/v1/me', ['code' => $code]);
    };

    it('unlinks the usage events from the deleted account and logs it', function () use ($deleteAccount) {
        $mine = retentionUsageEvent(['user_id' => $this->user->id]);
        $other = retentionUsageEvent(['user_id' => fake()->uuid()]);

        $deleteAccount->call($this)->assertNoContent();

        expect(UsageEvent::find($mine->id)->user_id)->toBeNull()
            ->and(UsageEvent::find($other->id)->user_id)->not->toBeNull();

        $log = DeletionLog::query()->where('data_category', DeletedDataCategory::USAGE_EVENTS)->sole();
        expect($log->method)->toBe(DeletionMethod::UNLINK)
            ->and($log->reason)->toBe(DeletionReason::ACCOUNT_DELETED)
            ->and($log->record_count)->toBe(1);
    });

    it('deletes the feedback on the account documents', function () use ($deleteAccount) {
        $analysis = Analysis::factory()->create(['document_id' => retentionDocument($this->user)->id]);
        $feedback = AnalysisFeedback::create(['analysis_id' => $analysis->id, 'rating' => -1, 'comment' => 'الراتب غير صحيح']);

        $deleteAccount->call($this)->assertNoContent();

        expect(AnalysisFeedback::find($feedback->id))->toBeNull();
    });

    it('logs the deletion of the account itself, without personal data', function () use ($deleteAccount) {
        $deleteAccount->call($this)->assertNoContent();

        $log = DeletionLog::query()->where('data_category', DeletedDataCategory::ACCOUNT)->sole();
        expect($log->reason)->toBe(DeletionReason::USER_REQUEST)
            ->and($log->method)->toBe(DeletionMethod::HARD_DELETE)
            ->and($log->document_id)->toBeNull()
            ->and($log->file_deleted)->toBeNull();

        $row = json_encode(DB::table('deletion_logs')->get());
        expect($row)->not->toContain($this->user->email)
            ->and($row)->not->toContain($this->user->id);
    });
});
