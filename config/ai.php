<?php

return [
    /*
    | LLM provider (OpenAI-compatible). Locally, the relay at
    | 127.0.0.1:20129 handles authentication (it mints a fresh surrogate
    | per request), so NO API key is configured here or in .env. Only the
    | base URL and the model name are env-configurable; the provider can
    | be swapped by pointing LLM_BASE_URL at another OpenAI-compatible
    | endpoint.
    |
    | On a public deployment (EthioDeploy) there is no relay: set
    | LLM_API_KEY and the client sends it as a Bearer token to
    | LLM_BASE_URL instead. The key is never committed to the repo.
    */
    'llm' => [
        'base_url' => env('LLM_BASE_URL', 'http://127.0.0.1:20129/v1'),
        'model' => env('LLM_MODEL', 'deepseek-v4.1-flash-free'),
        'api_key' => env('LLM_API_KEY', ''),
        'timeout' => (int) env('LLM_TIMEOUT', 180),
        'max_tokens' => (int) env('LLM_MAX_TOKENS', 4096),
        'temperature' => (float) env('LLM_TEMPERATURE', 0.2),
        // Retries for transient failures (5xx / connect). 429 is never
        // retried here — the job releases the work back to the queue.
        'attempts' => (int) env('LLM_ATTEMPTS', 2),
    ],

    'analysis' => [
        // Maximum characters of source text sent to the LLM per paper.
        'max_input_chars' => (int) env('AI_ANALYSIS_MAX_INPUT_CHARS', 8000),
        // Larger cap when the source is an extracted full text.
        'max_full_text_chars' => (int) env('AI_ANALYSIS_MAX_FULL_TEXT_CHARS', 30000),
        'max_claims_per_section' => (int) env('AI_ANALYSIS_MAX_CLAIMS_PER_SECTION', 3),
    ],

    'keywords' => [
        // Maximum keyword variations generated per locale (id / en).
        'max_per_locale' => (int) env('AI_KEYWORDS_MAX_PER_LOCALE', 12),
        // A keyword longer than this is dropped as unusable.
        'max_keyword_length' => (int) env('AI_KEYWORDS_MAX_LENGTH', 100),
    ],

    'full_text' => [
        // Largest PDF accepted for download (MiB). Bigger files are
        // rejected before downloading finishes — RAM is the tight resource.
        'max_pdf_mb' => (int) env('AI_FULL_TEXT_MAX_PDF_MB', 20),
        // Extracted text shorter than this does not count as usable.
        'min_text_chars' => (int) env('AI_FULL_TEXT_MIN_TEXT_CHARS', 1000),
        // Cap on the text stored in the database (characters).
        'max_stored_chars' => (int) env('AI_FULL_TEXT_MAX_STORED_CHARS', 300000),
        'download_timeout' => (int) env('AI_FULL_TEXT_DOWNLOAD_TIMEOUT', 60),
        'extract_timeout' => (int) env('AI_FULL_TEXT_EXTRACT_TIMEOUT', 60),
        // User-Agent for PDF downloads. Some publishers (e.g. nature.com)
        // hang or block generic library agents; a browser UA gets the
        // direct PDF instead. This is only a UA string, not a credential.
        'user_agent' => env('AI_FULL_TEXT_USER_AGENT', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36'),
        // pdftotext binary (poppler-utils). Missing binary fails the fetch
        // with a clear message instead of crashing the job.
        'pdftotext_binary' => env('AI_FULL_TEXT_PDFTOTEXT', 'pdftotext'),
    ],

    'comparison' => [
        'min_papers' => (int) env('AI_COMPARISON_MIN_PAPERS', 2),
        'max_papers' => (int) env('AI_COMPARISON_MAX_PAPERS', 8),
        'max_gaps' => (int) env('AI_COMPARISON_MAX_GAPS', 5),
    ],
];
