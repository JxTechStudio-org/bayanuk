<?php

use App\Enums\AiTask;
use App\Enums\AnalysisStatus;
use App\Models\Analysis;
use App\Models\Document;
use App\Models\UsageEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows the cost per Riyadh day and task, and the average cost of an analysis', function () {
    $this->travelTo('2026-12-09 12:00:00');
    $event = fn (string $at, ?AiTask $task, float $cost, string $event = 'analysis') => UsageEvent::create([
        'event' => $event, 'task' => $task, 'input_tokens' => 1000, 'output_tokens' => 100, 'cost_usd' => $cost, 'created_at' => $at,
    ]);

    $event('2026-12-09 08:00:00', AiTask::EXTRACT, 0.02);
    $event('2026-12-09 09:00:00', AiTask::EXTRACT, 0.01);
    $event('2026-12-09 09:30:00', AiTask::CHAT, 0.001, 'chat_question');
    // 22:30 UTC on the 8th is already the 9th in Riyadh.
    $event('2026-12-08 22:30:00', AiTask::CLASSIFY, 0.002);
    $event('2026-12-08 10:00:00', AiTask::CLASSIFY, 0.005);
    $event('2026-12-09 10:00:00', null, 0.0, 'upload');
    // Older than the report.
    $event('2026-11-01 10:00:00', AiTask::EXTRACT, 1.0);

    Analysis::factory()->for(Document::factory())->create(['status' => AnalysisStatus::SUCCEEDED, 'cost_usd' => 0.03]);
    Analysis::factory()->for(Document::factory())->create(['status' => AnalysisStatus::SUCCEEDED, 'cost_usd' => 0.01]);
    Analysis::factory()->for(Document::factory())->create(['status' => AnalysisStatus::FAILED, 'cost_usd' => 0.5]);

    $this->artisan('bayanuk:usage-report', ['--days' => 2])
        ->expectsTable(['Day', 'Task', 'Calls', 'Input tokens', 'Output tokens', 'Cost (USD)'], [
            ['2026-12-08', 'classify', 1, '1,000', '100', '$0.0050'],
            ['2026-12-09', 'chat', 1, '1,000', '100', '$0.0010'],
            ['2026-12-09', 'classify', 1, '1,000', '100', '$0.0020'],
            ['2026-12-09', 'extract', 2, '2,000', '200', '$0.0300'],
        ])
        ->expectsOutput('2026-12-09: $0.0330 of the $2.0000 daily budget')
        ->expectsTable(['', 'Count', 'Average (USD)', 'Highest (USD)'], [
            ['Analysis', 2, '$0.0200', '$0.0300'],
            ['Chat answer', 0, '$0.0000', '$0.0000'],
        ])
        ->assertSuccessful();
});
