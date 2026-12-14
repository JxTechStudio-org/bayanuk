<?php

namespace App\Services\AI\Exceptions;

use RuntimeException;

/**
 * The daily AI budget is reached, so no call was made. The document pauses; it does not fail.
 */
class AiBudgetReachedException extends RuntimeException {}
