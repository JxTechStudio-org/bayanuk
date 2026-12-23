<?php

use App\Enums\AnalysisStatus;
use App\Enums\DeletedDataCategory;
use App\Enums\DeletionReason;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Jobs\Pipeline\AnalyzeDocument;
use App\Jobs\Pipeline\ClassifyDocument;
use App\Models\Analysis;
use App\Models\DeletionLog;
use App\Models\Document;
use App\Models\DocumentPage;
use App\Models\User;
use App\Services\AI\AIResult;
use App\Services\AI\AIService;
use App\Services\AI\EmbeddingResult;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\AiUnavailableException;
use App\Services\Analysis\TermCatalog;
use App\Services\Security\VirusScanner;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// The queue is sync in tests, so ClassifyDocument runs AnalyzeDocument right after it.
beforeEach(function () {
    $this->ai = Mockery::mock(AIService::class);
    $this->app->instance(AIService::class, $this->ai);
    // Steps 5 and 6 are tested in FinishingStepsTest.
    $this->ai->shouldReceive('detectClauses')->andReturn(new AIResult(['clauses' => []]))->byDefault();
    $this->ai->shouldReceive('embed')->andReturnUsing(
        fn ($document, $texts) => new EmbeddingResult(array_fill(0, count($texts), array_fill(0, 1024, 0.1))),
    )->byDefault();

    $this->document = Document::factory()->create([
        'status' => DocumentStatus::EXTRACTING,
        'document_type' => null,
        'language' => null,
        'processing_finished_at' => null,
    ]);

    foreach ([
        'عقد عمل محدد المدة بين شركة الأفق والموظف بوظيفة محاسب',
        'الراتب الأساسي 8000 ريال وبدل سكن 2000 ريال والإجمالي 12000 ريال',
        'يستحق الموظف إجازة سنوية 21 يوماً',
        'تسري أحكام نظام العمل',
    ] as $index => $text) {
        DocumentPage::factory()->for($this->document)->create([
            'page_number' => $index + 1, 'text' => $text, 'char_count' => mb_strlen($text),
        ]);
    }
});

function classification(string $type = 'employment_contract'): AIResult
{
    return new AIResult(['document_type' => $type, 'language' => 'ar'], 1000, 20, 0.001);
}

function extraction(array $changes = []): AIResult
{
    return new AIResult($changes + [
        'terms' => [
            ['key' => 'contract.type', 'value' => 'fixed_term', 'page' => 1, 'quote' => 'عقد عمل محدد المدة'],
            ['key' => 'compensation.basic_salary', 'value' => '8000', 'page' => 2, 'quote' => 'الراتب الأساسي 8000 ريال'],
            ['key' => 'compensation.housing', 'value' => '2000', 'page' => 2, 'quote' => 'بدل سكن 2000 ريال'],
            ['key' => 'compensation.total_monthly', 'value' => '12000', 'page' => 2, 'quote' => 'الإجمالي 12000 ريال'],
            ['key' => 'probation_days', 'value' => '90', 'page' => 1, 'quote' => 'فترة التجربة 90 يوماً'],
        ],
        'allowances' => [],
        'currency' => 'SAR',
        'summary' => 'This is a fixed-term employment contract for an accountant.',
    ], 18000, 2000, 0.021);
}

it('classifies from the first pages only, then analyzes the full text and returns the result', function () {
    $this->ai->shouldReceive('classify')->once()
        ->withArgs(fn ($document, $pages) => array_keys($pages) === [1, 2, 3])
        ->andReturn(classification());
    $this->ai->shouldReceive('extract')->once()
        ->withArgs(fn ($document, $pages, $language) => array_keys($pages) === [1, 2, 3, 4] && $language === 'en')
        ->andReturn(extraction());

    ClassifyDocument::dispatch($this->document, 'en');

    $this->document->refresh();
    expect($this->document->status)->toBe(DocumentStatus::READY)
        ->and($this->document->status_detail)->toBeNull()
        ->and($this->document->document_type)->toBe(DocumentType::EMPLOYMENT_CONTRACT)
        ->and($this->document->processing_finished_at)->not->toBeNull();

    $analysis = $this->document->analyses()->sole();
    expect($analysis->status)->toBe(AnalysisStatus::SUCCEEDED)
        ->and($analysis->prompt_version)->toBe('v1')
        ->and($analysis->schema_version)->toBe('1.0')
        ->and($analysis->input_tokens)->toBe(19000)
        ->and((float) $analysis->cost_usd)->toBe(0.022)
        ->and($analysis->extractedTerms)->toHaveCount(count(TermCatalog::keys()))
        ->and(data_get($analysis->result, 'compensation.basic_salary.page'))->toBe(2);

    Sanctum::actingAs($this->document->user);
    $response = $this->getJson("/api/v1/documents/{$this->document->id}")->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('analysis.summary_language', 'en');

    $terms = collect($response->json('analysis.terms'))->keyBy('key');
    expect($terms['compensation.basic_salary'])->toEqual([
        'key' => 'compensation.basic_salary', 'value' => 8000, 'unit' => 'SAR',
        'found' => true, 'page' => 2, 'quote' => 'الراتب الأساسي 8000 ريال',
    ])
        // The model invented this quote, so the value is not shown.
        ->and($terms['probation_days'])->toBe(['key' => 'probation_days', 'found' => false])
        // The stated total is kept, and the difference becomes a finding in the summary language.
        ->and($terms['compensation.total_monthly']['value'])->toBe(12000);

    expect($response->json('analysis.findings.0'))->toMatchArray([
        'category' => 'salary_mismatch', 'severity' => 'high', 'title' => 'Salary does not add up', 'page' => 2,
    ])
        ->and($response->json('analysis.findings.0.explanation'))->toContain('10,000')->toContain('12,000');
});

it('rejects a document that is not a job offer or an employment contract', function () {
    $this->ai->shouldReceive('classify')->once()->andReturn(classification('other'));
    $this->ai->shouldNotReceive('extract');

    ClassifyDocument::dispatch($this->document);

    $this->document->refresh();
    expect($this->document->status)->toBe(DocumentStatus::REJECTED)
        ->and($this->document->status_detail)->toBe('not_employment_document')
        ->and($this->document->latestAnalysis)->toBeNull();
});

// COMPLIANCE: DATA-05. A document that is not a job offer or a contract (an ID card, a passport...)
// is not kept: its file and everything read from it go at once, and only the status row stays, without
// the file name, so the frontend can still show the reason. That row goes with the next purge (24 hours).
it('deletes the file and every record of a rejected document at once, keeping only its status', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put($this->document->storage_key, 'pdf');
    $this->document->update(['original_filename' => 'هوية سارة خالد.pdf', 'expires_at' => now()->addDays(30)]);
    $this->ai->shouldReceive('classify')->once()->andReturn(classification('other'));

    ClassifyDocument::dispatch($this->document);

    $this->document->refresh();
    Storage::disk('s3')->assertMissing($this->document->storage_key);
    expect($this->document->status)->toBe(DocumentStatus::REJECTED)
        ->and($this->document->status_detail)->toBe('not_employment_document')
        ->and($this->document->original_filename)->toBe('')
        ->and($this->document->expires_at->lessThanOrEqualTo(now()->addHours(24)))->toBeTrue()
        ->and(DocumentPage::query()->where('document_id', $this->document->id)->count())->toBe(0)
        ->and(Analysis::query()->where('document_id', $this->document->id)->count())->toBe(0);

    $log = DeletionLog::query()->sole();
    expect($log->data_category)->toBe(DeletedDataCategory::DOCUMENT_CONTENT)
        ->and($log->reason)->toBe(DeletionReason::DOCUMENT_REJECTED)
        ->and($log->document_id)->toBe($this->document->id)
        ->and($log->file_deleted)->toBeTrue();

    Sanctum::actingAs($this->document->user);
    $this->getJson("/api/v1/documents/{$this->document->id}/status")->assertOk()
        ->assertJsonPath('status', 'rejected')
        ->assertJsonPath('status_detail', 'not_employment_document');
});

it('keeps the rejected document unchanged when its file cannot be deleted, so the purge tries again', function (bool $kept) {
    // A kept document (COMPLIANCE: RET-03) has no expiry, and gets one so the purge finds it.
    $this->document->update(['expires_at' => $kept ? null : now()->addDays(30)]);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->andReturn(true);
    $disk->shouldReceive('delete')->andReturn(false);
    Storage::shouldReceive('disk')->with('s3')->andReturn($disk);
    $this->ai->shouldReceive('classify')->once()->andReturn(classification('other'));

    ClassifyDocument::dispatch($this->document);

    $this->document->refresh();
    expect($this->document->status)->toBe(DocumentStatus::REJECTED)
        ->and($this->document->expires_at)->not->toBeNull()
        ->and(DocumentPage::query()->where('document_id', $this->document->id)->count())->toBe(4)
        ->and(DeletionLog::query()->count())->toBe(0);
})->with(['usual expiry' => false, 'kept' => true]);

it('retries once on invalid output and continues', function () {
    $this->ai->shouldReceive('classify')->twice()->andReturn(new AIResult(['document_type' => 'cv']), classification());
    $this->ai->shouldReceive('extract')->twice()->andReturn(new AIResult([]), extraction());

    ClassifyDocument::dispatch($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY);
});

it('fails with analysis_failed when the output is invalid twice, and keeps the cost', function () {
    $this->ai->shouldReceive('classify')->andReturn(classification());
    $this->ai->shouldReceive('extract')->twice()->andReturn(extraction(['summary' => '']));

    ClassifyDocument::dispatch($this->document);

    $this->document->refresh();
    $analysis = $this->document->analyses()->sole();
    expect($this->document->status)->toBe(DocumentStatus::FAILED)
        ->and($this->document->status_detail)->toBe('analysis_failed')
        ->and($analysis->status)->toBe(AnalysisStatus::FAILED)
        ->and($analysis->error_code)->toBe('invalid_ai_output')
        ->and((float) $analysis->cost_usd)->toBe(0.043)
        ->and($analysis->extractedTerms)->toHaveCount(0);
});

it('pauses in its stage when the budget is reached, then finishes the same analysis', function () {
    $this->ai->shouldReceive('classify')->once()->andReturn(classification());
    $this->ai->shouldReceive('extract')->once()->andThrow(new AiBudgetReachedException);

    ClassifyDocument::dispatch($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::ANALYZING)
        ->and($this->document->status_detail)->toBe('ai_budget_reached');

    $this->ai->shouldReceive('extract')->once()->andReturn(extraction());
    $this->artisan('documents:resume-paused')->assertSuccessful();

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY)
        ->and((float) $this->document->analyses()->sole()->cost_usd)->toBe(0.022);
});

it('leaves a temporary provider problem to the queue, and fails after the last try', function () {
    $this->ai->shouldReceive('classify')->andThrow(new AiUnavailableException('down'));
    $job = new ClassifyDocument($this->document);

    expect(fn () => $job->handle($this->ai))->toThrow(AiUnavailableException::class)
        ->and($this->document->refresh()->status)->toBe(DocumentStatus::CLASSIFYING);

    $job->failed(new AiUnavailableException('down'));

    expect($this->document->refresh()->status_detail)->toBe('analysis_failed')
        ->and($this->document->analyses()->sole()->error_code)->toBe('ai_unavailable');
});

it('fails at once when the provider refuses the request', function () {
    $this->ai->shouldReceive('classify')->once()->andThrow(new AiRequestException('no key'));

    ClassifyDocument::dispatch($this->document);

    expect($this->document->refresh()->status_detail)->toBe('analysis_failed');
});

it('does not run a finished step again', function () {
    $this->ai->shouldNotReceive('classify');
    $this->ai->shouldNotReceive('extract');
    $this->document->update(['status' => DocumentStatus::READY]);

    ClassifyDocument::dispatch($this->document);
    AnalyzeDocument::dispatch($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY);
});

it('keeps the AI job timeout below the queue retry_after', function () {
    expect((new ClassifyDocument($this->document))->timeout)->toBeLessThan(config('queue.connections.redis.retry_after'));
});

it('writes the summary in the interface language at upload, also after a budget pause in ClassifyDocument', function () {
    Storage::fake('s3');
    $this->mock(VirusScanner::class)->shouldReceive('isSafe')->andReturn(true);
    $this->ai->shouldReceive('classify')->once()->andThrow(new AiBudgetReachedException);
    // The account is Arabic, so English can only come from the upload request.
    Sanctum::actingAs(User::factory()->create(['locale' => 'ar']));
    $path = base_path('tests/Fixtures/sample_contract_arabic.pdf');

    $id = $this->post('/api/v1/documents', [
        'file' => new UploadedFile($path, 'contract.pdf', 'application/pdf', null, true),
    ], ['Accept' => 'application/json', 'Accept-Language' => 'en'])->assertStatus(202)->json('id');

    $document = Document::findOrFail($id);
    expect($document->status)->toBe(DocumentStatus::CLASSIFYING)
        ->and($document->status_detail)->toBe('ai_budget_reached')
        ->and($document->analyses()->sole()->summary_language)->toBe('en');

    app()->setLocale('ar');
    $this->ai->shouldReceive('classify')->once()->andReturn(classification());
    $this->ai->shouldReceive('extract')->once()
        ->withArgs(fn ($document, $pages, $language) => $language === 'en')
        ->andReturn(extraction());
    $this->artisan('documents:resume-paused')->assertSuccessful();

    expect($document->refresh()->status)->toBe(DocumentStatus::READY)
        ->and($document->analyses()->sole()->summary_language)->toBe('en');
});

it('uses the language of the account, else Arabic, when the upload language is not known', function (?string $locale, string $expected) {
    $this->document->update(['user_id' => $locale === null ? null : User::factory()->create(['locale' => $locale])->id]);
    $this->ai->shouldReceive('classify')->once()->andThrow(new AiBudgetReachedException);

    ClassifyDocument::dispatch($this->document->refresh());

    expect($this->document->analyses()->sole()->summary_language)->toBe($expected);
})->with([
    'English account' => ['en', 'en'],
    'guest' => [null, 'ar'],
]);
