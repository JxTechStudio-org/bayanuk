<?php

namespace App\Console\Commands;

use App\Models\DataSubjectRequest;
use Illuminate\Console\Command;

/**
 * Closes an email request once it is answered. One that was never verified can only be closed as not
 * carried out (no account, or no reply): its verified_at stays null.
 * COMPLIANCE: RGT-03, RGT-04 (the date of the answer).
 */
class CloseRightsRequest extends Command
{
    protected $signature = 'requests:close
        {id : The id of the request}
        {--not-carried-out : The person was answered, and nothing was done on any data}';

    protected $description = 'Close an email rights request that was answered';

    public function handle(): int
    {
        $request = DataSubjectRequest::findOpenEmailRequest((string) $this->argument('id'));

        if ($request === null) {
            $this->error('No open email request has this id.');

            return self::FAILURE;
        }

        if ($request->verified_at === null && ! $this->option('not-carried-out')) {
            $this->error('Not verified yet: run requests:verify first, or close it with --not-carried-out.');

            return self::FAILURE;
        }

        $request->update(['closed_at' => now()]);
        $this->info('Closed.');

        return self::SUCCESS;
    }
}
