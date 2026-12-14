<?php

namespace App\Services\AI\Exceptions;

use RuntimeException;

/**
 * A temporary provider problem (rate limit, outage, timeout). The queue tries the job again later.
 */
class AiUnavailableException extends RuntimeException {}
