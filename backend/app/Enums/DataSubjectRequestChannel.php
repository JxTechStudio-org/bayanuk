<?php

namespace App\Enums;

/**
 * How a rights request arrived (COMPLIANCE: RGT-04).
 */
enum DataSubjectRequestChannel: string
{
    case IN_APP = 'in_app';

    // Written to the company's email, and recorded with requests:record.
    case EMAIL = 'email';
}
