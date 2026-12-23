<?php

use App\Console\Commands\PurgeExpiredDocuments;
use App\Console\Commands\PurgeExpiredRecords;
use App\Console\Commands\PurgeInactiveDocuments;
use App\Console\Commands\ResumePausedDocuments;
use App\Console\Commands\WarnInactiveUsers;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(PurgeExpiredDocuments::class)->hourly();
// COMPLIANCE: RET-02. Sign-in links, usage events, logs and requests past their retention period.
Schedule::command(PurgeExpiredRecords::class)->dailyAt('03:00')->timezone('Asia/Riyadh');
// COMPLIANCE: RET-03. Kept documents of users who did not open their account for a year,
// and the email that warns them 30 days before. Sent in the morning, not at night.
Schedule::command(PurgeInactiveDocuments::class)->dailyAt('03:00')->timezone('Asia/Riyadh');
Schedule::command(WarnInactiveUsers::class)->dailyAt('09:00')->timezone('Asia/Riyadh');
Schedule::command(ResumePausedDocuments::class)->dailyAt('00:00')->timezone('Asia/Riyadh');
