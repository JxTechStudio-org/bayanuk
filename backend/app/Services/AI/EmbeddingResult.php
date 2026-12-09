<?php

namespace App\Services\AI;

/**
 * One vector for each text, in the same order, with the usage of the call.
 */
final readonly class EmbeddingResult
{
    /**
     * @param  list<array<int, int|float>>  $vectors
     */
    public function __construct(
        public array $vectors,
        public int $tokens = 0,
        public float $costUsd = 0.0,
    ) {}
}
