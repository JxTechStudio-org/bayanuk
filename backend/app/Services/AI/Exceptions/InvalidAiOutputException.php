<?php

namespace App\Services\AI\Exceptions;

use RuntimeException;

/**
 * The model answered, but its output cannot be used. The call is repeated once.
 */
class InvalidAiOutputException extends RuntimeException {}
