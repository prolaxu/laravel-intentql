<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default planner
    |--------------------------------------------------------------------------
    |
    | The provider used to turn a natural-language prompt into a structured query
    | definition. It only ever plans: it never sees a connection and never emits SQL.
    |
    */

    'provider' => env('INTENTQL_PROVIDER', 'gemini'),

    'providers' => [

        'gemini' => [
            'driver' => 'gemini',
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
            'api_version' => env('GEMINI_API_VERSION', 'v1beta'),
            'timeout' => (int) env('GEMINI_TIMEOUT', 30),
            'retries' => (int) env('GEMINI_RETRIES', 2),
            'retry_delay' => (int) env('GEMINI_RETRY_DELAY', 500),
            'temperature' => (float) env('GEMINI_TEMPERATURE', 0),
            'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 8192),
        ],

        'openai' => [
            'driver' => 'openai',
            'api_key' => env('OPENAI_API_KEY'),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'timeout' => (int) env('OPENAI_TIMEOUT', 30),
            'retries' => (int) env('OPENAI_RETRIES', 2),
            'temperature' => (float) env('OPENAI_TEMPERATURE', 0),
            'max_output_tokens' => (int) env('OPENAI_MAX_OUTPUT_TOKENS', 2048),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'api_key' => env('OPENROUTER_API_KEY'),
            'model' => env('OPENROUTER_MODEL', 'google/gemini-3.5-flash-lite'),
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
            'timeout' => (int) env('OPENROUTER_TIMEOUT', 60),
            'retries' => (int) env('OPENROUTER_RETRIES', 2),
            'temperature' => (float) env('OPENROUTER_TEMPERATURE', 0),
            'max_output_tokens' => (int) env('OPENROUTER_MAX_OUTPUT_TOKENS', 8192),
            // Optional attribution, shown on openrouter.ai activity.
            'site_url' => env('OPENROUTER_SITE_URL'),
            'app_name' => env('OPENROUTER_APP_NAME'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'model' => env('OLLAMA_MODEL', 'llama3.1'),
            'base_url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
            'timeout' => (int) env('OLLAMA_TIMEOUT', 120),
            'retries' => (int) env('OLLAMA_RETRIES', 1),
            'temperature' => (float) env('OLLAMA_TEMPERATURE', 0),
            'num_ctx' => (int) env('OLLAMA_NUM_CTX', 16384),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Planner
    |--------------------------------------------------------------------------
    |
    | When a plan fails validation, the model is shown the reasons and asked to
    | correct it. Each attempt is one more model call. Set to 0 to fail at once.
    |
    */

    'planner' => [
        'repair_attempts' => (int) env('INTENTQL_REPAIR_ATTEMPTS', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hard limits
    |--------------------------------------------------------------------------
    |
    | Ceilings applied to every planned query. A plan that exceeds a structural limit
    | is rejected; a row limit above max_results is clamped down to it.
    |
    */

    'limits' => [
        'max_results' => 1000,
        'default_results' => 100,
        'max_select' => 50,
        'max_filters' => 25,
        'max_group_by' => 10,
        'max_aggregates' => 10,
        'max_having' => 10,
        'max_sort' => 5,
        'max_relation_filters' => 5,
        'max_relation_depth' => 2,
        'max_filter_depth' => 5,
        'max_in_values' => 100,
        'max_value_length' => 500,
        'max_tasks' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    |
    | denied_fields are stripped from every entity before the schema is shown to the
    | planner, and rejected again during validation. exclude_hidden does the same for
    | anything listed in a model's $hidden array.
    |
    */

    'security' => [
        'denied_fields' => [
            'password',
            'remember_token',
            'api_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
        ],
        'exclude_hidden' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    |
    | With auto_discover enabled, relation methods that declare a supported Eloquent
    | return type are offered to the planner. Disable it to require an explicit
    | allowRelations() call or an aiQueryRelations() method on the model.
    |
    */

    'relations' => [
        'auto_discover' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity catalogue
    |--------------------------------------------------------------------------
    |
    | Used when a prompt does not name its data source and IntentQL has to choose one.
    | Field names help the router disambiguate; trim the count if the catalogue grows
    | large enough to make the routing prompt expensive.
    |
    */

    'catalog' => [
        'include_fields' => true,
        'max_fields_per_entity' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Prompt
    |--------------------------------------------------------------------------
    */

    'prompt' => [
        'include_relations' => true,
        'max_relation_fields' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Labels
    |--------------------------------------------------------------------------
    |
    | Grouping "by pipeline" necessarily groups by crm_pipeline_id, so results come back
    | keyed by number. LabelResolver looks the ids up in one extra query per column so a
    | caller can show names instead.
    |
    */

    'labels' => [
        'enabled' => true,
        'max_ids_per_column' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dates
    |--------------------------------------------------------------------------
    |
    | Relative operators such as this_month are resolved here, never by the model.
    | Leave timezone null to use the application timezone.
    |
    */

    'dates' => [
        'timezone' => env('INTENTQL_TIMEZONE'),
        'week_starts_at' => 'monday',
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema cache
    |--------------------------------------------------------------------------
    */

    'cache' => [
        'enabled' => (bool) env('INTENTQL_CACHE_ENABLED', true),
        'store' => env('INTENTQL_CACHE_STORE'),
        'ttl' => (int) env('INTENTQL_CACHE_TTL', 3600),
        'prefix' => 'intentql_schema:',
    ],

];
