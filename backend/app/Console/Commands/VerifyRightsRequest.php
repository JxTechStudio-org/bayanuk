<?php

namespace App\Console\Commands;

use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Marks an email request as verified, once its owner replied from the email of the account. Nothing is
 * carried out before that. COMPLIANCE: RGT-03 (Jana, 2026-12-22).
 */
class VerifyRightsRequest extends Command
{
    protected $signature = 'requests:verify
        {id : The id of the request}
        {email : The address the reply came from}';

    protected $description = 'Verify an email rights request with the address that replied';

    public function handle(): int
    {
        $request = DataSubjectRequest::findOpenEmailRequest((string) $this->argument('id'));

        if ($request === null) {
            $this->error('No open email request has this id.');

            return self::FAILURE;
        }

        $user = User::findByEmail((string) $this->argument('email'));

        // A request already linked to an account is only verified by that account's own email.
        if ($user === null || ($request->user_id !== null && $request->user_id !== $user->id)) {
            $this->error('Not verified: the reply did not come from the email of the account. Do not carry out the request.');

            return self::FAILURE;
        }

        $request->update(['user_id' => $user->id, 'verified_at' => now()]);
        $this->info('Verified. Carry out the request, then run requests:close.');

        return self::SUCCESS;
    }
}
