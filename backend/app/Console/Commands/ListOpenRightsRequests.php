<?php

namespace App\Console\Commands;

use App\Models\DataSubjectRequest;
use Illuminate\Console\Command;

/**
 * The rights requests that wait for an answer, and how long is left, the closest deadline first.
 * COMPLIANCE: RGT-02 (answered within 30 days).
 */
class ListOpenRightsRequests extends Command
{
    protected $signature = 'requests:open';

    protected $description = 'List the open data rights requests and their deadlines';

    public function handle(): int
    {
        $requests = DataSubjectRequest::query()->whereNull('closed_at')->orderBy('due_at')->get();

        if ($requests->isEmpty()) {
            $this->info('No open requests.');

            return self::SUCCESS;
        }

        $overdue = $requests->filter(fn (DataSubjectRequest $request): bool => $request->due_at->isPast())->count();
        $this->info("{$requests->count()} open, {$overdue} overdue.");

        $this->table(
            ['Id', 'Type', 'Channel', 'Account', 'Verified', 'Received', 'Due', 'Days left'],
            $requests->map(fn (DataSubjectRequest $request): array => [
                $request->id,
                $request->type->value,
                $request->channel->value,
                $request->user_id === null ? 'no' : 'yes',
                $request->verified_at === null ? 'no' : 'yes',
                $request->received_at->timezone('Asia/Riyadh')->toDateString(),
                $request->due_at->timezone('Asia/Riyadh')->toDateString(),
                $this->timeLeft($request),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function timeLeft(DataSubjectRequest $request): string
    {
        $days = (int) floor(abs(now()->diffInDays($request->due_at)));

        return $request->due_at->isPast() ? "OVERDUE by {$days}" : (string) $days;
    }
}
