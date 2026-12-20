<?php

use App\Console\Commands\PurgeExpiredDocuments;
use App\Console\Commands\PurgeExpiredRecords;
use App\Console\Commands\ResumePausedDocuments;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(PurgeExpiredDocuments::class)->hourly();
// COMPLIANCE: RET-02. Sign-in links, usage events, logs and requests past their retention period.
Schedule::command(PurgeExpiredRecords::class)->dailyAt('03:00')->timezone('Asia/Riyadh');
Schedule::command(ResumePausedDocuments::class)->dailyAt('00:00')->timezone('Asia/Riyadh');
