<?php

use App\Models\AccountDeletionCode;
use App\Models\User;
use App\Services\Privacy\AccountDeletionCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeResend;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: RGT-03. The account is deleted only with a one-time code sent to the registered email.

beforeEach(function () {
    Storage::fake('s3');
    $this->user = User::factory()->create(['email' => 'sara@example.test', 'terms_version' => '1.0', 'terms_accepted_at' => now()]);
    Sanctum::actingAs($this->user, ['*'], 'web');
});

function lastDeletionCode(FakeResend $resend): string
{
    $html = (string) ($resend->sent[array_key_last($resend->sent)]['html'] ?? '');
    preg_match('/data-code="(\d{6})"/', $html, $matches);

    return $matches[1] ?? '';
}

it('emails a six-digit code to the account email and stores only its hash', function () {
    $resend = FakeResend::install();

    $this->postJson('/api/v1/me/deletion-code')
        ->assertOk()
        ->assertJsonStructure(['message', 'expires_at']);

    expect($resend->sent)->toHaveCount(1)
        ->and($resend->sent[0]['to'])->toBe(['sara@example.test']);

    $code = lastDeletionCode($resend);
    $row = AccountDeletionCode::query()->where('user_id', $this->user->id)->sole();

    expect($code)->toMatch('/^\d{6}$/')
        ->and($row->code_hash)->toHaveLength(64)
        ->and($row->code_hash)->not->toBe($code)
        ->and($row->code_hash)->not->toBe(hash('sha256', $code))
        ->and($row->expires_at->between(now()->addMinutes(9), now()->addMinutes(10)))->toBeTrue();
});

it('deletes the account with the right code', function () {
    $resend = FakeResend::install();
    $this->postJson('/api/v1/me/deletion-code')->assertOk();

    $this->deleteJson('/api/v1/me', ['code' => lastDeletionCode($resend)])->assertNoContent();

    expect(User::find($this->user->id))->toBeNull()
        ->and(AccountDeletionCode::query()->count())->toBe(0);
});

it('refuses to delete the account without a code', function () {
    $this->deleteJson('/api/v1/me')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_error');

    expect(User::find($this->user->id))->not->toBeNull();
});

it('refuses a wrong code and keeps the account', function () {
    app(AccountDeletionCodes::class)->issue($this->user);

    $this->deleteJson('/api/v1/me', ['code' => '000000'])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'deletion_code_invalid');

    expect(User::find($this->user->id))->not->toBeNull()
        ->and(AccountDeletionCode::query()->sole()->attempts)->toBe(1);
});

it('refuses a code when none was requested', function () {
    $this->deleteJson('/api/v1/me', ['code' => '123456'])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'deletion_code_invalid');
});

it('refuses an expired code', function () {
    $code = app(AccountDeletionCodes::class)->issue($this->user);
    $this->travel(11)->minutes();

    $this->deleteJson('/api/v1/me', ['code' => $code])
        ->assertStatus(410)
        ->assertJsonPath('error.code', 'deletion_code_expired');

    expect(User::find($this->user->id))->not->toBeNull();
});

it('burns the code after five wrong attempts, even the right one stops working', function () {
    $code = app(AccountDeletionCodes::class)->issue($this->user);

    foreach (range(1, 5) as $attempt) {
        $this->deleteJson('/api/v1/me', ['code' => '000000'])->assertStatus(400);
    }

    $this->deleteJson('/api/v1/me', ['code' => $code])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'deletion_code_attempts_exceeded');

    expect(User::find($this->user->id))->not->toBeNull();
});

it('accepts only the latest code', function () {
    $codes = app(AccountDeletionCodes::class);
    $codes->issue($this->user);
    $second = $codes->issue($this->user);

    expect(AccountDeletionCode::query()->where('user_id', $this->user->id)->count())->toBe(1);

    $this->deleteJson('/api/v1/me', ['code' => $second])->assertNoContent();
});

it('does not accept the code of another user', function () {
    $other = User::factory()->create(['terms_version' => '1.0', 'terms_accepted_at' => now()]);
    $otherCode = app(AccountDeletionCodes::class)->issue($other);

    $this->deleteJson('/api/v1/me', ['code' => $otherCode])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'deletion_code_invalid');

    expect(User::find($this->user->id))->not->toBeNull()
        ->and(User::find($other->id))->not->toBeNull();
});

it('limits how many codes can be requested', function () {
    FakeResend::install();
    config(['bayanuk.account_deletion.max_codes_per_window' => 3]);

    foreach (range(1, 3) as $request) {
        $this->postJson('/api/v1/me/deletion-code')->assertOk();
    }

    $this->postJson('/api/v1/me/deletion-code')
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests');
});

it('removes the code and answers server_error when the email cannot be sent', function () {
    FakeResend::install(new RuntimeException('Resend is down'));

    $this->postJson('/api/v1/me/deletion-code')
        ->assertStatus(500)
        ->assertJsonPath('error.code', 'server_error');

    expect(AccountDeletionCode::query()->count())->toBe(0);
});

it('refuses a guest', function () {
    $this->app['auth']->forgetGuards();

    $this->postJson('/api/v1/me/deletion-code')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthorized');
});
