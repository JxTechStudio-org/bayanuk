<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['bayanuk.api_rate_limit_per_minute' => 2]);
});

function healthFrom(string $ip, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/v1/health', $headers);
}

it('limits each IP and answers too_many_requests in the error format', function () {
    healthFrom('10.0.0.1')->assertOk();
    healthFrom('10.0.0.1')->assertOk();

    healthFrom('10.0.0.1')->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests')
        ->assertJsonPath('error.message', __('messages.too_many_requests'))
        ->assertHeader('Retry-After');

    // Another IP has its own count.
    healthFrom('10.0.0.2')->assertOk();
});

it('limits one guest token across IPs', function () {
    $token = ['X-Guest-Token' => str_repeat('a', 64)];

    healthFrom('10.0.0.1', $token)->assertOk();
    healthFrom('10.0.0.2', $token)->assertOk();
    healthFrom('10.0.0.3', $token)->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');

    healthFrom('10.0.0.4', ['X-Guest-Token' => str_repeat('b', 64)])->assertOk();
});

it('limits one user across IPs', function () {
    Sanctum::actingAs(User::factory()->create());

    healthFrom('10.0.0.1')->assertOk();
    healthFrom('10.0.0.2')->assertOk();
    healthFrom('10.0.0.3')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
});

function statusFrom(string $ip, string $document): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->getJson("/api/v1/documents/{$document}/status", ['X-Guest-Token' => str_repeat('a', 64)]);
}

it('counts status polls for each document, apart from the other requests', function () {
    config(['bayanuk.status_rate_limit_per_minute' => 3]);
    $first = '0193a5b0-0000-7000-8000-000000000001';
    $second = '0193a5b0-0000-7000-8000-000000000002';

    // Two documents open on the processing page: more polls than the limit of 2 for other requests.
    foreach (range(1, 3) as $poll) {
        expect(statusFrom('10.0.0.1', $first)->status())->not->toBe(429)
            ->and(statusFrom('10.0.0.1', $second)->status())->not->toBe(429);
    }

    statusFrom('10.0.0.1', $first)->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests')
        ->assertHeader('Retry-After');

    // The polls used none of the limit of the other requests.
    healthFrom('10.0.0.1')->assertOk();
});

it('limits all status polls from one IP to five times the limit for one document', function () {
    config(['bayanuk.status_rate_limit_per_minute' => 1]);

    foreach (range(1, 5) as $n) {
        expect(statusFrom('10.0.0.1', "0193a5b0-0000-7000-8000-00000000000{$n}")->status())->not->toBe(429);
    }

    statusFrom('10.0.0.1', '0193a5b0-0000-7000-8000-000000000006')->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests');
});

it('opens Horizon only to the emails in the config', function () {
    config(['bayanuk.horizon_admin_emails' => ['jana@example.com']]);

    expect(Gate::forUser(User::factory()->make(['email' => 'Jana@Example.com']))->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->make(['email' => 'other@example.com']))->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::allows('viewHorizon'))->toBeFalse();
});
