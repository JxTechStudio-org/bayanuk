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
}
