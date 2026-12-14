<?php

use App\Models\Analysis;
use App\Models\AnalysisFeedback;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->analysis = Analysis::factory()->create();
    $this->url = "/api/v1/analyses/{$this->analysis->id}/feedback";
});

it('saves feedback from the owner', function (array $body) {
    Sanctum::actingAs($this->analysis->document->user);

    $this->postJson($this->url, $body)->assertStatus(201);

    expect(AnalysisFeedback::sole()->only(array_keys($body)))->toBe($body);
})->with([
    'thumbs up' => [['rating' => 1]],
    'thumbs down on a term' => [['rating' => -1, 'field_key' => 'notice.employer_days', 'comment' => 'المدة غير صحيحة']],
]);

it('saves feedback from the guest who owns the document', function () {
    $token = Str::random(64);
    $this->analysis->document->update(['user_id' => null, 'guest_token_hash' => hash('sha256', $token)]);

    $this->withHeader('X-Guest-Token', $token)->postJson($this->url, ['rating' => 1])->assertStatus(201);
    $this->withHeader('X-Guest-Token', Str::random(64))->postJson($this->url, ['rating' => 1])
        ->assertStatus(404)->assertJsonPath('error.code', 'document_not_found');

    expect(AnalysisFeedback::count())->toBe(1);
});

it('refuses feedback that is not valid', function (array $body, string $field) {
    Sanctum::actingAs($this->analysis->document->user);

    $this->postJson($this->url, $body)->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);
})->with([
    [[], 'rating'],
    [['rating' => 0], 'rating'],
    [['rating' => 1, 'field_key' => 'unknown'], 'field_key'],
    [['rating' => 1, 'comment' => str_repeat('a', 1001)], 'comment'],
]);

it('answers the same for another owner and for an analysis that does not exist', function () {
    Sanctum::actingAs(User::factory()->create());

    foreach ([$this->url, '/api/v1/analyses/'.Str::uuid().'/feedback'] as $url) {
        $this->postJson($url, ['rating' => 1])->assertStatus(404)->assertJsonPath('error.code', 'document_not_found');
    }
});

it('answers document_expired after the retention period', function () {
    Document::query()->update(['expires_at' => now()->subMinute()]);
    Sanctum::actingAs($this->analysis->document->user);

    $this->postJson($this->url, ['rating' => 1])->assertStatus(410)->assertJsonPath('error.code', 'document_expired');
});
