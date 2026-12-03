<?php

return [
    /*
    | Cache store used for provider responses, throttle state and search results.
    | Redis in production; the array store is used by the test suite.
    */
    'cache_store' => env('ACADEMIC_CACHE_STORE', 'redis'),

    /* How long a normalised search result is kept. */
    'result_ttl' => (int) env('ACADEMIC_RESULT_TTL', 3600),

    /* How long a raw provider response is cached (keeps API calls cheap). */
    'response_ttl' => (int) env('ACADEMIC_RESPONSE_TTL', 21600),

    /* How long a metadata validation result is kept. */
    'validation_ttl' => (int) env('ACADEMIC_VALIDATION_TTL', 86400),

    /* Results requested per provider per search. */
    'per_provider' => (int) env('ACADEMIC_PER_PROVIDER', 20),

    'user_agent' => env('ACADEMIC_USER_AGENT', 'AI Research Assistant/1.0'),

    'providers' => [
        'openalex' => [
            'enabled' => (bool) env('ACADEMIC_OPENALEX_ENABLED', true),
            'base_url' => 'https://api.openalex.org/works',
            'mailto' => env('OPENALEX_MAILTO'),
            'interval_ms' => 1000,
            'attempts' => 2,
            'timeout' => 20,
        ],
        'crossref' => [
            'enabled' => (bool) env('ACADEMIC_CROSSREF_ENABLED', true),
            'base_url' => 'https://api.crossref.org/works',
            'mailto' => env('CROSSREF_MAILTO', env('OPENALEX_MAILTO')),
            'interval_ms' => 1000,
            'attempts' => 2,
            'timeout' => 25,
        ],
        'semantic_scholar' => [
            'enabled' => (bool) env('ACADEMIC_SEMANTIC_SCHOLAR_ENABLED', true),
            'base_url' => 'https://api.semanticscholar.org/graph/v1/paper/search',
            'article_url' => 'https://api.semanticscholar.org/graph/v1/paper',
            'api_key' => env('SEMANTIC_SCHOLAR_API_KEY'),
            'interval_ms' => 1000,
            'attempts' => 2,
            'timeout' => 20,
        ],
        // Unpaywall (Fase 7): legal open-access lookup by DOI. No API key —
        // only the user's mailto (same as OpenAlex). Used ONLY to find a
        // legal OA PDF location; never for paywalled content.
        'unpaywall' => [
            'enabled' => (bool) env('ACADEMIC_UNPAYWALL_ENABLED', true),
            'base_url' => 'https://api.unpaywall.org/v2',
            'mailto' => env('OPENALEX_MAILTO'),
            'interval_ms' => 1000,
            'attempts' => 2,
            'timeout' => 20,
        ],
    ],
];
