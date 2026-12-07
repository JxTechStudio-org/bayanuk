<?php

// Attention points: what the clause means and why it may matter, never a verdict (MVP Definition section 7).
return [
    'salary_mismatch' => [
        'title' => 'Salary does not add up',
        'explanation' => 'The salary parts add up to :computed, but the document states a monthly total of :stated. Ask the employer which amount is right before you sign.',
    ],
    'currency_unclear' => [
        'title' => 'Salary currency is not clear',
        'explanation' => 'We found the salary amount but not its currency. Ask the employer to write the currency in the document.',
    ],
    'missing_salary' => [
        'title' => 'No salary found',
        'explanation' => 'We did not find a salary amount in this document. Ask the employer to state it in writing before you sign.',
    ],
    'missing_info' => [
        'title' => 'Some key information was not found',
        'explanation' => 'We did not find: :names. Check the document, or ask the employer to add it.',
        'names' => [
            'leave' => 'annual leave days',
            'hours' => 'working hours',
            'duration' => 'contract duration',
        ],
    ],
    'non_compete' => [
        'title' => 'Non-compete clause',
        'explanation' => 'This clause may limit where you can work, or who you can deal with, after you leave. Check its duration, field and place before you sign.',
    ],
    'long_notice' => [
        'title' => 'Long notice period',
        'explanation' => 'The document states a notice period of :value days, which is more than :limit days. It may affect how soon you can start another job.',
    ],
    'long_probation' => [
        'title' => 'Long probation period',
        'explanation' => 'The probation period is :value days, which is more than :limit days. Ask what applies to you during this time, such as ending the contract.',
    ],
    'extendable_probation' => [
        'title' => 'Probation can be extended',
        'explanation' => 'The document allows the probation period to be extended. Ask how long it can become, and whether you must agree to it.',
    ],
    'penalties' => [
        'title' => 'Penalties or deductions',
        'explanation' => 'This clause may lead to a deduction from your pay or an amount you have to pay. Check when it applies and how much it can be.',
    ],
    'training_repayment' => [
        'title' => 'Repaying training costs',
        'explanation' => 'You may have to repay training costs in some cases, such as leaving early. Ask about the amount and how long this applies.',
    ],
    'one_sided_change' => [
        'title' => 'The employer may change terms',
        'explanation' => 'This clause may let the employer change your role, workplace or pay without asking you again. Ask what can change and when.',
    ],
    'working_time' => [
        'title' => 'Long working hours',
        'explanation' => 'The document states :value normal working hours a week, which is more than :limit. Ask how the extra hours are counted and paid.',
    ],
];
