<?php

namespace App\Services\AI;

use App\Services\AI\Exceptions\AiRequestException;
use Illuminate\Support\Carbon;

/**
 * Turns token counts into a cost, from the price table in config/bayanuk.php.
 */
class PriceTable
{
    public function cost(string $model, int $inputTokens, int $outputTokens): float
    {
        $price = $this->current($model);

        return round(($inputTokens * $price['input'] + $outputTokens * $price['output']) / 1_000_000, 5);
    }

    /**
     * @return array{from: string, input: float, output: float}
     *
     * @throws AiRequestException when the model has no price, since its cost would escape the daily budget
     */
    public function current(string $model): array
    {
        /** @var array<string, list<array{from: string, input: float, output: float}>> $table */
        $table = config('bayanuk.ai.prices', []);
        $today = Carbon::now('Asia/Riyadh')->toDateString();

        $price = collect($table[$model] ?? [])
            ->filter(fn (array $row): bool => $row['from'] <= $today)
            ->sortBy('from')
            ->last();

        return $price ?? throw new AiRequestException("No price is configured for the model {$model}");
    }
}
