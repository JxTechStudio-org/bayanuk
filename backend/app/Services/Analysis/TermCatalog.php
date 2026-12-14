<?php

namespace App\Services\Analysis;

/**
 * The terms extracted from a document (Integration Contract section 13).
 * What each key means to the model is written in resources/prompts/{version}/extract.md.
 */
final class TermCatalog
{
    /** Saved on each analysis. Change it when the keys, codes or JSON schema change. */
    public const SCHEMA_VERSION = '1.0';

    public const CONTRACT_TYPES = ['fixed_term', 'indefinite', 'specific_task', 'other'];

    public const PAY_FREQUENCIES = ['monthly', 'biweekly', 'weekly', 'daily', 'other'];

    /** Built from the `allowances` list, not returned by the model as a term. */
    public const OTHER_ALLOWANCES = 'compensation.other';

    private const YES_NO = ['yes', 'no'];

    /**
     * The format of each term: 'text', 'number', 'money', 'date', or the list of allowed codes.
     */
    private const FORMATS = [
        'employer_name' => 'text',
        'job_title' => 'text',
        'contract.type' => self::CONTRACT_TYPES,
        'contract.start_date' => 'date',
        'contract.duration_months' => 'number',
        'contract.renewal' => 'text',
        'probation_days' => 'number',
        'probation_extension_allowed' => self::YES_NO,
        'notice.employee_days' => 'number',
        'notice.employer_days' => 'number',
        'compensation.basic_salary' => 'money',
        'compensation.housing' => 'money',
        'compensation.transportation' => 'money',
        self::OTHER_ALLOWANCES => 'text',
        'compensation.total_monthly' => 'money',
        'compensation.pay_frequency' => self::PAY_FREQUENCIES,
        'working_time.hours_per_week' => 'number',
        'working_time.working_days' => 'text',
        'working_time.overtime' => 'text',
        'annual_leave_days' => 'number',
        'other_leave' => 'text',
        'benefits.medical_insurance' => self::YES_NO,
        'benefits.tickets' => self::YES_NO,
        'benefits.bonus' => self::YES_NO,
        'benefits.training' => self::YES_NO,
        'benefits.end_of_service' => self::YES_NO,
        'non_compete.exists' => self::YES_NO,
        'non_compete.duration_months' => 'number',
        'non_compete.scope' => 'text',
        'confidentiality' => self::YES_NO,
        'exclusivity' => self::YES_NO,
        'termination.conditions' => 'text',
        'termination.penalties' => 'text',
        'termination.training_repayment' => 'text',
    ];

    private const UNITS = [
        'contract.duration_months' => 'months',
        'probation_days' => 'days',
        'notice.employee_days' => 'days',
        'notice.employer_days' => 'days',
        'working_time.hours_per_week' => 'hours_per_week',
        'annual_leave_days' => 'days',
        'non_compete.duration_months' => 'months',
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::FORMATS);
    }

    /**
     * The keys the model may return in `terms`.
     *
     * @return list<string>
     */
    public static function modelKeys(): array
    {
        return array_values(array_diff(self::keys(), [self::OTHER_ALLOWANCES]));
    }

    public static function isText(string $key): bool
    {
        return (self::FORMATS[$key] ?? null) === 'text';
    }

    public static function unit(string $key, ?string $currency): ?string
    {
        return self::FORMATS[$key] === 'money' ? $currency : (self::UNITS[$key] ?? null);
    }

    /**
     * Read a value in the format of its key. Null means it is not in that format.
     */
    public static function parse(string $key, string $value): string|float|null
    {
        $value = trim($value);
        $format = self::FORMATS[$key];

        if (is_array($format)) {
            return in_array($value, $format, true) ? $value : null;
        }

        return match ($format) {
            'number', 'money' => preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value) === 1 ? (float) $value : null,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $d) === 1
                && checkdate((int) $d[2], (int) $d[3], (int) $d[1]) ? $value : null,
            default => $value === '' ? null : $value,
        };
    }

    /**
     * The JSON schema the model must follow. Found terms come as a list, so a term the model
     * leaves out is "not found".
     *
     * @return array<string, mixed>
     */
    public static function jsonSchema(): array
    {
        $source = ['page' => ['type' => 'integer'], 'quote' => ['type' => 'string']];

        return [
            'type' => 'object',
            'properties' => [
                'terms' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'key' => ['type' => 'string', 'enum' => self::modelKeys()],
                            'value' => ['type' => 'string'],
                            ...$source,
                        ],
                        'required' => ['key', 'value', 'page', 'quote'],
                    ],
                ],
                'allowances' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'amount' => ['type' => ['number', 'null']],
                            ...$source,
                        ],
                        'required' => ['name', 'amount', 'page', 'quote'],
                    ],
                ],
                'currency' => ['type' => ['string', 'null']],
                'summary' => ['type' => 'string'],
            ],
            'required' => ['terms', 'allowances', 'currency', 'summary'],
        ];
    }
}
