<?php

namespace App\Services\AI;

/**
 * The decoded JSON of one AI call with its usage. The data is not validated yet.
 */
final readonly class AIResult
{
    /**
     * @param  array<mixed>  $data
     */
    public function __construct(
        public array $data,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public float $costUsd = 0.0,
    ) {}
}
