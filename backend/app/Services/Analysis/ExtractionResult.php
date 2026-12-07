<?php

namespace App\Services\Analysis;

/**
 * A validated extraction: every found term has a page and a quote that exists in that page.
 *
 * @phpstan-type Term array{value: string|float, unit: string|null, page: int, quote: string}
 * @phpstan-type Allowance array{name: string, amount: float|null, page: int, quote: string}
 */
final readonly class ExtractionResult
{
    /**
     * @param  array<string, Term>  $terms  Found terms only, by key
     * @param  list<Allowance>  $allowances
     * @param  bool  $compensationComplete  False when an amount was thrown away, so the total cannot be checked
     */
    public function __construct(
        public array $terms,
        public array $allowances,
        public ?string $currency,
        public string $summary,
        public bool $compensationComplete,
    ) {}

    /**
     * The total of the monthly parts, or null when it cannot be known from the document.
     */
    public function computedTotal(): ?float
    {
        $basic = $this->amount('compensation.basic_salary');
        if ($basic === null || ! $this->compensationComplete) {
            return null;
        }

        $total = $basic
            + ($this->amount('compensation.housing') ?? 0.0)
            + ($this->amount('compensation.transportation') ?? 0.0);

        foreach ($this->allowances as $allowance) {
            // Stated without an amount, for example "25% of basic salary".
            if ($allowance['amount'] === null) {
                return null;
            }
            $total += $allowance['amount'];
        }

        return round($total, 2);
    }

    /**
     * True when the parts do not add up to the total the document states. A difference under 1 is rounding.
     */
    public function hasSalaryMismatch(): bool
    {
        $stated = $this->amount('compensation.total_monthly');
        $computed = $this->computedTotal();

        return $stated !== null && $computed !== null && abs($stated - $computed) >= 1;
    }

    public function amount(string $key): ?float
    {
        $value = $this->terms[$key]['value'] ?? null;

        return is_float($value) ? $value : null;
    }
}
