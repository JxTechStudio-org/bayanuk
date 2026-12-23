<?php

use App\Console\Commands\PurgeInactiveDocuments;
use App\Enums\DeletionReason;
use App\Enums\DocumentStatus;
use App\Jobs\Pipeline\ScanFile;
use App\Models\DeletionLog;
use App\Models\Document;
use App\Models\LoginToken;
use App\Models\User;
use App\Services\Auth\GuestDocumentClaimer;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: RET-03 (Jana, 2026-12-22). With the keep_documents consent, documents stay until the user
// deletes them, or until one year without opening the account.

beforeEach(function () {
    Storage::fake('s3');
    $this->freezeSecond();
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['*'], 'web');
});

function keptDocument(User $user, array $attributes = []): Document
{
    $document = Document::factory()->for($user)->create(['original_filename' => 'عقد عمل.pdf', 'expires_at' => null, ...$attributes]);
    Storage::disk('s3')->put($document->storage_key, 'content');

    return $document;
}

function lastActive(User $user, DateTimeInterface $at): void
{
    User::query()->whereKey($user->id)->update(['last_active_at' => $at]);
}

/** The email sent before the deletion (KeptDocumentsWarningTest), long enough ago. */
function warned(User $user): void
{
    User::query()->whereKey($user->id)->update(['kept_documents_warned_at' => now()->subDays(30)]);
}

describe('consent', function () {
    it('stops the expiry of the user documents only, when the consent is given', function (string $method, string $url, array $body) {
        $mine = keptDocument($this->user, ['expires_at' => now()->addDays(3)]);
        $other = keptDocument(User::factory()->create(), ['expires_at' => now()->addDays(3)]);

        $this->json($method, $url, $body)->assertOk();

        expect($mine->fresh()->expires_at)->toBeNull()
            ->and($other->fresh()->expires_at)->not->toBeNull();
    })->with([
        'PUT /me/consents' => ['PUT', '/api/v1/me/consents/keep_documents', ['granted' => true]],
        'PATCH /me' => ['PATCH', '/api/v1/me', ['keep_documents' => true]],
    ]);

    it('changes no expiry for the ai_training consent', function () {
        $document = keptDocument($this->user, ['expires_at' => now()->addDays(3)]);

        $this->putJson('/api/v1/me/consents/ai_training', ['granted' => true])->assertOk();

        expect($document->fresh()->expires_at)->not->toBeNull();
    });

    it('does not bring back a document that already expired, nor keep a rejected one', function () {
        $expired = keptDocument($this->user, ['expires_at' => now()->subMinute()]);
        $rejected = keptDocument($this->user, [
            'status' => DocumentStatus::REJECTED, 'status_detail' => 'not_employment_document', 'expires_at' => now()->addHours(5),
        ]);

        $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();

        expect($expired->fresh()->expires_at)->not->toBeNull()
            ->and($rejected->fresh()->expires_at)->not->toBeNull();
    });

    it('gives the usual period from the withdrawal, and deletes nothing at once', function () {
        config(['bayanuk.retention.user_days' => 30]);
        $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => true])->assertOk();
        $document = keptDocument($this->user, ['created_at' => now()->subDays(200)]);

        $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => false])->assertOk();
        $this->artisan('documents:purge-expired')->assertSuccessful();

        expect($document->fresh()->expires_at->equalTo(now()->addDays(30)))->toBeTrue();

        // A second withdrawal does not start the period again.
        $this->travel(10)->days();
        $this->putJson('/api/v1/me/consents/keep_documents', ['granted' => false])->assertOk();
        expect($document->fresh()->expires_at->equalTo(now()->addDays(20)))->toBeTrue();

        $this->travel(21)->days();
        $this->artisan('documents:purge-expired')->assertSuccessful();
        expect($document->fresh())->toBeNull();
    });
});

describe('new documents', function () {
    $upload = fn () => UploadedFile::fake()->createWithContent('عقد.pdf', (string) file_get_contents(base_path('tests/Fixtures/bayanuk_test_arabic_text.pdf')));

    it('stores an upload without an expiry when the user keeps documents', function () use ($upload) {
        Queue::fake([ScanFile::class]);
        $this->user->forceFill(['keep_documents' => true])->save();

        $id = $this->postJson('/api/v1/documents', ['file' => $upload()])->assertAccepted()->json('id');

        expect(Document::findOrFail($id)->expires_at)->toBeNull();
        $this->getJson('/api/v1/documents')->assertOk()->assertJsonPath('data.0.expires_at', null);
        $this->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('expires_at', null);
    });

    it('stores an upload with the usual period without the consent', function () use ($upload) {
        Queue::fake([ScanFile::class]);

        $id = $this->postJson('/api/v1/documents', ['file' => $upload()])->assertAccepted()->json('id');

        expect(Document::findOrFail($id)->expires_at->equalTo(now()->addDays(30)))->toBeTrue();
    });

    describe('claimed from a guest', function () {
        $token = str_repeat('g', 64);
        $guestDocument = fn (array $attributes = []): Document => Document::factory()->asGuest()
            ->create(['guest_token_hash' => hash('sha256', $token), ...$attributes]);

        it('lasts 30 days from the sign-in, like any user document', function () use ($token, $guestDocument) {
            // COMPLIANCE: RET-01 (Jana, 2026-12-23)
            $document = $guestDocument(['created_at' => now()->subHours(20), 'expires_at' => now()->addHours(4)]);
            $older = keptDocument($this->user, ['expires_at' => now()->addDays(3)]);
            $otherGuest = Document::factory()->asGuest()->create();

            expect(app(GuestDocumentClaimer::class)->claim($this->user, $token))->toBe(1);

            expect($document->fresh()->user_id)->toBe($this->user->id)
                ->and($document->fresh()->expires_at->equalTo(now()->addDays(30)))->toBeTrue()
                // Only the claimed ones: a sign-in does not extend the documents the user already had.
                ->and($older->fresh()->expires_at->equalTo(now()->addDays(3)))->toBeTrue()
                ->and($otherGuest->fresh()->expires_at->equalTo(now()->addHours(24)))->toBeTrue();
        });

        it('has no expiry when the user keeps documents', function () use ($token, $guestDocument) {
            $document = $guestDocument();
            $this->user->forceFill(['keep_documents' => true])->save();

            app(GuestDocumentClaimer::class)->claim($this->user, $token);

            expect($document->fresh()->user_id)->toBe($this->user->id)
                ->and($document->fresh()->expires_at)->toBeNull();
        });

        it('does not extend a document that expired or was rejected as not a contract', function (bool $keeps) use ($token, $guestDocument) {
            // COMPLIANCE: DATA-05
            $expired = $guestDocument(['expires_at' => now()->subMinute()]);
            $rejected = $guestDocument([
                'status' => DocumentStatus::REJECTED, 'status_detail' => 'not_employment_document', 'expires_at' => now()->addHours(5),
            ]);
            $this->user->forceFill(['keep_documents' => $keeps])->save();

            app(GuestDocumentClaimer::class)->claim($this->user, $token);

            expect($expired->fresh()->expires_at->equalTo(now()->subMinute()))->toBeTrue()
                ->and($rejected->fresh()->expires_at->equalTo(now()->addHours(5)))->toBeTrue();
        })->with(['with the consent' => true, 'without the consent' => false]);
    });

    it('still deletes a rejected document within a day', function () {
        // COMPLIANCE: DATA-05
        $document = keptDocument($this->user, ['status' => DocumentStatus::REJECTED, 'status_detail' => 'not_employment_document']);

        expect(app(DocumentEraser::class)->eraseContent($document, DeletionReason::DOCUMENT_REJECTED))->toBeTrue()
            ->and($document->fresh()->expires_at->equalTo(now()->addHours(24)))->toBeTrue();
    });
});

describe('last activity', function () {
    it('is recorded by a sign-in', function () {
        lastActive($this->user, now()->subDays(300));
        LoginToken::create(['email' => $this->user->email, 'token_hash' => hash('sha256', 'raw'), 'expires_at' => now()->addMinutes(15)]);
        Auth::forgetGuards();

        $this->postJson('/api/v1/auth/magic-link/verify', ['token' => 'raw'])->assertOk();

        expect($this->user->fresh()->last_active_at->equalTo(now()))->toBeTrue();
    });

    it('is recorded by a visit with an open session, at most once a day, without changing updated_at', function () {
        $updatedAt = $this->user->fresh()->updated_at;
        $visit = function () {
            Auth::forgetGuards();
            session([Auth::guard('web')->getName() => $this->user->id]);
            expect(Auth::guard('web')->user())->not->toBeNull();
        };
        lastActive($this->user, now()->subHours(23));
        $visit();
        expect($this->user->fresh()->last_active_at->equalTo(now()->subHours(23)))->toBeTrue();

        lastActive($this->user, now()->subDays(2));
        User::query()->whereKey($this->user->id)->toBase()->update(['updated_at' => $updatedAt]);
        $this->travel(1)->minutes();
        $visit();
        expect($this->user->fresh()->last_active_at->equalTo(now()))->toBeTrue()
            ->and($this->user->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });
});

describe('purge after a year without a visit', function () {
    it('deletes the kept documents and logs why', function () {
        $document = keptDocument($this->user);
        lastActive($this->user, now()->subDays(365)->subMinute());
        warned($this->user);

        $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();

        expect($document->fresh())->toBeNull()
            ->and($this->user->fresh())->not->toBeNull();
        Storage::disk('s3')->assertMissing($document->storage_key);

        $log = DeletionLog::query()->sole();
        expect($log->reason)->toBe(DeletionReason::ACCOUNT_INACTIVE)
            ->and($log->document_id)->toBe($document->id)
            ->and($log->file_deleted)->toBeTrue();
    });

    it('leaves the documents of someone who visited within the year', function () {
        $document = keptDocument($this->user, ['created_at' => now()->subYears(3)]);
        lastActive($this->user, now()->subDays(364));
        warned($this->user);

        $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();
        $this->artisan('documents:purge-expired')->assertSuccessful();

        expect($document->fresh())->not->toBeNull();
    });

    it('reads the period from the config', function () {
        config(['bayanuk.retention.kept_documents_inactive_days' => 40]);
        $document = keptDocument($this->user);
        lastActive($this->user, now()->subDays(41));
        warned($this->user);

        $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();

        expect($document->fresh())->toBeNull();
    });

    it('keeps the rows when the file cannot be deleted', function () {
        $document = keptDocument($this->user);
        lastActive($this->user, now()->subDays(400));
        warned($this->user);
        $disk = Mockery::mock(Storage::disk('s3'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('s3', $disk);

        $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();

        expect($document->fresh())->not->toBeNull()
            ->and(DeletionLog::query()->count())->toBe(0);
    });

    it('runs every day', function () {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'documents:purge-inactive'));

        expect($events)->toHaveCount(1)
            ->and($events->first()->expression)->toBe('0 3 * * *');
    });
});
