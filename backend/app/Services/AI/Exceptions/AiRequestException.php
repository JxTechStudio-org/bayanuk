<?php

namespace App\Services\AI\Exceptions;

use RuntimeException;

/**
 * The provider refused the request (missing or wrong key, bad request). Trying again would not help.
 */
class AiRequestException extends RuntimeException {}
