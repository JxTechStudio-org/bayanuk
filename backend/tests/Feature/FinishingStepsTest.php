<?php

use App\Enums\AnalysisStatus;
use App\Enums\DocumentStatus;
use App\Jobs\Pipeline\DetectFindings;
use App\Jobs\Pipeline\FinishingSteps;
use App\Jobs\Pipeline\IndexChunks;
use App\Models\Analysis;
use App\Models\Document;
use App\Models\DocumentPage;
use App\Services\AI\AIResult;
use App\Services\AI\AIService;
use App\Services\AI\EmbeddingResult;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiRequestException;
use App\Services\AI\Exceptions\AiUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ai = Mockery::mock(AIService::class);
    $this->app->instance(AIService::class, $this->ai);

    $this->document = Document::factory()->create(['status' => DocumentStatus::INDEXING, 'processing_finished_at' => null]);
    $this->analysis = Analysis::factory()->for($this->document)->create([
        'status' => AnalysisStatus::RUNNING, 'summary_language' => 'en', 'result' => [],
        'input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0,
    ]);
    $this->analysis->extractedTerms()->create([
        'key' => 'non_compete.exists', 'found' => true, 'value_text' => 'yes', 'page_number' => 1, 'source_quote' => 'لا يجوز العمل لدى منافس',
    ]);
    foreach (['لا يجوز العمل لدى منافس', 'يحق للشركة نقل الموظف إلى أي مدينة دون موافقته'] as $index => $text) {
        DocumentPage::factory()->for($this->document)->create(['page_number' => $index + 1, 'text' => $text, 'char_count' => mb_strlen($text)]);
    }
});

function transferClause(): AIResult
{
    return new AIResult(['clauses' => [
        ['category' => 'one_sided_change', 'page' => 2, 'quote' => 'نقل الموظف إلى أي مدينة دون موافقته'],
    ]], 900, 100, 0.001);
}

function vectors(int $count): EmbeddingResult
{
    return new EmbeddingResult(array_fill(0, $count, array_fill(0, 1024, 0.1)), 40, 0.002);
}

it('runs both steps in one parallel batch', function () {
    Bus::fake();

    FinishingSteps::start($this->document);

    Bus::assertBatched(fn ($batch) => $batch->jobs->map(fn ($job) => $job::class)->all() === [DetectFindings::class, IndexChunks::class]);
});

it('saves the findings and the chunks, then marks the document ready', function () {
    // The rules already found the non-compete, so the AI is only asked about the rest.
    $this->ai->shouldReceive('detectClauses')->once()
        ->withArgs(fn ($document, $chunks, $categories) => array_column($chunks, 'page') === [2] && $categories === ['penalties', 'one_sided_change'])
        ->andReturn(transferClause());
    $this->ai->shouldReceive('embed')->once()->andReturn(vectors(2));

    FinishingSteps::start($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY)
        ->and($this->document->processing_finished_at)->not->toBeNull()
        ->and($this->document->chunks()->orderBy('chunk_index')->pluck('page_number')->all())->toBe([1, 2])
        ->and((float) $this->analysis->refresh()->cost_usd)->toBe(0.003)
        ->and($this->analysis->input_tokens)->toBe(940);

    Sanctum::actingAs($this->document->user);
    $findings = $this->getJson("/api/v1/documents/{$this->document->id}")->assertOk()->json('analysis.findings');

    // No salary in this document, so that comes first.
    expect(array_column($findings, 'category'))->toBe(['missing_info', 'non_compete', 'one_sided_change', 'missing_info'])
        ->and(array_column($findings, 'severity'))->toBe(['high', 'attention', 'attention', 'info'])
        ->and($findings[2])->toMatchArray(['title' => 'The employer may change terms', 'page' => 2]);
});

it('hides the analysis until both steps are done', function () {
    Sanctum::actingAs($this->document->user);

    $this->getJson("/api/v1/documents/{$this->document->id}")->assertOk()->assertJsonPath('analysis', null);
});

it('makes no AI check when no page has a related word', function () {
    $this->document->pages()->update(['text' => 'الراتب الأساسي 8000 ريال']);
    $this->ai->shouldNotReceive('detectClauses');
    $this->ai->shouldReceive('embed')->once()->andReturn(vectors(2));

    FinishingSteps::start($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY);
});

it('still becomes ready with the rule findings when both AI calls are refused', function () {
    $this->ai->shouldReceive('detectClauses')->once()->andThrow(new AiRequestException('no key'));
    $this->ai->shouldReceive('embed')->once()->andThrow(new AiRequestException('no key'));

    FinishingSteps::start($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY)
        ->and($this->document->status_detail)->toBeNull()
        ->and($this->document->chunks()->count())->toBe(0)
        ->and($this->analysis->findings()->pluck('rule_id'))->toContain('non_compete');
});

it('leaves a temporary provider problem to the queue, and never fails the document', function () {
    $this->ai->shouldReceive('embed')->once()->andThrow(new AiUnavailableException('down'));
    $job = new IndexChunks($this->document);

    expect(fn () => $job->handle($this->ai))->toThrow(AiUnavailableException::class);
    $job->failed(new AiUnavailableException('down'));

    expect($this->document->refresh()->status)->toBe(DocumentStatus::INDEXING)
        ->and($this->analysis->refresh()->status)->toBe(AnalysisStatus::RUNNING);
});

it('pauses when the budget is reached in either step, then finishes', function (string $paused) {
    $this->ai->shouldReceive('detectClauses')->andReturn(transferClause())->byDefault();
    $this->ai->shouldReceive('embed')->andReturn(vectors(2))->byDefault();
    $this->ai->shouldReceive($paused)->once()->andThrow(new AiBudgetReachedException);

    FinishingSteps::start($this->document);

    expect($this->document->refresh()->status)->toBe(DocumentStatus::INDEXING)
        ->and($this->document->status_detail)->toBe('ai_budget_reached');

    $this->ai->shouldReceive($paused)->once()->andReturn($paused === 'embed' ? vectors(2) : transferClause());
    $this->artisan('documents:resume-paused')->assertSuccessful();

    expect($this->document->refresh()->status)->toBe(DocumentStatus::READY)
        ->and($this->document->status_detail)->toBeNull()
        ->and($this->document->chunks()->count())->toBe(2)
        ->and($this->analysis->findings()->count())->toBe(4);
})->with(['detectClauses', 'embed']);
