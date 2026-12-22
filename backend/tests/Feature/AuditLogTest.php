<?php

use App\Console\Commands\PurgeExpiredRecords;
use App\Enums\AuditAction;
use App\Enums\AuditDataType;
use App\Enums\DeletionReason;
use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\Privacy\AccountDeletionCodes;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: SEC-04. Who viewed, changed or deleted personal data, when, and which kind. Never the data.

beforeEach(function () {
    Storage::fake('s3');
    $this->user = User::factory()->create(['email' => 'sara@example.test', 'name' => 'سارة خالد', 'terms_version' => '1.0', 'terms_accepted_at' => now()]);
    Sanctum::actingAs($this->user, ['*'], 'web');
});

function auditDocument(User $user): Document
{
    $key = 'documents/'.fake()->uuid().'.pdf';
    Storage::disk('s3')->put($key, 'pdf');

    return $user->documents()->create([
        'original_filename' => 'عقد سارة خالد.pdf', 'mime_type' => 'application/pdf', 'file_size' => 3,
        'sha256' => hash('sha256', $key), 'storage_key' => $key, 'status' => 'ready', 'expires_at' => now()->addDays(30),
    ]);
}

function onlyAuditLog(): AuditLog
{
    return AuditLog::query()->sole();
}

it('logs opening a document file', function () {
    $document = auditDocument($this->user);

    $this->getJson("/api/v1/documents/{$document->id}/file")->assertOk();

    $log = onlyAuditLog();
    expect($log->user_id)->toBe($this->user->id)
        ->and($log->action)->toBe(AuditAction::VIEW)
        ->and($log->data_type)->toBe(AuditDataType::DOCUMENT_FILE)
        ->and($log->subject_id)->toBe($document->id)
        ->and($log->created_at)->not->toBeNull();
});

it('logs a guest opening a file without a user id', function () {
    $this->app['auth']->forgetGuards();
    $token = $this->postJson('/api/v1/guest-token')->json('token');
    $key = 'documents/guest.pdf';
    Storage::disk('s3')->put($key, 'pdf');
    $document = Document::create([
        'guest_token_hash' => hash('sha256', $token), 'original_filename' => 'a.pdf', 'mime_type' => 'application/pdf',
        'file_size' => 3, 'sha256' => hash('sha256', 'g'), 'storage_key' => $key, 'status' => 'ready', 'expires_at' => now()->addDay(),
    ]);

    $this->getJson("/api/v1/documents/{$document->id}/file", ['X-Guest-Token' => $token])->assertOk();

    expect(onlyAuditLog()->user_id)->toBeNull()
        ->and(onlyAuditLog()->actor)->toBe('guest');
});

it('logs the data export', function () {
    $this->getJson('/api/v1/me/export')->assertOk();

    expect(onlyAuditLog()->action)->toBe(AuditAction::EXPORT)
        ->and(onlyAuditLog()->data_type)->toBe(AuditDataType::ACCOUNT_DATA);
});

it('logs an account change', function () {
    $this->patchJson('/api/v1/me', ['locale' => 'en'])->assertOk();

    expect(onlyAuditLog()->action)->toBe(AuditAction::UPDATE)
        ->and(onlyAuditLog()->data_type)->toBe(AuditDataType::ACCOUNT);
});

it('logs a consent change', function () {
    $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();

    expect(onlyAuditLog()->action)->toBe(AuditAction::UPDATE)
        ->and(onlyAuditLog()->data_type)->toBe(AuditDataType::CONSENTS);
});

it('logs a document deletion', function () {
    $document = auditDocument($this->user);

    $this->deleteJson("/api/v1/documents/{$document->id}")->assertNoContent();

    expect(onlyAuditLog()->action)->toBe(AuditAction::DELETE)
        ->and(onlyAuditLog()->data_type)->toBe(AuditDataType::DOCUMENT)
        ->and(onlyAuditLog()->subject_id)->toBe($document->id);
});

it('logs an account deletion and keeps the entry after the account is gone', function () {
    $code = app(AccountDeletionCodes::class)->issue($this->user);

    $this->deleteJson('/api/v1/me', ['code' => $code])->assertNoContent();

    expect(onlyAuditLog()->action)->toBe(AuditAction::DELETE)
        ->and(onlyAuditLog()->data_type)->toBe(AuditDataType::ACCOUNT)
        ->and(onlyAuditLog()->user_id)->toBe($this->user->id);
});

it('stores no personal content', function () {
    $document = auditDocument($this->user);
    $this->getJson("/api/v1/documents/{$document->id}/file")->assertOk();
    $this->patchJson('/api/v1/me', ['locale' => 'en'])->assertOk();

    $rows = json_encode(DB::table('audit_logs')->get(), JSON_UNESCAPED_UNICODE);

    expect($rows)->not->toContain('sara@example.test')
        ->and($rows)->not->toContain('سارة')
        ->and($rows)->not->toContain('عقد');
});

it('does not log a refused request', function () {
    $other = User::factory()->create(['terms_version' => '1.0', 'terms_accepted_at' => now()]);
    $document = auditDocument($other);

    $this->getJson("/api/v1/documents/{$document->id}/file")->assertNotFound();

    expect(AuditLog::query()->count())->toBe(0);
});

it('answers document_not_found for a rejected document whose content was erased, and logs nothing', function () {
    // COMPLIANCE: DATA-05. The file is gone, so no signed URL and no view entry.
    $document = auditDocument($this->user);
    $document->update(['status' => DocumentStatus::REJECTED, 'status_detail' => 'not_employment_document']);
    expect(app(DocumentEraser::class)->eraseContent($document, DeletionReason::DOCUMENT_REJECTED))->toBeTrue();

    $this->getJson("/api/v1/documents/{$document->id}/file")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'document_not_found')
        ->assertJsonMissingPath('url');

    expect(AuditLog::query()->count())->toBe(0);
});

it('answers document_not_found when the stored file is missing, and logs nothing', function () {
    $document = auditDocument($this->user);
    Storage::disk('s3')->delete($document->storage_key);

    $this->getJson("/api/v1/documents/{$document->id}/file")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'document_not_found');

    expect(AuditLog::query()->count())->toBe(0);
});

it('refuses to change an entry once written', function () {
    $this->getJson('/api/v1/me/export')->assertOk();

    expect(fn () => DB::table('audit_logs')->update(['action' => 'view']))->toThrow(QueryException::class);
});

it('deletes entries after the audit retention period', function () {
    config(['bayanuk.retention.audit_log_days' => 365]);
    $this->getJson('/api/v1/me/export')->assertOk();
    $this->travel(366)->days();
    $this->getJson('/api/v1/me/export')->assertOk();

    $this->artisan(PurgeExpiredRecords::class)->assertSuccessful();

    expect(AuditLog::query()->count())->toBe(1);
});
