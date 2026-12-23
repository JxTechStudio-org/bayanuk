<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Document File & Upload Limits
    |--------------------------------------------------------------------------
    |
    | Limits for document uploads based on Bayanuk MVP requirements.
    |
    */
    // Requests per minute for each IP, each guest token and each user (Technical Plan section 8).
    // Above it, the API answers 429 too_many_requests.
    'api_rate_limit_per_minute' => (int) env('BAYANUK_API_RATE_LIMIT_PER_MINUTE', 60),

    // Status polls per minute for each document and requester, counted apart from the limit above
    // (the processing page polls every 2 seconds). One IP may poll five times this in all.
    'status_rate_limit_per_minute' => (int) env('BAYANUK_STATUS_RATE_LIMIT_PER_MINUTE', 60),

    // Version of the consent text the frontend shows next to each choice (COMPLIANCE: CON-03).
    // Raise it when that text changes, so every consent records the text the user saw.
    'consent_text_version' => (string) env('BAYANUK_CONSENT_TEXT_VERSION', '1.0'),

    // Who may open the Horizon dashboard outside local, to see failed jobs: signed-in users with
    // one of these emails, separated by commas.
    'horizon_admin_emails' => array_values(array_filter(array_map(
        fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('BAYANUK_HORIZON_ADMIN_EMAILS', '')),
    ))),

    // Scanned pages are read by Tesseract this many at a time. One page uses about one CPU core.
    'ocr' => [
        'parallel_pages' => (int) env('BAYANUK_OCR_PARALLEL_PAGES', 4),
    ],

    'limits' => [
        'max_file_size_mb' => (int) env('BAYANUK_MAX_FILE_SIZE_MB', 10),
        'max_pages' => (int) env('BAYANUK_MAX_PAGES', 30),
        'allowed_mimes' => ['pdf'],
        'supported_document_types' => [
            'job_offer',
            'employment_contract',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily Upload Limits (MVP Cost Control)
    |--------------------------------------------------------------------------
    |
    | Limits for daily document uploads based on authentication state.
    | - Guests: 2 uploads per day per device and IP.
    | - Registered Users: 10 uploads per day.
    |
    */
    'upload_limits' => [
        'guest_daily_uploads' => (int) env('BAYANUK_GUEST_DAILY_UPLOADS', 2),
        'user_daily_uploads' => (int) env('BAYANUK_USER_DAILY_UPLOADS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily AI Budget
    |--------------------------------------------------------------------------
    |
    | Hard daily limit in USD for AI provider costs, resets at 00:00 Asia/Riyadh.
    |
    */
    'ai_budget' => [
        'daily_usd' => (float) env('BAYANUK_DAILY_AI_BUDGET_USD', 2.00),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Service
    |--------------------------------------------------------------------------
    |
    | Provider, model and prices for the AI calls (AI Stack Decision v2.0). Only
    | app/Services/AI uses the provider; its API key is read by config/prism.php
    | (GEMINI_API_KEY). Prices are USD per 1M tokens, and the last one whose
    | `from` date (Asia/Riyadh) has passed is used. A model without a price is
    | refused, because its cost would not count toward the daily budget.
    |
    */
    'ai' => [
        'provider' => env('BAYANUK_AI_PROVIDER', 'gemini'),
        'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
        'prompt_version' => 'v1',
        'temperature' => 0,
        'thinking_level' => 'low',
        'max_output_tokens' => 16000,
        'request_timeout' => 90,
        'chat_timeout' => 25,
        'classify_pages' => 3,

        // Sends the image of a page Tesseract cannot read to the AI provider. Personal identifiers
        // cannot be masked inside an image, so this stays off until it is approved.
        'vision_fallback_enabled' => (bool) env('BAYANUK_VISION_FALLBACK_ENABLED', false),

        // Embeddings for the chat search. The key is services.voyage.key (VOYAGE_API_KEY). The size is
        // the size of document_chunks.embedding.
        'embedding_provider' => 'voyageai',
        'embedding_model' => env('VOYAGE_MODEL', 'voyage-4'),
        'embedding_dimensions' => 1024,

        'prices' => [
            'voyage-4' => [
                ['from' => '2026-01-01', 'input' => 0.06, 'output' => 0.0],
            ],
            'gemini-3.8-flash' => [
                ['from' => '2026-01-01', 'input' => 0.75, 'output' => 3.75],
                ['from' => '2027-01-01', 'input' => 1.50, 'output' => 7.50],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic Data Retention Periods
    |--------------------------------------------------------------------------
    |
    | Automatic deletion thresholds for documents, analyses, and chat logs.
    |
    */
    // COMPLIANCE: RET-01 (a period for each category), RET-02 (records:purge-expired runs daily).
    // Keep docs/compliance/data-map.yaml and backend/README.md in step with these values.
    'retention' => [
        'guest_hours' => (int) env('BAYANUK_GUEST_RETENTION_HOURS', 24),
        'user_days' => (int) env('BAYANUK_USER_RETENTION_DAYS', 30),

        // Documents kept with the keep_documents consent do not expire. They are deleted after this long
        // without a visit to the account (RET-03, approved by Jana on 2026-12-22).
        'kept_documents_inactive_days' => (int) env('BAYANUK_KEPT_DOCUMENTS_INACTIVE_DAYS', 365),

        // The user is warned by email this long before that deletion, and nothing is deleted sooner after
        // the email (RET-03, approved by Jana on 2026-12-23).
        'kept_documents_warning_days' => (int) env('BAYANUK_KEPT_DOCUMENTS_WARNING_DAYS', 30),

        // Sign-in links and account deletion codes, counted from their expiry.
        'login_token_days' => (int) env('BAYANUK_LOGIN_TOKEN_RETENTION_DAYS', 1),

        // Upload and AI usage rows (limits and cost). user_id is set to null when the account is deleted.
        'usage_event_days' => (int) env('BAYANUK_USAGE_EVENT_RETENTION_DAYS', 365),

        // Proof of deletions and of rights requests (RET-05, RGT-04).
        'deletion_log_years' => (int) env('BAYANUK_DELETION_LOG_RETENTION_YEARS', 5),
        'data_subject_request_years' => (int) env('BAYANUK_DATA_SUBJECT_REQUEST_RETENTION_YEARS', 5),

        // Who viewed, changed or deleted personal data (SEC-04). 365 days, approved by Jana on 2026-12-22.
        'audit_log_days' => (int) env('BAYANUK_AUDIT_LOG_RETENTION_DAYS', 365),
    ],

    // The code emailed before an account is deleted (COMPLIANCE: RGT-03).
    'account_deletion' => [
        'code_minutes' => (int) env('BAYANUK_DELETION_CODE_MINUTES', 10),
        'max_attempts' => (int) env('BAYANUK_DELETION_CODE_MAX_ATTEMPTS', 5),
        'max_codes_per_window' => (int) env('BAYANUK_DELETION_CODE_MAX_REQUESTS', 3),
        'window_minutes' => (int) env('BAYANUK_DELETION_CODE_WINDOW_MINUTES', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | "Ask Your Document" Chat Limits
    |--------------------------------------------------------------------------
    |
    | Max questions allowed per document based on user authentication state.
    |
    */
    'chat' => [
        'guest_max_questions' => (int) env('BAYANUK_GUEST_MAX_QUESTIONS', 3),
        'user_max_questions' => (int) env('BAYANUK_USER_MAX_QUESTIONS', 20),

        // When the closest chunk is less similar than this (0 to 1), the answer is "not found" without
        // calling the model. Kept low on purpose: with voyage-4, Arabic questions about an English contract
        // scored as low as 0.20 when the answer was there, and unrelated questions scored 0.07 to 0.23. The model and the
        // quote check answer "not found" for what passes.
        'min_similarity' => (float) env('BAYANUK_CHAT_MIN_SIMILARITY', 0.15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Attention Point Rule Thresholds
    |--------------------------------------------------------------------------
    |
    | Thresholds used by deterministic rule checks based on Saudi Labor Law.
    |
    */
    'thresholds' => [
        'long_probation_days' => (int) env('BAYANUK_THRESHOLD_PROBATION_DAYS', 90),
        'long_notice_period_days' => (int) env('BAYANUK_THRESHOLD_NOTICE_DAYS', 60),
        'max_weekly_working_hours' => (int) env('BAYANUK_THRESHOLD_WORKING_HOURS', 48),
    ],

    /*
    |--------------------------------------------------------------------------
    | Text Extraction (Arabic word list)
    |--------------------------------------------------------------------------
    |
    | Word frequency list used to repair Arabic words broken by reversed lam-alif
    | ligatures in PDF text layers. The list is not stored in the repository;
    | install it with `php artisan wordlist:install` (licence: see
    | resources/NOTICE-arabic-wordlist.md). Without it, only the dictionary-free
    | repairs run and a warning is logged.
    |
    */
    'extraction' => [
        'wordlist_path' => env('BAYANUK_WORDLIST_PATH', storage_path('app/dictionary/arabic_wordlist.tsv')),
        'wordlist_min_frequency' => (int) env('BAYANUK_WORDLIST_MIN_FREQUENCY', 50),
    ],

];
