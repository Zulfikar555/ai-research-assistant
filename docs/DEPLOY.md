# Deploying to EthioDeploy

> **Status: APPLIED 3 Dec 2026 — deploy prep landed on `main`.** All
> items under "Deploy prep (code)" are in the repo and `composer test`
> passes (271 tests). The core (auth, projects, journal search, saved
> papers, export) deploys as-is; the prep changes are what make AI
> analysis, Telegram, and Mendeley behave correctly on the host.

## How hosting works here

EthioDeploy builds the GitHub repo into a container on every push to the
default branch. Laravel is detected from `artisan` and runs on nginx +
PHP-FPM (official `php:X.Y-fpm` image). There is no Dockerfile, nginx
config, or Procfile to write.

- **PHP version** comes from `require.php` in `composer.json` (8.2–8.5
  supported; the platform prefers 8.4 when the constraint allows it). This
  repo requires `^8.2`, so the host runs PHP 8.4 while local dev runs 8.3.
- **Build:** `composer install` runs with `--no-dev` (dev packages such as
  PHPUnit and Breeze are NOT installed on the host). If `package.json` has
  a `build` script, it runs on Node 22 after `composer install` and the
  output lands in `public/build`.
- **On start** the platform runs `storage:link`, `config:cache`,
  `route:cache` and `view:cache`, then starts PHP-FPM and nginx with
  `public/` as the web root. Config is cached at container start, after
  env vars are loaded — a changed env var takes effect on the next deploy.
  Read env only in config files and use `config()` everywhere else.
- **Logs** go to stderr (`LOG_CHANNEL=stderr`) so they show in the
  dashboard's Logs tab. Container logs disappear on the next deploy.
- **No persistent disk:** files written to `storage/app` are lost on the
  next deploy. This app keeps persistent data in MySQL (papers, analyses,
  full texts) and only uses temp files for PDF downloads, so nothing is
  lost — do not rely on local files for anything durable.
- **Health check:** every deploy requests the health check path (default
  `/`) and only goes live once it returns 2xx/3xx. This app also exposes
  Laravel's `/up` endpoint; set the Health Check Path to `/up` in
  Settings if `/` ever stops returning 2xx/3xx.

## Deploy prep (code) — applied 3 Dec 2026

1. **`bootstrap/app.php` — trust the platform proxy.** Add
   `$middleware->trustProxies(at: '*')` next to the CSRF exclusion.
   HTTPS ends at EthioDeploy's Traefik proxy; without this, `route()` and
   `url()` build `http://` URLs (mixed content, broken assets) and the
   Telegram webhook URL would be `http://` (Telegram requires `https://`).
2. **`config/ai.php` + `OpenAiCompatibleLlmClient` — env-direct LLM mode.**
   Add `'api_key' => env('LLM_API_KEY', '')`. When the key is set, send
   `Authorization: Bearer <key>` to `LLM_BASE_URL` (an OpenAI-compatible
   gateway such as Milionseek or OpenRouter). When it is empty, keep the
   current local-relay behaviour (no header). Base URL and model stay
   env-configurable. Never put a real key in the repo.
3. **`config/telegram.php` + new `HttpTelegramClient` — env-direct
   Telegram mode.** Add `'bot_token' => env('TELEGRAM_BOT_TOKEN', '')`
   and `'mode' => env('TELEGRAM_MODE', 'poll')`. When the token is set,
   call `https://api.telegram.org/bot<token>/...` directly via Guzzle (no
   helper, no vault). When it is absent, keep the helper path. Bind the
   client in `AppServiceProvider` by whether the token is set. Never log
   the token.
4. **New `telegram:webhook` artisan command.** Registers the webhook at
   `APP_URL` + `/telegram/webhook` with `TELEGRAM_WEBHOOK_SECRET`
   (refuses when `APP_URL` is localhost unless `--force`); `--delete`
   removes it. On the host, webhook replaces polling.
5. **Polling gated by mode.** Schedule `telegram:poll` only when
   `TELEGRAM_MODE=poll`; the `telegram:poll` command itself refuses to
   run in webhook mode (a set webhook makes `getUpdates` return 409).
6. **`MendeleyService::isConfigured()` + graceful degradation.** When
   neither the vault helper nor the OAuth app credential is set, status
   reports `not_configured`, save/import answer 503 with a clear message
   pointing at the RIS/BibTeX export fallback, and nothing crashes.
   **Fase 10 (Dec 2026) added full per-user OAuth support on the host**
   (see `docs/PHASE10-STATE.md`): with `MENDELEY_CLIENT_ID` /
   `MENDELEY_CLIENT_SECRET` set, each user connects their own Mendeley
   account in the app and Mendeley works on the host too.
7. **`config/database.php` — `DB_URL` fallback.** The MySQL addon injects
   its connection string as `DATABASE_URL`, but Laravel 11+ reads
   `DB_URL`. Make the `mysql` connection fall back to it:
   `'url' => env('DB_URL', env('DATABASE_URL'))`. (Same for `pgsql` if
   ever used.)
8. **`composer.json` — Redis client.** The default Redis client is
   phpredis; add `"ext-redis": "*"` to `require` so the platform
   installs the extension (alternative: `predis/predis` +
   `REDIS_CLIENT=predis`).
9. **`bin/start.sh` — one start command for web + workers** (see
   "Start command" below). The platform runs the Start command from the
   repo root.
10. **`.env.example`** — lists every deploy env var with placeholders
    only (see the table below). No real values anywhere in the repo.
11. **Tests** for the env-direct LLM/Telegram modes (mocked HTTP, no real
    API calls) and for Mendeley graceful degradation. `composer test`
    must pass fully before pushing.

## Dashboard steps

1. Sign in to EthioDeploy with GitHub and install the EthioDeploy app on
   the `Zulfikar555/ai-research-assistant` repo.
2. Click **New Project** and pick the repo (default branch `main`).
3. Add a **MySQL addon** (512 MB on Free). Its connection string is
   injected as `DATABASE_URL`; the app reads it via the `DB_URL` fallback
   (prep item 7). Do not stay on SQLite — the file is wiped on every
   deploy.
4. Add a **Redis addon** (`REDIS_URL` is injected). Used for the queue
   (and optionally cache/sessions).
5. Set the environment variables (table below) in the project's settings.
6. Set the **Start command** (below) and the **Health Check Path** to
   `/up`.
7. Deploy. Watch the build log. When the health check passes, the app is
   live at `https://<project-slug>.ethiodeploy.app`. Every push to `main`
   redeploys; the old version keeps serving until the new one is healthy.

## Environment variables

Set these in the project's settings (placeholders only — never commit
real values). `APP_KEY` may be left unset on the first deploy: the
platform generates one and saves it to the project env vars. To keep an
existing key, run `php artisan key:generate --show` locally and paste the
whole value including the `base64:` prefix.

| Variable | Value / notes |
|---|---|
| `APP_NAME` | `AI Research Assistant` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://<project-slug>.ethiodeploy.app` |
| `APP_KEY` | `base64:...` (generated, or leave unset for first deploy) |
| `LOG_CHANNEL` | `stderr` |
| `DB_CONNECTION` | `mysql` |
| `DB_URL` | `${DATABASE_URL}` (or leave unset — the app falls back to `DATABASE_URL`) |
| `QUEUE_CONNECTION` | `redis` |
| `REDIS_URL` | injected by the Redis addon |
| `REDIS_CLIENT` | `phpredis` (with `ext-redis` in `composer.json`) |
| `CACHE_STORE` | `database` |
| `SESSION_DRIVER` | `database` |
| `LLM_BASE_URL` | OpenAI-compatible gateway URL, e.g. `https://100milionseek.top/v1` |
| `LLM_API_KEY` | your gateway key (never in the repo) |
| `LLM_MODEL` | e.g. `deepseek-v4.1-flash-free` |
| `OPENALEX_MAILTO` | contact email for the OpenAlex polite pool |
| `CROSSREF_MAILTO` | contact email for Crossref |
| `TELEGRAM_BOT_TOKEN` | bot token from @BotFather (never in the repo) |
| `TELEGRAM_BOT_USERNAME` | `amoeba_agentbot` |
| `TELEGRAM_MODE` | `webhook` |
| `TELEGRAM_WEBHOOK_SECRET` | app-generated random string (see below) |
| `MENDELEY_HELPER_PATH` | leave empty on the host (vault path is local-only; the host uses per-user OAuth below) |
| `MENDELEY_CLIENT_ID` | client ID of the app's own Mendeley app (Fase 10 — register a SECOND Mendeley app at dev.mendeley.com; the vault app's redirect URI must stay `https://agent.meta.ai/api/hatch/oauth/callback`) |
| `MENDELEY_CLIENT_SECRET` | client secret of that Mendeley app (never in the repo) |
| `TELEGRAM_HELPER_PATH` | leave empty on the host (env-direct mode is used) |

`TELEGRAM_WEBHOOK_SECRET` is app-generated, not a provider credential:
generate it locally with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`
and paste the value as the env var. Telegram sends it back in the
`X-Telegram-Bot-Api-Secret-Token` header; the webhook controller rejects
anything else.

## Start command

The queue worker and the scheduler must run **in the same container** as
the web service: addons are private to the project that owns them, so a
separate worker project cannot reach the database or Redis, and
EthioDeploy has no cron service type. Set the Start command to:

```bash
bash bin/start.sh
```

`bin/start.sh` (added by the prep) runs migrations, backgrounds the
worker and the scheduler, then starts the web server:

```bash
#!/usr/bin/env bash
set -e
php artisan migrate --force
php artisan queue:work redis --queue=telegram,academic-search,ai-analysis,mendeley --tries=2 --timeout=300 --sleep=3 &
php artisan schedule:work &
exec ethiodeploy-start
```

One-line equivalent (if you prefer to set it directly in the dashboard
instead of the script):

```bash
php artisan migrate --force && php artisan queue:work redis --queue=telegram,academic-search,ai-analysis,mendeley --tries=2 --timeout=300 --sleep=3 & php artisan schedule:work & ethiodeploy-start
```

The `mendeley` queue was added in Fase 10 (Dec 2026): before that the
worker never listened to it, so Mendeley save/import jobs sat queued
forever on the host.

Background processes are not restarted on their own if they crash — check
the Logs tab after changes. On the host, `schedule:work` has nothing to
do yet: its only job, `telegram:poll`, is disabled in webhook mode (prep
items 4–5). Keep it running so future scheduled jobs work without a
deploy change.

## Telegram webhook registration

After the first deploy (with `TELEGRAM_MODE=webhook`,
`TELEGRAM_BOT_TOKEN` and `TELEGRAM_WEBHOOK_SECRET` set):

```bash
php artisan telegram:webhook
```

This registers `https://<project-slug>.ethiodeploy.app/telegram/webhook`
with Telegram and prints the resulting webhook info. Verify it answers
with the app URL and no pending updates piling up. To go back to polling
(locally), run `php artisan telegram:webhook --delete` and set
`TELEGRAM_MODE=poll`.

Webhook and polling are mutually exclusive on Telegram's side: a set
webhook makes `getUpdates` return 409, and polling while a webhook is set
does nothing useful. The app therefore runs exactly one of them,
selected by `TELEGRAM_MODE`.

## Worker + scheduler

- **Queue worker** (`queue:work redis`, queues `telegram`,
  `academic-search`, `ai-analysis`, `mendeley`): processes Telegram search jobs, AI
  analysis jobs, analysis notifications, and Mendeley save/import jobs.
  Without it, `/search` and `/analyze` from Telegram are accepted but
  never answered, web analyses sit queued, and "Save to Mendeley" never
  completes.
- **Scheduler** (`schedule:work`): runs due tasks every minute, the same
  as a cron entry calling `schedule:run`. EthioDeploy has no cron service
  type — a job has to run on a timer inside a worker process, which is
  what `schedule:work` is.
- **Free-plan sleep:** the web service stops after 30 minutes without
  traffic, and `queue:work` / `schedule:work` stop with it — scheduled
  tasks are skipped and queued jobs wait until a request wakes the app.
  Telegram webhook deliveries wake the app (the request is held up to 30
  seconds while it boots), so the first reply after a quiet spell takes a
  few seconds longer. If the app must stay awake, use Pro ($10/month,
  always on, 1 GB).
- **Low-volume fallback:** `QUEUE_CONNECTION=sync` runs jobs inline
  during the request and needs no worker at all. It makes web requests
  slow (AI analysis takes minutes) and is not recommended once Telegram
  traffic exists — but it is the honest fallback if the worker cannot run.
- **Quotas (Free):** a Background Worker-style always-on process counts
  against the monthly quota of 50 GB-hours of memory and 20 CPU-hours. A
  project that stays over quota for 14 days is stopped until the next
  month or until you upgrade. The in-container worker above is subject to
  the same sleep/quota behaviour as the web service itself.

What was **not** verified: whether the Free plan allows a second service
in one project. Per EthioDeploy's own Laravel guide this is moot — addons
are private to the project, so a separate worker project could not reach
the database or Redis anyway. Workers run in the same container; no
second service is needed or used.

## What runs where

| Feature | Local (this VM) | Hosted (EthioDeploy) |
|---|---|---|
| Auth, projects, journal search, saved papers, RIS/BibTeX export | yes | yes |
| AI literature analysis, keyword research, full-text analysis | LLM via local relay (vault) | LLM via `LLM_API_KEY` + `LLM_BASE_URL` (env-direct) |
| Telegram bot | polling via helper (vault) | webhook via `TELEGRAM_BOT_TOKEN` (env-direct) |
| Mendeley sync | helper (vault) | **per-user in-app OAuth** (Fase 10): each user connects their own Mendeley account; auto-sync on save. Without `MENDELEY_CLIENT_ID`/`SECRET` the panel shows "not configured" and save/import point at RIS/BibTeX export |
| WhatsApp | not built (adapter documented in `docs/PHASE9-STATE.md`) | not built |

## Verification checklist (after first deploy)

1. `https://<project-slug>.ethiodeploy.app/up` returns 200.
2. The home page loads over `https://` with assets (no mixed content —
   proves `trustProxies` + `APP_URL` are right).
3. Register + log in; create a project; search a topic — results come
   back (proves MySQL + queue worker; a search that stays "queued"
   means the worker is not running).
4. Save a paper, export RIS/BibTeX — download works.
5. Run an AI analysis on a saved paper — it completes (proves the LLM
   env-direct mode; check Logs on failure).
6. `php artisan telegram:webhook` output shows the app URL; send
   `/search <topic>` to @amoeba_agentbot and get a reply.
7. Mendeley: with `MENDELEY_CLIENT_ID`/`SECRET` set (second Mendeley app,
   redirect URI `https://<project-slug>.ethiodeploy.app/mendeley/callback`),
   the dashboard panel offers "Hubungkan Mendeley" — connect a Mendeley
   account, save a paper, and confirm it appears in that Mendeley
   library. Without the env vars the panel shows "not configured" (not a
   crash) and the RIS/BibTeX fallback is offered.
8. Push a trivial commit and confirm the redeploy picks it up.

## Free-plan limits (from EthioDeploy's own pages)

- 1 project, 256 MB RAM, 0.5 CPU, 512 MB managed database (MySQL or
  Postgres or Redis addon).
- Sleeps after 30 minutes idle; wakes on the next request (held up to 30
  seconds while booting).
- Monthly quota for always-on background work: 50 GB-hours memory,
  20 CPU-hours. Over quota for 14 days → stopped until next month or
  upgrade.
- Pro ($10/month): always on, 1 GB per container, 5 GB database, custom
  domains. Business ($30/month): 2 GB, 20 GB database, 5 team seats.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| 500 after deploy, nothing in the log viewer | `LOG_CHANNEL` is not `stderr` | Set `LOG_CHANNEL=stderr` and redeploy |
| `No application encryption key has been specified` | `APP_KEY` missing | Let the first deploy generate one, or set it from `key:generate --show` |
| `Vite manifest not found at .../public/build/manifest.json` | Assets never built | `package.json` must have a `build` script (it does — `vite build`); check the build log |
| `Base table or view not found` / missing table | Migrations never ran | Start command must run `php artisan migrate --force` before `ethiodeploy-start` |
| CSS/JS load over `http://`, mixed content | Proxy not trusted | Add `trustProxies(at: '*')` + set `APP_URL` to the `https://` URL |
| `Class "Redis" not found` | phpredis extension missing | Add `"ext-redis": "*"` to `composer.json`, or use `predis/predis` + `REDIS_CLIENT=predis` |
| Changed an env var, app still uses the old value | Config is cached at container start | Redeploy after changing env vars |
| Telegram bot never replies | Worker not running, or webhook not registered | Check Logs; run `php artisan telegram:webhook`; confirm `TELEGRAM_MODE=webhook` |
| Data disappears after every deploy | Still on SQLite | Add the MySQL addon, set `DB_CONNECTION=mysql` + `DB_URL` fallback |

## Sources

- EthioDeploy, "Deploy a Laravel app" — https://ethiodeploy.com/deploy/laravel
- EthioDeploy, "Host a WhatsApp bot" (Background Worker, sleep, health
  check) — https://ethiodeploy.com/deploy/whatsapp-bot
- EthioDeploy, "Chapa payment integration in Laravel" (trustProxies,
  start command, config caching) — https://ethiodeploy.com/blog/tutorials/chapa-payments-laravel
- EthioDeploy alternatives pages (Free-plan quotas, no cron service) —
  https://ethiodeploy.com/alternatives/glitch,
  https://ethiodeploy.com/alternatives/pythonanywhere
- Laravel docs, "Deployment" (config caching, trusted proxies, queues)
