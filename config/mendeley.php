<?php

return [
    /*
    | Mendeley integration (Fase 8). The OAuth credential lives in Muse's
    | secure vault as custom.mendeley — the Laravel app NEVER holds the
    | client secret or tokens. The app talks to Mendeley by running the
    | verified helper below (Symfony Process), which mints an hsurr:
    | surrogate per call; the runtime swaps in the real access token on
    | egress to api.mendeley.com. No secret is configured here or in .env.
    |
    | Adaptation of SPEC's "MENDELEY OAUTH": no OAuth routes/callback in
    | Laravel and no tokens in the Laravel database. The vault is the
    | encrypted token store; "Disconnect" in the UI is a LOCAL disable
    | only (it never revokes the vault credential — revoking happens in
    | Muse settings). See docs/PHASE8-STATE.md.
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
];
