<?php

namespace App\Enums;

/**
 * What a person did with personal data (COMPLIANCE: SEC-04).
 */
enum AuditAction: string
{
    case VIEW = 'view';
    case EXPORT = 'export';
    case UPDATE = 'update';
    case DELETE = 'delete';
}
