<?php

/*
| AI-assisted analysis of results (addendum section 17). Decision support only: it never changes a result, flag or status.
| Master switch AI_ENABLED (default false) -> then each company must enable it, accept the terms and choose departments/providers.
| Keys/models here are the platform defaults; a company may bring its own key (stored encrypted in `settings`, never in .env).
| Prices are rough USD per 1M tokens used ONLY for the budget estimate; override per model in `pricing` or with the env keys.
*/
return [
    'enabled' => (bool) env('AI_ENABLED', false),

    /* Bump when resources/ai/prompts/* or the output schema change; stored on every analysis. */
    'prompt_version' => 'analysis.v3',
    'summary_prompt_version' => 'patient_summary.v1',
    'schema_version' => 1,
    'terms_version' => '2026-12-24',

    /* Used when a company has not picked providers: the first `default_ensemble_size` names (comma list) that have a key. */
    'default_providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_DEFAULT_PROVIDERS', 'anthropic,openai,gemini'))))),
    'default_ensemble_size' => (int) env('AI_DEFAULT_ENSEMBLE_SIZE', 2),
    'max_ensemble_size' => 3,

    'default_monthly_budget_usd' => (float) env('AI_DEFAULT_MONTHLY_BUDGET_USD', 25),
    'default_rate_per_hour' => (int) env('AI_DEFAULT_RATE_PER_HOUR', 30),

    /*
     | Where an analysis runs. `deferred` (default): in the web request, after the answer has gone to the browser, so no queue worker is needed.
     | Set AI_QUEUE=database (or redis) on a busy server that runs `queue:work`.
     */
    'queue' => env('AI_QUEUE', 'deferred'),

    'http' => [
        'timeout' => (int) env('AI_HTTP_TIMEOUT', 60),
        'connect_timeout' => 10,
        'tries' => (int) env('AI_HTTP_TRIES', 3),
        /* milliseconds slept before retry n (429 / 5xx / connection errors); Retry-After is honoured up to max_retry_after seconds */
        'backoff_ms' => [500, 2000, 5000],
        'max_retry_after' => 10,
    ],

    /* English and Urdu together; 4096 can cut a long bilingual answer in the middle of its JSON. */
    'max_tokens' => 8192,
    /* Anything longer than this from a model is discarded unparsed. */
    'max_output_chars' => 60000,
    'max_findings' => 30,
    'max_clinical_note_chars' => 600,

    /* A company-supplied custom base URL must be public https unless this is true (self-hosted model on your own LAN). */
    'allow_private_hosts' => (bool) env('AI_ALLOW_PRIVATE_HOSTS', false),

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic', 'label' => 'Anthropic (Claude)',
            'key' => env('ANTHROPIC_API_KEY'), 'model' => env('AI_ANTHROPIC_MODEL', 'claude-sonnet-4-5'),
            'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'), 'version' => '2023-06-01',
            'pricing' => ['input' => (float) env('AI_ANTHROPIC_PRICE_IN', 3.0), 'output' => (float) env('AI_ANTHROPIC_PRICE_OUT', 15.0)],
        ],
        'openai' => [
            'driver' => 'openai', 'label' => 'OpenAI (ChatGPT)',
            'key' => env('OPENAI_API_KEY'), 'model' => env('AI_OPENAI_MODEL', 'gpt-4.1'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com'),
            'pricing' => ['input' => (float) env('AI_OPENAI_PRICE_IN', 2.0), 'output' => (float) env('AI_OPENAI_PRICE_OUT', 8.0)],
        ],
        'gemini' => [
            'driver' => 'gemini', 'label' => 'Google (Gemini)',
            'key' => env('GEMINI_API_KEY'), 'model' => env('AI_GEMINI_MODEL', 'gemini-2.5-pro'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
            'pricing' => ['input' => (float) env('AI_GEMINI_PRICE_IN', 1.25), 'output' => (float) env('AI_GEMINI_PRICE_OUT', 10.0)],
        ],
        'deepseek' => [
            'driver' => 'deepseek', 'label' => 'DeepSeek',
            'key' => env('DEEPSEEK_API_KEY'), 'model' => env('AI_DEEPSEEK_MODEL', 'deepseek-flash'),
            'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
            'pricing' => ['input' => (float) env('AI_DEEPSEEK_PRICE_IN', 0.3), 'output' => (float) env('AI_DEEPSEEK_PRICE_OUT', 1.2)], // peak rates; off-peak is half
            // DeepSeek thinks by default: slower, dearer, and the hidden reasoning uses up max_tokens before the answer is complete
            'extra_body' => ['thinking' => ['type' => env('AI_DEEPSEEK_THINKING', 'disabled')]],
        ],
        'custom' => [
            'driver' => 'openai_compatible', 'label' => 'Custom (OpenAI-compatible)',
            'key' => env('AI_CUSTOM_KEY'), 'model' => env('AI_CUSTOM_MODEL'),
            'base_url' => env('AI_CUSTOM_BASE_URL'),
            /* none | json_object | json_schema: what the endpoint understands for structured output */
            'json_mode' => env('AI_CUSTOM_JSON_MODE', 'json_object'),
            'pricing' => ['input' => (float) env('AI_CUSTOM_PRICE_IN', 0.0), 'output' => (float) env('AI_CUSTOM_PRICE_OUT', 0.0)],
        ],
    ],
];
