<?php

use App\Enums\DocumentStatus;
use App\Jobs\Pipeline\AnalyzeDocument;
use App\Jobs\Pipeline\ClassifyDocument;
use App\Jobs\Pipeline\DetectFindings;
use App\Jobs\Pipeline\ExtractText;
use App\Jobs\Pipeline\IndexChunks;
use App\Jobs\Pipeline\ScanFile;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('gives every pipeline job a timeout below retry_after, so a running job never starts twice', function (string $job) {
    $instance = new $job(Document::factory()->create());

    expect($instance->timeout)->toBeGreaterThan(0)
        ->and($instance->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and($instance->failOnTimeout)->toBeTrue()
        ->and($instance->tries)->toBeGreaterThan(1);
})->with([ScanFile::class, ExtractText::class, ClassifyDocument::class, AnalyzeDocument::class, DetectFindings::class, IndexChunks::class]);

it('never leaves a document waiting when the first steps time out', function (string $job, DocumentStatus $stage) {
    $document = Document::factory()->create(['status' => $stage]);

    (new $job($document))->failed(new TimeoutExceededException('timed out'));

    expect($document->refresh()->status)->toBe(DocumentStatus::FAILED)
        ->and($document->status_detail)->toBe('file_unreadable')
        ->and($document->processing_finished_at)->not->toBeNull();
})->with([
    'scan' => [ScanFile::class, DocumentStatus::SCANNING],
    'extraction' => [ExtractText::class, DocumentStatus::EXTRACTING],
]);

it('keeps the reason of a later step that failed inside the first steps on the sync queue', function (string $job) {
    $document = Document::factory()->create(['status' => DocumentStatus::FAILED, 'status_detail' => 'analysis_failed']);

    (new $job($document))->failed(new RuntimeException('ClassifyDocument failed'));

    expect($document->refresh()->status_detail)->toBe('analysis_failed');
})->with([ScanFile::class, ExtractText::class]);
