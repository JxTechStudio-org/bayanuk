<?php

namespace App\Services\Privacy;

/**
 * Turns an IP address into an HMAC with the secret app key. A plain SHA-256 of an IP can be
 * reversed by hashing every possible address, an HMAC cannot without the key.
 * COMPLIANCE: RET-06 (a pseudonym, with its key kept apart from the data).
 */
final class IpHasher
{
    public static function hash(?string $ip): ?string
    {
        return $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
