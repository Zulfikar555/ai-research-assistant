<?php

return [
    /*
    | Mendeley integration (Fase 8 + Fase 10).
    |
    | Two credential paths, selected per user:
    |
    | 1. Vault (local VM only): the OAuth credential lives in Muse's
    |    secure vault as custom.mendeley — the Laravel app NEVER holds
    |    the client secret or tokens. The app talks to Mendeley by
    |    running the verified helper below (Symfony Process), which
    |    mints an hsurr: surrogate per call; the runtime swaps in the
    |    real access token on egress to api.mendeley.com.
    |
    | 2. In-app OAuth (Fase 10, public use): each user connects their
    |    OWN Mendeley account inside the app (GET /mendeley/connect →
    |    GET /mendeley/callback). The app's own Mendeley app credential
    |    (MENDELEY_CLIENT_ID / MENDELEY_CLIENT_SECRET) comes from env —
    |    register a Mendeley app whose redirect URI is APP_URL +
    |    /mendeley/callback. Tokens are stored encrypted per user in
    |    mendeley_connections (Laravel 'encrypted' cast) and refreshed
    |    automatically. No secret is configured here or in .env beyond
    |    the env vars below.
    |
    | Adaptation of SPEC's "MENDELEY OAUTH": Fase 8 implemented only
    | the vault path (no OAuth routes in Laravel). Fase 10 adds the
    | in-app OAuth flow so the hosted deployment — which has no vault —
    | can serve every user with their own Mendeley account.
    | See docs/PHASE8-STATE.md and docs/PHASE10-STATE.md.
    */
    // Absolute path to the verified Mendeley helper (CONNECTOR.md).
    'helper_path' => env(
        'MENDELEY_HELPER_PATH',
        '/home/hatch/workspace/custom-connectors/custom.mendeley/bin/mendeley.py'
    ),
    // Seconds allowed for one helper call (profile/list/add/delete).
    'timeout' => (int) env('MENDELEY_TIMEOUT', 30),
    // Seconds a successful live status check is cached (dashboard/status).
    'status_cache_ttl' => (int) env('MENDELEY_STATUS_CACHE_TTL', 600),
    // Queue used by the Mendeley sync jobs.
    'queue' => env('MENDELEY_QUEUE', 'mendeley'),
    // Max library documents fetched per import run.
    'import_limit' => (int) env('MENDELEY_IMPORT_LIMIT', 100),

    // Automatic Open Access PDF upload to Mendeley (Fase 11). The
    // upload job only ever sends PDFs downloaded through
    // FullTextService (legal OA sources only). 'enabled' is the
    // kill-switch: false = metadata sync keeps working, no PDF is
    // ever attempted. 'max_attempts' mirrors the upload job's $tries;
    // 'retry_backoff_seconds' is the per-attempt release delay.
    'pdf_upload' => [
        'enabled' => env('MENDELEY_PDF_UPLOAD_ENABLED', true),
        'max_attempts' => (int) env('MENDELEY_PDF_UPLOAD_MAX_ATTEMPTS', 3),
        'retry_backoff_seconds' => [60, 300],
        'filename_max_length' => (int) env('MENDELEY_PDF_UPLOAD_FILENAME_MAX_LENGTH', 100),
    ],

    // In-app OAuth (Fase 10). Empty = OAuth connect unavailable on
    // this deployment (the vault path may still work locally).
    'client_id' => env('MENDELEY_CLIENT_ID', ''),
    'client_secret' => env('MENDELEY_CLIENT_SECRET', ''),
    'authorize_url' => env('MENDELEY_AUTHORIZE_URL', 'https://api.mendeley.com/oauth/authorize'),
    'token_url' => env('MENDELEY_TOKEN_URL', 'https://api.mendeley.com/oauth/token'),
    // Browser-like User-Agent: Cloudflare in front of api.mendeley.com
    // returns 403 / error 1010 for generic library agents.
    'user_agent' => env(
        'MENDELEY_USER_AGENT',
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36'
    ),
];
