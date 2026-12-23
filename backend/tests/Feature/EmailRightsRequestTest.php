<?php

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestType;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// COMPLIANCE: RGT-02 (30 days), RGT-03 (identity verified first), RGT-04 (every request logged).

function emailRequest(array $attributes = []): DataSubjectRequest
{
    return DataSubjectRequest::create([
        'type' => DataSubjectRequestType::DELETE, 'channel' => DataSubjectRequestChannel::EMAIL,
        'received_at' => now(), 'due_at' => now()->addDays(30), ...$attributes,
    ]);
}

it('records a request for a known account, due in 30 days, not verified', function () {
    $this->freezeSecond();
    $user = User::factory()->create(['email' => 'sara@example.test']);

    $this->artisan('requests:record', ['type' => 'delete', '--email' => ' Sara@Example.test '])->assertSuccessful();

    $request = DataSubjectRequest::query()->sole();
    expect($request->user_id)->toBe($user->id)
        ->and($request->type)->toBe(DataSubjectRequestType::DELETE)
        ->and($request->channel)->toBe(DataSubjectRequestChannel::EMAIL)
        ->and($request->received_at->equalTo(now()))->toBeTrue()
        ->and($request->due_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($request->verified_at)->toBeNull()
        ->and($request->closed_at)->toBeNull();
});

it('records a guest request without a user, and never stores the email', function () {
    $this->artisan('requests:record', ['type' => 'access', '--email' => 'guest@example.test'])->assertSuccessful();

    expect(DataSubjectRequest::query()->sole()->user_id)->toBeNull()
        ->and(json_encode(DB::table('data_subject_requests')->get()))->not->toContain('guest@example.test');
});

it('counts the 30 days from the day the email arrived', function () {
    $this->travelTo('2026-12-22 09:00:00');

    $this->artisan('requests:record', ['type' => 'correct', '--received' => '2026-12-10'])->assertSuccessful();

    $request = DataSubjectRequest::query()->sole();
    expect($request->received_at->timezone('Asia/Riyadh')->toDateString())->toBe('2026-12-10')
        ->and($request->due_at->timezone('Asia/Riyadh')->toDateString())->toBe('2027-01-09');
});

it('refuses an unknown type, a bad date or a future date', function (array $arguments) {
    $this->artisan('requests:record', $arguments)->assertFailed();

    expect(DataSubjectRequest::query()->count())->toBe(0);
})->with([
    'type' => [['type' => 'other']],
    'date' => [['type' => 'delete', '--received' => '2026-02-31']],
    'future' => [['type' => 'delete', '--received' => '2999-01-01']],
]);

it('verifies a request only with a reply from the email of its account', function () {
    $user = User::factory()->create(['email' => 'sara@example.test']);
    User::factory()->create(['email' => 'other@example.test']);
    $request = emailRequest(['user_id' => $user->id]);

    $this->artisan('requests:verify', ['id' => $request->id, 'email' => 'other@example.test'])->assertFailed();
    expect($request->fresh()->verified_at)->toBeNull()
        ->and($request->fresh()->user_id)->toBe($user->id);

    $this->artisan('requests:verify', ['id' => $request->id, 'email' => 'SARA@example.test'])->assertSuccessful();
    expect($request->fresh()->verified_at)->not->toBeNull();
});

it('links the account found later by the reply, and refuses an email without an account', function () {
    $user = User::factory()->create(['email' => 'sara@example.test']);
    $request = emailRequest();

    $this->artisan('requests:verify', ['id' => $request->id, 'email' => 'guest@example.test'])->assertFailed();
    expect($request->fresh()->verified_at)->toBeNull();

    $this->artisan('requests:verify', ['id' => $request->id, 'email' => 'sara@example.test'])->assertSuccessful();
    expect($request->fresh()->user_id)->toBe($user->id)
        ->and($request->fresh()->verified_at)->not->toBeNull();
});

it('closes a request as carried out only once verified', function () {
    $request = emailRequest();

    $this->artisan('requests:close', ['id' => $request->id])->assertFailed();
    expect($request->fresh()->closed_at)->toBeNull();

    $request->update(['verified_at' => now()]);
    $this->artisan('requests:close', ['id' => $request->id])->assertSuccessful();
    expect($request->fresh()->closed_at)->not->toBeNull();
});

it('closes an unverified request that was answered but not carried out', function () {
    $request = emailRequest();

    $this->artisan('requests:close', ['id' => $request->id, '--not-carried-out' => true])->assertSuccessful();

    expect($request->fresh()->closed_at)->not->toBeNull()
        ->and($request->fresh()->verified_at)->toBeNull();
});

it('refuses an id that is wrong, closed, or an in-app request', function () {
    $closed = emailRequest(['closed_at' => now()]);
    $inApp = emailRequest(['channel' => DataSubjectRequestChannel::IN_APP]);

    foreach (['not-an-id', fake()->uuid(), $closed->id, $inApp->id] as $id) {
        $this->artisan('requests:close', ['id' => $id, '--not-carried-out' => true])->assertFailed();
        $this->artisan('requests:verify', ['id' => $id, 'email' => 'sara@example.test'])->assertFailed();
    }
});

it('lists the open requests with their deadline, the closest first', function () {
    $this->travelTo('2026-12-22 09:00:00');
    $later = emailRequest();
    $late = emailRequest(['received_at' => now()->subDays(32), 'due_at' => now()->subDays(2)]);
    $closed = emailRequest(['closed_at' => now()]);

    $this->artisan('requests:open')
        ->expectsOutputToContain('2 open, 1 overdue')
        ->expectsTable(
            ['Id', 'Type', 'Channel', 'Account', 'Verified', 'Received', 'Due', 'Days left'],
            [
                [$late->id, 'delete', 'email', 'no', 'no', '2026-11-20', '2026-12-20', 'OVERDUE by 2'],
                [$later->id, 'delete', 'email', 'no', 'no', '2026-12-22', '2027-01-21', '30'],
            ],
        )
        ->doesntExpectOutputToContain($closed->id)
        ->assertSuccessful();
});

it('says so when nothing is open', function () {
    $this->artisan('requests:open')->expectsOutputToContain('No open requests')->assertSuccessful();
});
