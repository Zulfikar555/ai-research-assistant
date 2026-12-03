<?php

return [
    /*
    | Telegram bot integration (Fase 9). Locally, the bot token lives in
    | Muse's secure vault as custom.telegram-bot — the Laravel app NEVER
    | holds the token. The app talks to Telegram by running the verified
    | helper below (Symfony Process), which mints an hsurr: surrogate per
    | call; the runtime swaps in the real bot token on egress to
    | api.telegram.org.
    |
    | On a public deployment (EthioDeploy) there is no vault or helper:
    | set TELEGRAM_BOT_TOKEN and HttpTelegramClient calls api.telegram.org
    | directly (env-direct mode). The token is never committed to the repo.
    | Set TELEGRAM_MODE=webhook there so Telegram pushes updates to
    | /telegram/webhook; locally it stays 'poll' (see below).
    |
    | Polling vs webhook: this VM has NO public ports (binding user
    | decision), so a Telegram webhook CANNOT reach it. Fase 9 therefore
    | polls with `telegram:poll` (scheduler every minute, or --loop).
    | The webhook controller exists for a future public deployment:
    | set the webhook with the helper's setWebhook command and
    | TELEGRAM_WEBHOOK_SECRET, and polling stops automatically.
    | See docs/PHASE9-STATE.md.
    */
    // Bot token for the env-direct mode (public deployment only).
    // When set, HttpTelegramClient is used; when empty, the helper path.
    'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),
    // 'poll' (long polling via telegram:poll) or 'webhook' (Telegram
    // pushes updates to /telegram/webhook; requires a public APP_URL).
    'mode' => env('TELEGRAM_MODE', 'poll'),
    // Absolute path to the verified Telegram helper (CONNECTOR.md).
    'helper_path' => env(
        'TELEGRAM_HELPER_PATH',
        '/home/hatch/workspace/custom-connectors/custom.telegram-bot/bin/telegram.py'
    ),
    // Seconds allowed for one helper call (getMe/getUpdates/send/delete).
    'timeout' => (int) env('TELEGRAM_TIMEOUT', 30),
    // Queue used by the Telegram jobs (search + notifications).
    'queue' => env('TELEGRAM_QUEUE', 'telegram'),
    // Max updates processed per poll pass.
    'poll_limit' => (int) env('TELEGRAM_POLL_LIMIT', 100),
    // Seconds the --loop runner sleeps between passes.
    'poll_sleep_seconds' => (int) env('TELEGRAM_POLL_SLEEP', 5),
    // Public bot username (for the dashboard link). No secret.
    'bot_username' => env('TELEGRAM_BOT_USERNAME', 'amoeba_agentbot'),
    // Max characters of one bot reply (Telegram caps at 4096).
    'max_reply_chars' => (int) env('TELEGRAM_MAX_REPLY_CHARS', 3800),
    // Secret Telegram sends in X-Telegram-Bot-Api-Secret-Token for the
    // webhook. App-generated (not a user credential); leave empty until
    // a public deployment registers a webhook.
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
];
