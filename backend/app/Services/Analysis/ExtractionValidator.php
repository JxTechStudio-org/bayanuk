<?php

namespace App\Services\Analysis;

use App\Services\AI\Exceptions\InvalidAiOutputException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Checks the model's extraction before anything is saved (Technical Plan section 6.2).
 *
 * - Output with the wrong structure is invalid: the call is repeated once.
 * - One value becomes "not found" when its format is wrong, its quote is not in its page,
 *   or the value is not written in that quote.
 *
 * @phpstan-import-type Term from ExtractionResult
 * @phpstan-import-type Allowance from ExtractionResult
 */
class ExtractionValidator
{
    /** Database Schema, extracted_terms.source_quote */
    private const MAX_QUOTE = 500;

    private const PAY_PARTS = ['compensation.basic_salary', 'compensation.housing', 'compensation.transportation'];

    public function __construct(
        private readonly QuoteVerifier $quotes,
        private readonly ValueVerifier $values,
    ) {}

    /**
     * @param  array<mixed>  $data
     * @param  array<int, string>  $pages  Page text by page number
     *
     * @throws InvalidAiOutputException
     */
    public function validate(array $data, array $pages): ExtractionResult
    {
        $validator = Validator::make($data, [
            'terms' => ['present', 'list'],
            'terms.*.key' => ['required', 'string', Rule::in(TermCatalog::modelKeys())],
            'terms.*.value' => ['present', 'nullable', 'string'],
            'terms.*.page' => ['required', 'integer'],
            'terms.*.quote' => ['present', 'nullable', 'string'],
            'allowances' => ['present', 'list'],
            'allowances.*.name' => ['required', 'string', 'max:200'],
            'allowances.*.amount' => ['present', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'allowances.*.page' => ['required', 'integer'],
            'allowances.*.quote' => ['present', 'nullable', 'string'],
            'currency' => ['present', 'nullable', 'string'],
            'summary' => ['required', 'string', 'min:20', 'max:3000'],
        ]);

        if ($validator->fails()) {
            // Field names only: the values hold document content, which never goes to the logs.
            throw new InvalidAiOutputException('Invalid fields: '.implode(', ', $validator->errors()->keys()));
        }

        $currency = strtoupper(trim((string) $data['currency']));
        $currency = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;

        $terms = [];
        $droppedParts = [];
        foreach ($data['terms'] as $item) {
            $key = $item['key'];
            if (isset($terms[$key])) {
                continue;
            }

            $value = TermCatalog::parse($key, (string) $item['value']);
            if ($value === null || ! $this->isQuoted($item, $pages)) {
                $droppedParts[] = $key;

                continue;
            }
            if (! $this->values->matches($key, $value, $item['quote'])) {
                // The key only, never the value or the quote. Many of these for one key can mean
                // that NumberReader does not know how contracts write it.
                Log::info('Extracted value is not written in its quote', ['key' => $key]);
                $droppedParts[] = $key;

                continue;
            }

            $terms[$key] = [
                'value' => $value,
                'unit' => TermCatalog::unit($key, $currency),
                'page' => (int) $item['page'],
                'quote' => $this->shorten($item['quote']),
            ];
        }

        $allowances = [];
        foreach ($data['allowances'] as $item) {
            if ($this->isQuoted($item, $pages) && $this->isAllowanceInQuote($item)) {
                $allowances[] = [
                    'name' => $item['name'],
                    'amount' => $item['amount'] === null ? null : (float) $item['amount'],
                    'page' => (int) $item['page'],
                    'quote' => $this->shorten($item['quote']),
                ];
            }
        }

        if ($allowances !== []) {
            $terms[TermCatalog::OTHER_ALLOWANCES] = [
                'value' => $this->describe($allowances, $currency),
                'unit' => null,
                'page' => $allowances[0]['page'],
                'quote' => $allowances[0]['quote'],
            ];
        }

        $missingParts = array_diff(array_intersect(self::PAY_PARTS, $droppedParts), array_keys($terms));

        return new ExtractionResult(
            terms: $terms,
            allowances: $allowances,
            currency: $currency,
            summary: trim($data['summary']),
            compensationComplete: $missingParts === [] && count($allowances) === count($data['allowances']),
        );
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<int, string>  $pages
     */
    private function isQuoted(array $item, array $pages): bool
    {
        $page = $pages[(int) $item['page']] ?? null;

        return $page !== null && $this->quotes->exists((string) $item['quote'], $page);
    }

    /**
     * Without an amount, the name says how the allowance is stated: "Housing (25% of basic salary)".
     *
     * @param  array<string, mixed>  $item
     */
    private function isAllowanceInQuote(array $item): bool
    {
        return $item['amount'] === null
            ? $this->values->hasNumbersOf($item['name'], $item['quote'])
            : $this->values->hasAmount((float) $item['amount'], $item['quote']);
    }

    private function shorten(string $quote): string
    {
        return mb_substr(trim($quote), 0, self::MAX_QUOTE);
    }

    /**
     * @param  non-empty-list<Allowance>  $allowances
     */
    private function describe(array $allowances, ?string $currency): string
    {
        return implode("\n", array_map(function (array $allowance) use ($currency): string {
            if ($allowance['amount'] === null) {
                return $allowance['name'];
            }

            $amount = number_format($allowance['amount'], fmod($allowance['amount'], 1.0) === 0.0 ? 0 : 2);

            return rtrim("{$allowance['name']}: {$amount} {$currency}");
        }, $allowances));
    }
}
