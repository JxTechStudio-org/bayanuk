<?php

namespace App\Console\Commands;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestType;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Records a rights request that arrived by email. The address is only used to find the account and is
 * never stored: without an account, the request has no user (a guest). How to use it:
 * docs/compliance/rights-requests.md. COMPLIANCE: RGT-02 (30 days), RGT-04 (every request logged).
 */
class RecordRightsRequest extends Command
{
    protected $signature = 'requests:record
        {type : export, access, correct, delete or withdraw_consent}
        {--email= : The address the request came from, to find the account}
        {--received= : The day the email arrived in Riyadh time (YYYY-MM-DD), today by default}';

    protected $description = 'Record a data rights request received by email';

    public function handle(): int
    {
        $type = DataSubjectRequestType::tryFrom((string) $this->argument('type'));

        if ($type === null) {
            $this->error('Unknown type. Use one of: '.implode(', ', array_column(DataSubjectRequestType::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $receivedAt = $this->receivedAt();

        if ($receivedAt === null) {
            $this->error('--received must be a past date or today, as YYYY-MM-DD.');

            return self::FAILURE;
        }

        $user = User::findByEmail((string) $this->option('email'));

        $request = DataSubjectRequest::create([
            'user_id' => $user?->id,
            'type' => $type,
            'channel' => DataSubjectRequestChannel::EMAIL,
            'received_at' => $receivedAt,
            'due_at' => $receivedAt->copy()->addDays(DataSubjectRequest::DUE_DAYS),
        ]);

        $this->info("Recorded {$request->id}, due {$request->due_at->timezone('Asia/Riyadh')->toDateString()}.");
        $this->line($user === null
            ? 'No account was found: recorded without a user.'
            : 'An account was found. Before acting, write to the account email and run requests:verify with the address that replies.');

        return self::SUCCESS;
    }

    private function receivedAt(): ?Carbon
    {
        $date = $this->option('received');

        if ($date === null) {
            return now();
        }

        if (! Carbon::hasFormat($date, 'Y-m-d')) {
            return null;
        }

        $receivedAt = Carbon::createFromFormat('!Y-m-d', $date, 'Asia/Riyadh');

        // A day that does not exist, such as 2026-02-31, becomes another day: refused.
        if ($receivedAt === null || $receivedAt->toDateString() !== $date || $receivedAt->isFuture()) {
            return null;
        }

        return $receivedAt->utc();
    }
}
