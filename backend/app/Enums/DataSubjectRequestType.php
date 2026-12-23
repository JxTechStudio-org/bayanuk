<?php

namespace App\Enums;

/**
 * Requests a user makes about their own data (COMPLIANCE: RGT-01, RGT-04).
 */
enum DataSubjectRequestType: string
{
    case EXPORT = 'export';
    case DELETE = 'delete';
    case WITHDRAW_CONSENT = 'withdraw_consent';

    // By email only: in the app, the user sees their data and corrects it with PATCH /me.
    case ACCESS = 'access';
    case CORRECT = 'correct';
}
