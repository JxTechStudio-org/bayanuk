<?php

use App\Models\Analysis;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Consent;
use App\Models\DataSubjectRequest;
use App\Models\Document;
use App\Models\DocumentPage;
use App\Models\ExtractedTerm;
use App\Models\Finding;
use App\Models\User;
use App\Services\Privacy\AccountDeletionCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function privacyUser(array $attributes = []): User
{
    $user = User::factory()->create(['terms_version' => '1.0', 'terms_accepted_at' => now(), ...$attributes]);
    Sanctum::actingAs($user, ['*'], 'web');

    return $user;
}

// COMPLIANCE: CON-02, CON-03, CON-05

it('lists each consent purpose, none given by default', function () {
    privacyUser();

    $this->getJson('/api/v1/me/consents')
        ->assertOk()
        ->assertExactJson(['consents' => [
            ['purpose' => 'ai_training', 'granted' => false, 'text_version' => null, 'granted_at' => null, 'withdrawn_at' => null],
            ['purpose' => 'keep_documents', 'granted' => false, 'text_version' => null, 'granted_at' => null, 'withdrawn_at' => null],
        ]]);
});

it('records a consent with its text version, and withdraws it with the same call', function () {
    config(['bayanuk.consent_text_version' => '2.1']);
    $user = privacyUser();

    $this->putJson('/api/v1/me/consents/ai_training', ['granted' => true])
        ->assertOk()
        ->assertJsonPath('purpose', 'ai_training')
        ->assertJsonPath('granted', true)
        ->assertJsonPath('text_version', '2.1')
        ->assertJsonPath('withdrawn_at', null);

    expect($user->fresh()->ai_training_opt_in)->toBeTrue()
        ->and(Consent::query()->where('user_id', $user->id)->sole()->ip_hash)->toHaveLength(64);

    $this->putJson('/api/v1/me/consents/ai_training', ['granted' => false])
        ->assertOk()
        ->assertJsonPath('granted', false);

    expect($user->fresh()->ai_training_opt_in)->toBeFalse()
        ->and(Consent::query()->where('user_id', $user->id)->sole()->withdrawn_at)->not->toBeNull()
        ->and(DataSubjectRequest::query()->where('user_id', $user->id)->sole()->type->value)->toBe('withdraw_consent');
});

it('keeps one row for a consent given twice, and a new row after a withdrawal', function () {
    $user = privacyUser();

    $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();
    $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();
    $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => false])->assertOk();
    $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();

    expect(Consent::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(Consent::query()->where('user_id', $user->id)->whereNull('withdrawn_at')->count())->toBe(1);
});

it('records keep_documents from PATCH /me as a consent', function () {
    $user = privacyUser();

    $this->patchJson('/api/v1/me', ['keep_documents' => true])
        ->assertOk()
        ->assertJsonPath('keep_documents', true);

    expect(Consent::query()->where('user_id', $user->id)->sole()->purpose->value)->toBe('keep_documents');
});

it('refuses an unknown purpose, a missing value and a guest', function () {
    $this->putJson('/api/v1/me/consents/ai_training', ['granted' => true])->assertStatus(401);

    privacyUser();

    $this->putJson('/api/v1/me/consents/marketing', ['granted' => true])->assertNotFound();
    $this->putJson('/api/v1/me/consents/ai_training', [])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_error');
});

// COMPLIANCE: RGT-01, RGT-04

it('exports the user data as a JSON file and logs the request', function () {
    $user = privacyUser(['name' => 'سارة', 'email' => 'sara@example.com']);
    $user->forceFill(['kept_documents_warned_at' => '2026-12-01 06:00:00'])->save();
    $other = User::factory()->create(['terms_version' => '1.0', 'terms_accepted_at' => now()]);

    $document = Document::factory()->create(['user_id' => $user->id, 'original_filename' => 'عقد عمل.pdf']);
    Document::factory()->create(['user_id' => $other->id, 'original_filename' => 'other.pdf']);
    DocumentPage::factory()->create(['document_id' => $document->id, 'page_number' => 1, 'text' => 'الطرف الأول: شركة الأمل']);
    $analysis = Analysis::factory()->create(['document_id' => $document->id, 'summary' => 'ملخص العقد']);
    ExtractedTerm::factory()->create(['analysis_id' => $analysis->id, 'key' => 'employer_name', 'value_text' => 'شركة الأمل']);
    Finding::factory()->create(['analysis_id' => $analysis->id]);
    $session = ChatSession::factory()->create(['document_id' => $document->id, 'user_id' => $user->id]);
    ChatMessage::factory()->create(['chat_session_id' => $session->id, 'role' => 'user', 'content' => 'كم الراتب؟']);

    $response = $this->get('/api/v1/me/export')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('account.email', 'sara@example.com')
        ->assertJsonPath('account.name', 'سارة')
        ->assertJsonPath('account.kept_documents_warned_at', '2026-12-01T06:00:00+00:00')
        ->assertJsonCount(1, 'documents')
        ->assertJsonPath('documents.0.original_filename', 'عقد عمل.pdf')
        ->assertJsonPath('documents.0.pages.0.text', 'الطرف الأول: شركة الأمل')
        ->assertJsonPath('documents.0.analyses.0.summary', 'ملخص العقد')
        ->assertJsonPath('documents.0.analyses.0.terms.0.value_text', 'شركة الأمل')
        ->assertJsonCount(1, 'documents.0.analyses.0.findings')
        ->assertJsonPath('documents.0.chat.0.content', 'كم الراتب؟');

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment; filename="bayanuk-data-')
        ->and($response->getContent())->toContain('شركة الأمل')
        ->and($response->getContent())->not->toContain('other.pdf');

    $request = DataSubjectRequest::query()->where('user_id', $user->id)->sole();
    expect($request->type->value)->toBe('export')
        ->and($request->closed_at)->not->toBeNull()
        ->and($request->due_at->diffInDays($request->received_at, true))->toBe(30.0);
});

it('refuses the export to a guest', function () {
    $this->getJson('/api/v1/me/export')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthorized');
});

it('keeps a record of an account deletion after the account is gone', function () {
    Storage::fake('s3');
    $user = privacyUser();
    $this->putJson('/api/v1/me/consents/ai_training', ['granted' => true])->assertOk();

    $this->deleteJson('/api/v1/me', ['code' => app(AccountDeletionCodes::class)->issue($user)])->assertNoContent();

    expect(Consent::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(DataSubjectRequest::query()->where('user_id', $user->id)->sole()->type->value)->toBe('delete');
});

// COMPLIANCE: DATA-01. An account is deleted for good (RET-04), so users has no soft-delete column
// kept "just in case".
it('has no unused deleted_at column on users', function () {
    expect(Schema::hasColumn('users', 'deleted_at'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'ai_training_opt_in'))->toBeTrue();
});
