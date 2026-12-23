<?php

use App\Console\Commands\PurgeInactiveDocuments;
use App\Console\Commands\WarnInactiveUsers;
use App\Models\DeletionLog;
use App\Models\Document;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeResend;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: RET-03 (Jana, 2026-12-23). One email, 30 days before the kept documents of an inactive user
// are deleted. Nothing is deleted without it.

beforeEach(function () {
    Storage::fake('s3');
    $this->travelTo('2026-12-23 06:00:00');
    $this->resend = FakeResend::install();
});

function inactiveUser(int $days, bool $keepsDocument = true): User
{
    $user = User::factory()->create(['email' => 'sara@example.test', 'keep_documents' => true]);
    User::query()->whereKey($user->id)->update(['last_active_at' => now()->subDays($days)->subMinute()]);

    if ($keepsDocument) {
        $document = Document::factory()->for($user)->create(['original_filename' => 'عقد سارة.pdf', 'expires_at' => null]);
        Storage::disk('s3')->put($document->storage_key, 'content');
    }

    return $user->fresh();
}

function openAccount(User $user): void
{
    Auth::forgetGuards();
    session([Auth::guard('web')->getName() => $user->id]);
    expect(Auth::guard('web')->user())->not->toBeNull();
}

/** The two daily commands, once a day, for a number of days. */
function runDaily(int $days): void
{
    foreach (range(1, $days) as $ignored) {
        test()->travel(1)->days();
        test()->artisan(PurgeInactiveDocuments::class)->assertSuccessful();
        test()->artisan(WarnInactiveUsers::class)->assertSuccessful();
    }
}

it('emails the user once 335 days have passed, with the deletion date', function () {
    $user = inactiveUser(335);

    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    expect($this->resend->sent)->toHaveCount(1);
    $email = $this->resend->sent[0];
    expect($email['to'])->toBe(['sara@example.test'])
        ->and($email['subject'])->toBe('مستنداتك المحفوظة في بيانك ستُحذف بعد 30 يومًا')
        ->and($email['html'])->toContain('dir="rtl"')
        ->and($email['html'])->toContain('22 يناير 2027')
        ->and($email['html'])->toContain('/sign-in')
        // Names of documents can hold personal data, so the email does not list them.
        ->and($email['html'])->not->toContain('عقد سارة')
        ->and($user->fresh()->kept_documents_warned_at->equalTo(now()))->toBeTrue();
});

describe('language of the email', function () {
    $isArabic = function (array $email): void {
        expect($email['subject'])->toBe('مستنداتك المحفوظة في بيانك ستُحذف بعد 30 يومًا')
            ->and($email['html'])->toContain('<html lang="ar" dir="rtl">')
            ->and($email['html'])->toContain('مستنداتك المحفوظة ستُحذف قريبًا')
            ->and($email['html'])->toContain('22 يناير 2027')
            ->and($email['html'])->toContain('>تسجيل الدخول</a>')
            ->and($email['html'])->not->toContain('January');
    };

    it('is English, left to right, for an English user', function () {
        inactiveUser(335)->update(['locale' => 'en']);

        $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

        $email = $this->resend->sent[0];
        expect($email['subject'])->toBe('Your kept documents in Bayanuk will be deleted in 30 days')
            ->and($email['html'])->toContain('<html lang="en" dir="ltr">')
            ->and($email['html'])->toContain('22 January 2027')
            ->and($email['html'])->toContain('>Sign in</a>')
            // Only the name in the header is in Arabic, as in the other emails.
            ->and(preg_match('/\p{Arabic}/u', str_replace('بيانك | Bayanuk', '', $email['html'])))->toBe(0);
    });

    it('is Arabic, right to left, for an Arabic user, whatever the language of the server', function (string $appLocale) use ($isArabic) {
        app()->setLocale($appLocale);
        inactiveUser(335)->update(['locale' => 'ar']);

        $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

        $isArabic($this->resend->sent[0]);
        expect(app()->getLocale())->toBe($appLocale);
    })->with(['ar', 'en']);

    it('is Arabic for a user without a valid locale', function (?string $locale) use ($isArabic) {
        // The database refuses these values today. The constraint comes back with the test transaction.
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_locale_check');
        DB::statement('ALTER TABLE users ALTER COLUMN locale DROP NOT NULL');
        app()->setLocale('en');
        $user = inactiveUser(335);
        DB::table('users')->where('id', $user->id)->update(['locale' => $locale]);

        $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

        $isArabic($this->resend->sent[0]);
    })->with(['none' => null, 'empty' => '', 'another language' => 'fr']);

    it('follows each user in the same run', function () {
        inactiveUser(335)->update(['locale' => 'en']);
        $arabic = User::factory()->create(['email' => 'noura@example.test', 'locale' => 'ar']);
        User::query()->whereKey($arabic->id)->update(['last_active_at' => now()->subDays(340)]);
        Document::factory()->for($arabic)->create(['expires_at' => null]);

        $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

        $subjects = collect($this->resend->sent)->mapWithKeys(fn (array $email) => [$email['to'][0] => $email['subject']]);
        expect($subjects['sara@example.test'])->toStartWith('Your kept documents')
            ->and($subjects['noura@example.test'])->toStartWith('مستنداتك');
    });
});

it('sends the email once, not every day', function () {
    inactiveUser(335);
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    runDaily(29);

    expect($this->resend->sent)->toHaveCount(1)
        ->and(Document::query()->count())->toBe(1);
});

it('sends nothing before 335 days, or to a user without kept documents', function (int $days, bool $keepsDocument) {
    $user = inactiveUser($days, $keepsDocument);
    if (! $keepsDocument) {
        Document::factory()->for($user)->create(['expires_at' => now()->addDays(3)]);
    }

    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    expect($this->resend->sent)->toBe([])
        ->and($user->fresh()->kept_documents_warned_at)->toBeNull();
})->with(['334 days' => [334, true], 'no kept document' => [340, false]]);

it('deletes the documents 30 days after the email, not before', function () {
    inactiveUser(335);
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    runDaily(29);
    expect(Document::query()->count())->toBe(1);

    runDaily(1);
    expect(Document::query()->count())->toBe(0)
        ->and(DeletionLog::query()->count())->toBe(1);
});

it('keeps the documents of a user who comes back after the email, and starts the count again', function () {
    $user = inactiveUser(335);
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    $this->travel(20)->days();
    openAccount($user);
    runDaily(334);
    expect(Document::query()->count())->toBe(1)
        ->and($this->resend->sent)->toHaveCount(1);

    // 335 days after that visit: a second email, then 30 more days.
    runDaily(2);
    expect($this->resend->sent)->toHaveCount(2)
        ->and(Document::query()->count())->toBe(1);

    runDaily(30);
    expect(Document::query()->count())->toBe(0);
});

it('never deletes without the email, however long the user was away', function () {
    inactiveUser(500);

    $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();

    expect(Document::query()->count())->toBe(1)
        ->and(DeletionLog::query()->count())->toBe(0);
});

it('gives the full 30 days from a late email', function () {
    inactiveUser(500);

    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();
    expect($this->resend->sent[0]['html'])->toContain('22 يناير 2027');

    runDaily(29);
    expect(Document::query()->count())->toBe(1);
    runDaily(1);
    expect(Document::query()->count())->toBe(0);
});

it('deletes nothing when the email fails, logs it without the address, and tries again the next day', function () {
    Log::spy();
    Exceptions::fake();
    FakeResend::install(new RuntimeException('Invalid `to` field: sara@example.test'));
    $user = inactiveUser(364);

    $this->artisan(WarnInactiveUsers::class)->doesntExpectOutputToContain('sara@example.test')->assertSuccessful();
    runDaily(5);

    expect($user->fresh()->kept_documents_warned_at)->toBeNull()
        ->and(Document::query()->count())->toBe(1);
    // report() would write the message of the exception, which can hold the address.
    Exceptions::assertNothingReported();
    Log::shouldHaveReceived('error')->times(6)->withArgs(
        fn (string $message, array $context = []) => str_contains($message.json_encode($context), $user->id)
            && ! str_contains($message.json_encode($context), 'sara@example.test'),
    );

    $working = FakeResend::install();
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();
    expect($working->sent)->toHaveCount(1);
});

it('goes on with the other users when one email fails', function () {
    $first = inactiveUser(335);
    $second = User::factory()->create(['email' => 'noura@example.test']);
    User::query()->whereKey($second->id)->update(['last_active_at' => now()->subDays(340)]);
    Document::factory()->for($second)->create(['expires_at' => null]);
    $resend = FakeResend::install(failFor: 'sara@example.test');

    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    expect($resend->sent)->toHaveCount(1)
        ->and($first->fresh()->kept_documents_warned_at)->toBeNull()
        ->and($second->fresh()->kept_documents_warned_at)->not->toBeNull();
});

it('reads the warning period from the config', function () {
    config(['bayanuk.retention.kept_documents_warning_days' => 10]);
    inactiveUser(354);
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();
    expect($this->resend->sent)->toBe([]);

    $this->travel(1)->days();
    $this->artisan(WarnInactiveUsers::class)->assertSuccessful();

    expect($this->resend->sent)->toHaveCount(1)
        ->and($this->resend->sent[0]['html'])->toContain('3 يناير 2027');
    $this->travel(10)->days();
    $this->artisan(PurgeInactiveDocuments::class)->assertSuccessful();
    expect(Document::query()->count())->toBe(0);
});

it('runs every day', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => Str::contains((string) $event->command, 'documents:warn-inactive'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 9 * * *')
        ->and($events->first()->timezone)->toBe('Asia/Riyadh');
});
