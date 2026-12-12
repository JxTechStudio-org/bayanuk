<?php

namespace App\Console\Commands;

use App\Enums\AnalysisStatus;
use App\Models\Analysis;
use App\Models\ChatMessage;
use App\Models\UsageEvent;
use App\Services\AI\BudgetGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * AI cost per day and per task, and the average cost of one analysis and one chat answer
 * (Technical Plan sections 6.5 and 11). Days are in Riyadh time, like the daily budget.
 *
 * usage_events stays after documents are deleted. analyses and chat_messages are deleted with their
 * document, so their averages only cover documents that still exist.
 */
class UsageReport extends Command
{
    protected $signature = 'bayanuk:usage-report {--days=7 : How many days, today included}';

    protected $description = 'Show the AI cost per day and per task, and the average cost of an analysis and a chat answer';

    public function handle(BudgetGuard $budget): int
    {
        $days = max(1, (int) $this->option('days'));
        $from = CarbonImmutable::now('Asia/Riyadh')->startOfDay()->subDays($days - 1);

        $rows = UsageEvent::query()
            ->where('created_at', '>=', $from->utc())
            ->where('event', '<>', 'upload')
            ->selectRaw("to_char(created_at at time zone 'Asia/Riyadh', 'YYYY-MM-DD') as day")
            ->selectRaw("coalesce(task, '-') as task_name, count(*) as calls")
            ->selectRaw('sum(input_tokens) as input, sum(output_tokens) as output, sum(cost_usd) as cost')
            ->groupBy('day', 'task_name')
            ->orderBy('day')
            ->orderBy('task_name')
            ->toBase()
            ->get();

        $this->info("AI cost per day and task, last {$days} day(s), Riyadh time. \"-\" is an event saved before tasks were recorded.");
        $this->table(
            ['Day', 'Task', 'Calls', 'Input tokens', 'Output tokens', 'Cost (USD)'],
            $rows->map(fn (object $row): array => [
                $row->day, $row->task_name, $row->calls, number_format((int) $row->input), number_format((int) $row->output), $this->usd((float) $row->cost),
            ])->all(),
        );

        foreach ($rows->groupBy('day') as $day => $dayRows) {
            $this->line(sprintf('%s: %s of the %s daily budget', $day, $this->usd((float) $dayRows->sum('cost')), $this->usd($budget->getDailyBudget())));
        }

        $analyses = Analysis::query()->where('status', AnalysisStatus::SUCCEEDED)->where('created_at', '>=', $from->utc())->toBase();
        $answers = ChatMessage::query()->where('role', 'assistant')->where('created_at', '>=', $from->utc())->toBase();

        $this->newLine();
        $this->table(['', 'Count', 'Average (USD)', 'Highest (USD)'], [
            ['Analysis', (clone $analyses)->count(), $this->usd((float) (clone $analyses)->avg('cost_usd')), $this->usd((float) (clone $analyses)->max('cost_usd'))],
            ['Chat answer', (clone $answers)->count(), $this->usd((float) (clone $answers)->avg('cost_usd')), $this->usd((float) (clone $answers)->max('cost_usd'))],
        ]);
        $this->line('An analysis includes classification, extraction, attention points and indexing. The OCR of scanned pages is counted per day above only.');

        return self::SUCCESS;
    }

    private function usd(float $amount): string
    {
        return '$'.number_format($amount, 4);
    }
}
