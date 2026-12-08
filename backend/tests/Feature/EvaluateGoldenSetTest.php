<?php

use App\Models\Document;
use App\Services\AI\AIResult;
use App\Services\AI\AIService;
use App\Services\AI\Exceptions\AiUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    $this->ai = Mockery::mock(AIService::class);
    $this->app->instance(AIService::class, $this->ai);
});

it('passes when the result matches the expected JSON, and leaves no document behind', function () {
    $this->ai->shouldReceive('classify')->once()->andReturn(new AIResult(['document_type' => 'other', 'language' => 'ar']));

    $this->artisan('bayanuk:eval', ['--only' => 'ar-rental'])
        ->expectsOutputToContain('Accuracy: 100%')
        ->assertSuccessful();

    expect(Document::count())->toBe(0)
        ->and(Storage::disk('s3')->allFiles())->toBe([]);
});

it('fails when a document is classified wrongly', function () {
    $this->ai->shouldReceive('classify')->once()->andReturn(new AIResult(['document_type' => 'other', 'language' => 'en']));

    $this->artisan('bayanuk:eval', ['--only' => 'en-offer'])->assertFailed();
});

it('tries again when the provider is busy', function () {
    Sleep::fake();
    $this->ai->shouldReceive('classify')->once()->andThrow(new AiUnavailableException('busy'));
    $this->ai->shouldReceive('classify')->once()->andReturn(new AIResult(['document_type' => 'other', 'language' => 'ar']));

    $this->artisan('bayanuk:eval', ['--only' => 'ar-rental'])->assertSuccessful();
});

it('fails when a document does not finish', function () {
    $this->ai->shouldReceive('classify')->twice()->andReturn(new AIResult([]));

    $this->artisan('bayanuk:eval', ['--only' => 'en-offer'])
        ->expectsOutputToContain('1 document(s) did not finish.')
        ->assertFailed();
});
