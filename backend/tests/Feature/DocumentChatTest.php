<?php

use App\Enums\DocumentStatus;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\User;
use App\Services\AI\AIResult;
use App\Services\AI\AIService;
use App\Services\AI\EmbeddingResult;
use App\Services\AI\Exceptions\AiBudgetReachedException;
use App\Services\AI\Exceptions\AiUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ai = Mockery::mock(AIService::class);
    $this->app->instance(AIService::class, $this->ai);

    $this->user = User::factory()->create();
    $this->document = Document::factory()->for($this->user)->create(['status' => DocumentStatus::READY]);
    $this->url = "/api/v1/documents/{$this->document->id}/chat";
    addChunk($this->document, 7, 'على الموظف إشعار الشركة قبل 30 يوماً من ترك العمل', direction(0));
    Sanctum::actingAs($this->user);
});

/** A vector that is only similar to itself. */
function direction(int $index): array
{
    return array_replace(array_fill(0, 1024, 0.0), [$index => 1.0]);
}

function addChunk(Document $document, int $page, string $content, array $vector, array $extra = []): DocumentChunk
{
    return DocumentChunk::factory()->for($document)->create([
        'page_number' => $page, 'chunk_index' => $page, 'content' => $content, 'embedding' => $vector, ...$extra,
    ]);
}

function embedded(array $vector): EmbeddingResult
{
    return new EmbeddingResult([$vector], 10, 0.00001);
}

function noticeAnswer(array $changes = []): AIResult
{
    return new AIResult($changes + [
        'type' => 'answer', 'answer' => 'عليك إشعار الشركة قبل 30 يومًا.',
        'citations' => [['page' => 7, 'quote' => 'إشعار الشركة قبل 30 يوماً']],
    ], 500, 60, 0.0006);
}

it('answers with a citation and keeps the history', function () {
    $this->ai->shouldReceive('embed')->once()->andReturn(embedded(direction(0)));
    $this->ai->shouldReceive('answer')->once()->andReturn(noticeAnswer());

    $this->postJson($this->url, ['question' => 'كم مدة الإشعار؟'])->assertOk()->assertExactJson([
        'answer' => 'عليك إشعار الشركة قبل 30 يومًا.',
        'citations' => [['page' => 7, 'quote' => 'إشعار الشركة قبل 30 يوماً']],
        'answer_found' => true,
        'remaining_questions' => 19,
    ]);

    $history = $this->getJson($this->url)->assertOk()->assertJsonPath('remaining_questions', 19)->json('messages');
    expect(array_column($history, 'role'))->toBe(['user', 'assistant'])
        ->and($history[0])->toMatchArray(['content' => 'كم مدة الإشعار؟', 'citations' => [], 'answer_found' => null])
        ->and($history[1]['citations'])->toBe([['page' => 7, 'quote' => 'إشعار الشركة قبل 30 يوماً']]);

    $message = ChatMessage::where('role', 'assistant')->sole();
    expect($message->input_tokens)->toBe(510)
        // The question's embedding and the answer call.
        ->and((float) $message->cost_usd)->toBe(0.00061)
        ->and($message->citations[0]['chunk_id'])->toBe($this->document->chunks()->sole()->id);
});

it('starts with an empty history', function () {
    $this->getJson($this->url)->assertOk()->assertExactJson(['messages' => [], 'remaining_questions' => 20]);
});

it('says not found without calling the model when nothing is similar, in the language of the question', function (string $question, string $language) {
    $this->ai->shouldReceive('embed')->once()->andReturn(embedded(direction(1)));
    $this->ai->shouldNotReceive('answer');

    $this->postJson($this->url, ['question' => $question])->assertOk()
        ->assertJsonPath('answer_found', false)
        ->assertJsonPath('citations', [])
        ->assertJsonPath('answer', __('chat.not_found', [], $language))
        ->assertJsonPath('remaining_questions', 19);
})->with([['ما عاصمة فرنسا؟', 'ar'], ['What is the capital of France?', 'en']]);

it('does not show an answer without a real citation', function (array $citations) {
    $this->ai->shouldReceive('embed')->andReturn(embedded(direction(0)));
    $this->ai->shouldReceive('answer')->once()->andReturn(noticeAnswer(['citations' => $citations]));

    $this->postJson($this->url, ['question' => 'كم مدة الإشعار؟'])->assertOk()
        ->assertJsonPath('answer_found', false)
        ->assertJsonPath('answer', __('chat.not_found', [], 'ar'));
})->with([
    'none' => [[]],
    'invented quote' => [[['page' => 7, 'quote' => 'إشعار الشركة قبل 90 يوماً']]],
    'wrong page' => [[['page' => 2, 'quote' => 'إشعار الشركة قبل 30 يوماً']]],
]);

it('answers a legal question with a polite boundary', function () {
    $this->ai->shouldReceive('embed')->andReturn(embedded(direction(0)));
    $this->ai->shouldReceive('answer')->once()->andReturn(noticeAnswer(['type' => 'legal', 'answer' => '', 'citations' => []]));

    $this->postJson($this->url, ['question' => 'Can I sue them?'])->assertOk()
        ->assertJsonPath('answer', __('chat.legal', [], 'en'));
});

it('searches only in the chunks of this document, and adds chunks that share its words', function () {
    foreach (range(10, 14) as $page) {
        addChunk($this->document, $page, 'نص عام', direction(0));
    }
    addChunk($this->document, 20, 'مكافأة سنوية قدرها 4500 ريال', direction(5));
    addChunk($this->document, 21, 'نص لا علاقة له', direction(5));
    addChunk($this->document, 22, 'مكافأة 4500', direction(0), ['embedding_model' => 'old-model']);
    addChunk(Document::factory()->create(), 1, 'مكافأة 4500 في مستند آخر', direction(0));

    $this->ai->shouldReceive('embed')->andReturn(embedded(direction(0)));
    $this->ai->shouldReceive('answer')->once()
        ->withArgs(fn ($document, $question, $chunks) => array_column($chunks, 'page') === [7, 10, 11, 12, 13, 14, 20])
        ->andReturn(noticeAnswer());

    $this->postJson($this->url, ['question' => 'متى أستلم مبلغ 4500؟'])->assertOk();
});

it('masks personal identifiers before the question is sent or saved', function () {
    $this->ai->shouldReceive('embed')->once()
        ->withArgs(fn ($document, $texts) => ! str_contains($texts[0], '1012345678'))
        ->andReturn(embedded(direction(1)));

    $this->postJson($this->url, ['question' => 'هل رقم هويتي 1012345678 مكتوب؟'])->assertOk();

    expect(ChatMessage::where('role', 'user')->sole()->content)->toContain('[NATIONAL_ID]');
});

it('stops at the question limit without an AI call', function () {
    ChatSession::factory()->for($this->document)->create(['question_count' => 20]);
    $this->ai->shouldNotReceive('embed');

    $this->postJson($this->url, ['question' => 'سؤال'])->assertStatus(429)->assertJsonPath('error.code', 'question_limit_reached');
    $this->getJson($this->url)->assertJsonPath('remaining_questions', 0);
});

it('does not count a question that got no answer', function (Throwable $error, int $status, string $code) {
    $this->ai->shouldReceive('embed')->once()->andThrow($error);

    $this->postJson($this->url, ['question' => 'سؤال'])->assertStatus($status)->assertJsonPath('error.code', $code);
    $this->getJson($this->url)->assertExactJson(['messages' => [], 'remaining_questions' => 20]);
})->with([
    'budget' => [new AiBudgetReachedException, 429, 'ai_budget_reached'],
    'provider down' => [new AiUnavailableException('down'), 500, 'server_error'],
]);

it('does not count a question with an unusable answer', function () {
    $this->ai->shouldReceive('embed')->andReturn(embedded(direction(0)));
    $this->ai->shouldReceive('answer')->once()->andReturn(new AIResult([]));

    $this->postJson($this->url, ['question' => 'سؤال'])->assertStatus(500);
    $this->getJson($this->url)->assertJsonPath('remaining_questions', 20);
});

it('has no chat before the document is ready or when indexing failed', function (Closure $change) {
    $change($this->document);
    $this->ai->shouldNotReceive('embed');

    $this->postJson($this->url, ['question' => 'سؤال'])->assertStatus(409)->assertJsonPath('error.code', 'chat_unavailable');
})->with([
    'still processing' => [fn (Document $document) => $document->update(['status' => DocumentStatus::INDEXING])],
    'no chunks' => [fn (Document $document) => $document->chunks()->delete()],
]);

it('checks the question', function (mixed $question) {
    $this->postJson($this->url, ['question' => $question])->assertStatus(422)->assertJsonPath('error.code', 'validation_error');
})->with(['empty' => '  ', 'too long' => str_repeat('a', 501)]);

it('hides the chat from another user and after the document expires', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->getJson($this->url)->assertStatus(404)->assertJsonPath('error.code', 'document_not_found');
    $this->postJson($this->url, ['question' => 'سؤال'])->assertStatus(404);

    Sanctum::actingAs($this->user);
    $this->document->update(['expires_at' => now()->subMinute()]);
    $this->getJson($this->url)->assertStatus(410)->assertJsonPath('error.code', 'document_expired');
});

it('gives a guest 3 questions, and the rest of 20 after sign-in', function () {
    $this->app['auth']->forgetGuards();
    $token = $this->postJson('/api/v1/guest-token')->json('token');
    $this->document->update(['user_id' => null, 'guest_token_hash' => hash('sha256', $token)]);
    $this->ai->shouldReceive('embed')->times(3)->andReturn(embedded(direction(1)));
    $headers = ['X-Guest-Token' => $token];

    foreach ([2, 1, 0] as $remaining) {
        $this->postJson($this->url, ['question' => 'سؤال'], $headers)->assertOk()->assertJsonPath('remaining_questions', $remaining);
    }
    $this->postJson($this->url, ['question' => 'سؤال'], $headers)->assertStatus(429);

    $this->document->update(['user_id' => $this->user->id, 'guest_token_hash' => null]);
    Sanctum::actingAs($this->user);
    $this->getJson($this->url)->assertOk()->assertJsonPath('remaining_questions', 17);
});
