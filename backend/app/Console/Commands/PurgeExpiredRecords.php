<?php

namespace App\Console\Commands;

use App\Enums\DeletedDataCategory;
use App\Enums\DeletionReason;
use App\Models\AccountDeletionCode;
use App\Models\AuditLog;
use App\Models\DataSubjectRequest;
use App\Models\DeletionLog;
use App\Models\LoginToken;
use App\Models\UsageEvent;
use App\Services\Privacy\DeletionLogger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Deletes the records whose retention period has ended, and logs each category it deleted.
 * Documents have their own hourly command (documents:purge-expired).
 * COMPLIANCE: RET-01 (periods in config/bayanuk.php retention), RET-02 (automated), RET-05 (logged).
 */
class PurgeExpiredRecords extends Command
{
    protected $signature = 'records:purge-expired';

    protected $description = 'Delete sign-in links, usage events, logs and requests whose retention period has ended';

    public function handle(DeletionLogger $deletions): int
    {
        $retention = config('bayanuk.retention');
        $now = now();

        // The deletion logs are purged first, so the rows this run writes are never part of it.
        $purges = [
            [DeletedDataCategory::DELETION_LOGS, DeletionLog::query()->where('deleted_at', '<', $now->copy()->subYears((int) $retention['deletion_log_years']))],
            [DeletedDataCategory::LOGIN_TOKENS, LoginToken::query()->where('expires_at', '<', $now->copy()->subDays((int) $retention['login_token_days']))],
            [DeletedDataCategory::ACCOUNT_DELETION_CODES, AccountDeletionCode::query()->where('expires_at', '<', $now->copy()->subDays((int) $retention['login_token_days']))],
            [DeletedDataCategory::USAGE_EVENTS, UsageEvent::query()->where('created_at', '<', $now->copy()->subDays((int) $retention['usage_event_days']))],
            [DeletedDataCategory::DATA_SUBJECT_REQUESTS, DataSubjectRequest::query()->where('received_at', '<', $now->copy()->subYears((int) $retention['data_subject_request_years']))],
            [DeletedDataCategory::AUDIT_LOGS, AuditLog::query()->where('created_at', '<', $now->copy()->subDays((int) $retention['audit_log_days']))],
        ];

        foreach ($purges as [$category, $query]) {
            /** @var Builder<Model> $query */
            $count = $query->delete();
            $deletions->record($category, DeletionReason::RETENTION_EXPIRED, count: (int) $count);

            $this->info("{$category->value}: {$count} deleted.");
        }

        return Command::SUCCESS;
    }
}
