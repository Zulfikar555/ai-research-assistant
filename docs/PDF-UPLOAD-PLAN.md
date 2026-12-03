# PDF Upload Plan — Automatic Open Access PDF Upload to Mendeley

Status: **PLAN ONLY — audit done 2026-12-03, no code written.**
Backup branch: `backup/pre-pdf-upload-20261203` (local only, at 9d4aff3 — see §0).
Owner's order: audit first, back up, explain the changes, then implement gradually.
**Rule for the whole feature: never claim a PDF reached Mendeley until verified
live via the API (`GET /files?document_id=`) AND visually in the Mendeley web library.**

---

## 0. Preconditions / backup

- Branch `backup/pre-pdf-upload-20261203` created at HEAD `9d4aff3` ("Remove
  'You're logged in!' greeting from dashboard"), local only, never pushed.
  Verify: `git log --oneline -1 backup/pre-pdf-upload-20261203`.
- Working tree at audit time: only `M docs/PHASE10-STATE.md` uncommitted
  (background-process edit about the auto-sync proof, unrelated — leave alone).
  The Dashboard.vue greeting removal was committed as `9d4aff3` by the parent
  agent during this audit; the audit did not touch it.
- The VM toolchain was down during the audit (PHP/Composer wiped by a restart);
  **no test suite was run**. The builder must re-run the full suite
  (`COMPOSER_ALLOW_SUPERUSER=1 composer test`, 319 tests at last green run)
  after every step below.

## 1. Official Mendeley API docs — findings (checked 2026-12-03)

Sources (all fetched/read, not from memory):

- Files + Documents tutorials:
  http://dev.mendeley.com/code/core_quick_start_guides.html
- API objects (Documents / Files):
  https://dev.mendeley.com/overview/core_resources.html
- Implicit authorization flow (scope):
  https://dev.mendeley.com/reference/topics/authorization_implicit.html
- Nexla connector doc (scope default, secondary source):
  https://docs.nexla.com/user-guides/connectors/mendeley_api

### 1.1 Upload endpoint — `POST /files` (verified in the official tutorial)

```
POST https://api.mendeley.com/files HTTP/1.1
Authorization: Bearer <access_token>
Link: <https://api.mendeley.com/documents/{document_id}>; rel="document"
Content-Disposition: attachment; filename="report.pdf"
Content-Type: application/pdf
Content-Length: 6123

[raw binary PDF bytes — NOT multipart, NOT JSON]
```

- **Success:** `201 Created`, `Location` header = URL of the new file,
  body = JSON file object:
  `{id, document_id, mime_type, file_name, size, filehash}` (filehash is SHA1).
- **Headers, per the docs:**
  - `Link` — the `document` relationship MUST contain the URL of the intended
    parent document. This is how the file attaches to the entry.
  - `Content-Disposition` — MUST be `attachment`; the `filename` qualifier
    suggests a filename.
  - `Content-Type` — the file's MIME type (`application/pdf` for us).
    Unrecognized types are stored as `application/octet-stream`.
  - `Content-Length` — byte count of the body.
- **Body format:** raw binary bytes. No multipart encoding, no JSON wrapper.
- **Files are IMMUTABLE.** To replace a file: upload a new file, then delete
  the old one (`DELETE /files/{file_id}` — named in the docs; v1 does not need it).

### 1.2 Dedupe — how to tell a document already has a file (verified)

- `GET /files?document_id={document_id}` — empty array `[]` = no file attached.
- `GET /documents?view=client` (or `view=all`) — inspect the document's
  `file_attached` boolean (also available on single-document GET).
- **Re-upload rule (official):** "A document can only attach a file once —
  attempting to re-upload an existing file to a document will generate a
  `400 Bad Request` response." Treat a 400 here as "already attached", not as
  a failure: re-check `GET /files` and adopt the existing file.
- Integrity check (official): after download, verify size / SHA1 against the
  file object's `size` / `filehash`.

### 1.3 Scope — `all` covers file upload (verified)

- Official Implicit-flow docs: "`scope` — The value *must* be `all` permitting
  the manipulation of all API resources." Tokens "provide permissions for your
  client application to manipulate documents and other resources on behalf of
  a Mendeley user and make requests for all API resources."
- The app already requests scope `all`
  (`app/Services/Mendeley/MendeleyOAuthClient.php:21,49` — comment: granular
  scopes are rejected with `invalid_scope`; only `all` works, proven live
  2026-12-03). The vault credential was also granted with scope `all`.
- **Caveat:** scope is granted at authorize time. Every existing token was
  granted with `all`, so no re-authorization should be needed — but the
  first real upload is the proof. A `403` on `POST /files` means the token/app
  lacks permission; the fix would be re-connecting Mendeley (new authorize
  with scope `all`), never a code change.

### 1.4 Size limit — NOT documented (explicit gap)

- **The official API docs state no per-file size limit for `POST /files`.**
  Searches for a limit only turn up other products (Mendeley Data: 10 GB per
  dataset — a different API at `api.data.mendeley.com`, irrelevant here) and
  third-party reports of a 2 GB total free cloud-storage quota per account
  (unverified against official docs).
- **Binding constraint is therefore the app's own:** FullTextService caps
  downloads at 20 MB (`config/ai.php` `full_text.max_pdf_mb`, default 20).
  A PDF larger than 20 MB never reaches the upload step, which keeps us safely
  under any plausible Mendeley per-file limit.
- The live probe (Step 0) must watch for `413` / `400` on a real file. If a
  mid-size PDF (10–20 MB) is ever rejected, treat it as a permanent honest
  failure (`pdf_failed`, "PDF terlalu besar untuk Mendeley") — do not retry.

### 1.5 Accept header — UNKNOWN, must be probed (the 406 lesson)

- The docs' `POST /files` example shows **no `Accept` header at all**.
- This app learned the hard way (live 406, 2026-12-03, hotfix `7decf7e`):
  Mendeley answers `406` to `Accept: application/json` on `/profiles/me` AND
  `/documents`, and to the vendor media type on `/profiles/me`. The proven-safe
  value for reads is wildcard `*/*`.
- **Plan: send `Accept: */*` on the upload and list-files calls, and verify
  with the tiny-file probe (Step 0) before building on it.**
- **Do NOT send the vendor document media type
  (`application/vnd.mendeley-document.1+json`) on the file upload.**
  `Content-Type` must be `application/pdf` (the file's MIME type). The docs'
  `POST /documents`-from-PDF example confirms: a PDF upload uses
  `Content-Type: application/pdf`, never the vendor type.
- **Alternative route, NOT ours:** `POST /documents` with
  `Content-Type: application/pdf` + `Content-Disposition` + binary body creates
  a document FROM a PDF (metadata extracted from catalog/PDF). We already have
  the document from the metadata sync, so `POST /files` is the correct route.

### 1.6 Rate limiting

- `429` exists on the API; the app already maps it to
  `MendeleyRateLimitedException` (default `retryAfter` 60 s) and releases the
  job back to the queue once. The upload path reuses that exact pattern.
- Improvement noted for the builder: `HttpMendeleyClient::send()` does not
  surface the `Retry-After` response header — it always falls back to 60 s.
  Parsing it when present is a small, safe win (same file, same method).

---

## 2. Audit — how metadata sync works today (no PDF anywhere)

### 2.1 The flow (end to end)

1. **Dispatch sites (only two, both untouched by this feature):**
   - Auto: `app/Http/Controllers/SavedPaperController.php:116-118` — on a
     newly saved paper, when `MendeleyService::autoSyncEnabled($user)` is true,
     it calls `startSyncLog(..., 'export')` then `SaveToMendeley::dispatch($saved->id)`.
   - Manual: `app/Http/Controllers/MendeleyController.php:104-105` — "Simpan
     ke Mendeley" button: same `startSyncLog` + dispatch, returns 202 `queued`.
2. **Job:** `app/Jobs/SaveToMendeley.php` — `tries = 2`, `timeout = 120`,
   queue from `config('mendeley.queue', 'mendeley')`. `handle()`:
   - Row gone → return. `mendeley_document_id` already set → `markExportDone()`
     (closes the pending log, no API call).
   - Else `MendeleyService::savePaper($saved)`; `MendeleyRateLimitedException`
     → `release($exception->retryAfter)` once; any other
     `MendeleyUnavailableException` → logged, never fatal.
3. **Service:** `app/Services/Mendeley/MendeleyService.php:191-274`
   (`savePaper`):
   - `requireConnected()` (configured + connection status `connected`).
   - Idempotency: non-null `mendeley_document_id` → return `already_saved`.
   - Cross-project dedupe: another `SavedPaper` with the same `paper_id` and
     a non-null id → reuse that id, no new document.
   - `addDocument([title, type=journal, doi, authors, year, source, abstract])`
     → on success stores `mendeley_document_id`, writes a `done` sync log
     (`direction='export'`), touches `last_sync_at`.
   - Failures write a `failed` sync log with an honest message and throw.
4. **Clients** (resolved per user by `MendeleyClientFactory::forUser`):
   - OAuth users → `HttpMendeleyClient` (direct HTTPS, auto token refresh
     proactively + once on 401, browser UA, wildcard `Accept` for reads,
     vendor media type only for `POST /documents`).
   - Everyone else → container default: locally the vault helper
     (`ProcessMendeleyClient` → `bin/mendeley.py`), in tests a fake.
   - **Vault path is metadata-thin:** `ProcessMendeleyClient::addDocument`
     sends only `title`/`doi`/`type` to the helper — authors/year/source/
     abstract are dropped there (the helper has no flags for them). Production
     (OAuth) sends the full payload.
5. **Logs/status:** `mendeley_sync_logs` (`user_id, project_id, saved_paper_id,
   direction import|export, status running|done|failed|partial, counts,
   message ≤500 chars`). `finishSyncLog()` closes the latest `running` log for
   the scope or creates a final one. The UI polls
   `MendeleyController::saveStatus` (`:111-136`): `saved` when the document id
   is set, else the latest export log's status (`running` → Vue shows
   `queued`; `failed` → `failed` + message).
6. **Queue on the host:** `bin/start.sh:12` —
   `queue:work redis --queue=telegram,academic-search,ai-analysis,mendeley
   --tries=2 --timeout=300 --sleep=3`. The `mendeley` queue already runs;
   **no `start.sh` change is needed**. Note the worker-level `--tries=2` and
   `--timeout=300` cap whatever the job declares.
7. **UI:** `SaveToMendeleyPanel.vue` polls the status endpoint every 3 s;
   states `none | queued | saved | failed` with labels in Indonesian.
   `MendeleyConnectionPanel.vue` shows connection status + the auto-sync
   toggle (connection-level, untouched by this feature).

### 2.2 The PDF side today (the legality gate — reuse, don't rebuild)

- `app/Services/AiAnalysis/FullTextService.php` — the ONLY legal PDF source:
  - `resolvePdfUrl(Paper)` (`:36-48`): stored `pdf_url` **only when
    `open_access` is true**, else a fresh Unpaywall lookup by DOI (honoured
    only when `is_oa` + `url_for_pdf` present). Returns `null` when no legal
    OA PDF is known.
  - `download(Paper $paper, string $path)` (`:57-130`): provider URL first,
    then lazy Unpaywall fallback (only when source was `provider` and a DOI
    exists). Returns `['source','url']` or `['error', 'unavailable'?]`.
    Throws `ProviderRateLimitedException` on Unpaywall 429.
  - `downloadPdf()` (`:283-336`): streamed to a temp file, 60 s timeout,
    **20 MB cap** (`config/ai.php` `full_text.max_pdf_mb`), rejects
    `text/html` and empty files.
  - Temp-file pattern (from `fetch()`): `tempnam(sys_get_temp_dir(), 'oa-pdf-')`
    + `@unlink` in `finally`. The upload job MUST copy this pattern.
  - `download()` does NOT touch any `PaperFullText` row — it is reusable by
    the upload job as-is.
- `Paper` model: `open_access` (bool), `pdf_url`, `pdf_status`
  (`available|limited|unavailable`). Note `pdf_status` on **papers** is the
  provider's PDF-availability flag — do not confuse it with the new
  **per-saved-paper upload status** proposed in §3.
- The journal-download route already streams `FullTextService::download()`
  to the user; the upload job is the second consumer of the same method.

### 2.3 What does NOT exist yet (the gaps this feature fills)

- No file methods anywhere: `MendeleyClientInterface` has exactly 5 methods
  (`profile, listDocuments, getDocument, addDocument, deleteDocument`).
  `tests/Support/FakeMendeleyClient.php` implements the same 5.
- No PDF-upload code in `HttpMendeleyClient` (its private `send()` only
  handles JSON bodies — `['json' => $body]` — a raw-binary variant is needed).
- No file commands in the vault helper (`bin/mendeley.py`: only
  `profile / documents / document / add-document / delete-document`).
- No per-saved-paper PDF status anywhere (no column, no log direction for it).
- No `DELETE /files/{id}` usage anywhere (only needed for a future replace flow).

### 2.4 Hook point (where the PDF step attaches without touching metadata)

**`app/Jobs/SaveToMendeley.php::handle()`, immediately after
`$service->savePaper($saved)` returns successfully** — dispatch the new
`UploadPdfToMendeley` job there. Reasons:

- Both dispatch sites (auto + manual) flow through this one job, so both get
  PDF upload for free; the controllers stay untouched.
- `savePaper()` itself is never modified: its return value
  (`already_saved`, `mendeley_document_id`) is the only input the upload job
  needs, and the metadata path's tests keep passing unchanged.
- The upload job runs even when `already_saved` is true (document exists but
  the PDF may never have been attached) — its own dedupe (§4) makes that safe.
- If `savePaper()` throws, nothing is dispatched: metadata failure never
  triggers a PDF attempt. If the metadata document id is later reused
  cross-project, the upload job's dedupe adopts the existing file (§4).

---

## 3. Data model — where the new statuses live

### 3.1 Recommendation: new columns on `saved_papers` (not just logs)

Add a migration (number it after the current latest, `000018` at audit time):

| Column | Type | Meaning |
|---|---|---|
| `pdf_status` | `string(20), nullable` | `null` = never attempted (incl. all legacy rows); `pending` = download/upload in flight; `uploaded` = file attached; `unavailable` = no legal OA PDF (or OA check says none); `failed` = upload failed (see message in the log). |
| `mendeley_file_id` | `string(100), nullable` | File id returned by `POST /files` (201 body `id`, also in the `Location` header). Set only when `uploaded`. This column IS the local dedupe flag. |
| `pdf_filehash` | `string(64), nullable` | SHA1 of the uploaded bytes (from the 201 body `filehash`), for the integrity check against `sha1_file()` of the downloaded PDF. Optional but cheap — include it. |

Also add both names to `SavedPaper::$fillable`.

**Why columns, not `mendeley_sync_logs`:**

- The UI polls per-paper status via `saveStatus`, which reads the row: a
  column is one cheap read; reconstructing PDF state from logs would mean
  log archaeology on every poll.
- The column IS the dedupe flag (`mendeley_file_id` set → never upload again)
  with no API call.
- Logs stay the audit trail (see §3.2), not the source of truth — exactly the
  same split as `mendeley_document_id` today.

### 3.2 Logs: new direction value, same table

- Reuse `mendeley_sync_logs` with a new `direction` value **`pdf_upload`**
  (10 chars — fits the existing `string(10)` column exactly). `finishSyncLog`
  already scopes by direction, so a PDF log never collides with the metadata
  `export` log for the same paper. Statuses reuse the existing vocabulary
  (`running | done | failed`, plus `partial` if ever needed).
- The user-facing five states map like this (UI derives them, nothing extra
  is stored):

| User-facing state | Condition |
|---|---|
| Metadata synced | `mendeley_document_id` set AND `pdf_status` IS NULL |
| PDF upload pending | `pdf_status = 'pending'` |
| PDF uploaded | `pdf_status = 'uploaded'` ( + `mendeley_file_id` set) |
| PDF unavailable | `pdf_status = 'unavailable'` |
| PDF upload failed | `pdf_status = 'failed'` (message in the latest `pdf_upload` log) |

- `pdf_status` is deliberately PDF-only; "metadata synced" is derived from
  the document id, so no redundant state is stored.

### 3.3 Config additions (`config/mendeley.php`, env-overridable)

- `pdf_upload` array: `enabled` (default `true` — kill-switch without a
  deploy), `max_attempts` (default `3`, mirrors the job's `$tries`),
  `retry_backoff_seconds` (e.g. `[60, 300]`), `filename_max_length` (100).
- The 20 MB download cap stays in `config/ai.php` (`full_text.max_pdf_mb`) —
  do not duplicate it; the upload job must respect a PDF larger than the
  Mendeley-side limit by failing honestly (see §5).

---

## 4. Exact changes per file

### 4.1 New files

| File | Purpose |
|---|---|
| `app/Jobs/UploadPdfToMendeley.php` | The upload job (see §4.3). Queue `mendeley`, `tries = 3`, `timeout = 300` (must stay ≤ worker `--timeout=300`). |
| `database/migrations/2026_12_03_000018_add_pdf_status_to_saved_papers_table.php` | The three columns (§3.1) + `down()` dropping them. |
| `tests/Unit/HttpMendeleyClientTest.php` | Header/body assertions for `uploadFile`/`listFiles` with `Http::fake()` (§7). |
| `tests/Unit/UploadPdfToMendeleyTest.php` (or extend `MendeleyServiceTest`) | Service + job unit tests (§7). |
| `docs/PHASE11-STATE.md` (at the end) | Feature record, same shape as PHASE10-STATE.md. |

### 4.2 Modified files

**`app/Services/Mendeley/MendeleyClientInterface.php`** — add two methods:

```php
/** @return MendeleyResult with data = list of raw Mendeley files for the document */
public function listFiles(string $documentId): MendeleyResult;

/**
 * Upload raw PDF bytes as a file attached to the document.
 * @return MendeleyResult with data = the created Mendeley file object
 */
public function uploadFile(string $documentId, string $path, string $filename): MendeleyResult;
```

**`app/Services/Mendeley/HttpMendeleyClient.php`** — implement both:

- `listFiles()`: `GET /files?document_id={id}`, wildcard `Accept: */*`,
  returns the decoded JSON array (empty = none). Goes through `request()` so
  the 401-refresh path applies.
- `uploadFile()`: needs a **raw-binary variant** of the private `send()`.
  The current `send()` only handles JSON bodies. Add a `sendBinary()` (or
  extend `send()` with a raw-body parameter) that sends:
  `Authorization: Bearer`, `User-Agent` (browser-like, as everywhere),
  `Accept: */*`, `Link: <https://api.mendeley.com/documents/{id}>; rel="document"`,
  `Content-Disposition: attachment; filename="{sanitized}.pdf"`,
  `Content-Type: application/pdf`, `Content-Length: filesize($path)`,
  body = file bytes (≤ 20 MB by construction — `file_get_contents` is
  acceptable at this size; do not stream-chunk in v1).
  Parse the 201 body (`id`, `filehash`, `size`, `file_name`) into
  `MendeleyResult::success(201, $data)`; map `400` (already attached) to a
  distinct signal the service can adopt on — see §5 — `403`/`404`/`413` to
  the existing failure mapping; `429` → `rateLimited: true`.
  Filename: slug of the paper title (ASCII, max 100 chars) + `.pdf`;
  fall back to `paper-{paper_id}.pdf` when the title slug is empty.
- `request()` must route the binary call through the same
  `ensureFreshToken()` + one-retry-on-401 logic as JSON calls.

**`app/Services/Mendeley/ProcessMendeleyClient.php`** (vault path) — implement
both interface methods as explicit "not supported" results
(`MendeleyResult::failure(null, 'Upload PDF tidak didukung pada jalur vault
lokal.')`), with NO helper change in v1. The service treats this as
"skip, leave `pdf_status` NULL" (§4.4), so local vault syncs behave exactly
as today. Helper subcommands (`files`, `upload-file`) are a clearly-marked
optional Step 8, not v1 scope.

**`tests/Support/FakeMendeleyClient.php`** — scriptable `listFiles` /
`uploadFile` fakes (configurable return values + `callsTo()` coverage), same
shape as the existing five methods.

**`app/Services/Mendeley/MendeleyService.php`** — add one method, touch nothing
else:

```php
/** Attach the legal OA PDF of an already-saved paper to its Mendeley entry.
 *  Never throws for "no PDF" — that is a recorded 'unavailable' outcome.
 *  @throws MendeleyRateLimitedException (job releases + retries)
 *  @throws MendeleyUnavailableException (only for unexpected API failures) */
public function uploadPdf(SavedPaper $saved): array
```

Behaviour (exact order):

1. `requireConnected($user)` — same gate as `savePaper`.
2. No document id → return `['skipped' => true]` (nothing to attach to).
3. Local dedupe: `mendeley_file_id` set OR `pdf_status === 'uploaded'` →
   return `['already_uploaded' => true]` (no API call).
4. Resolve the client: if it is NOT an `HttpMendeleyClient` (vault path) →
   return `['skipped' => true, 'reason' => 'vault']` and leave `pdf_status`
   NULL (metadata-only, as today).
5. Cross-project reuse: another `SavedPaper` with the same `paper_id` and a
   non-null `mendeley_file_id` → copy the id + `pdf_status='uploaded'` onto
   this row, return `['already_uploaded' => true]`. (Mirrors `savePaper`'s
   cross-project document reuse.)
6. Remote dedupe: `listFiles($documentId)` — non-empty array → adopt the
   first file (`mendeley_file_id`, `pdf_filehash`, `pdf_status='uploaded'`),
   write a `done` `pdf_upload` log ("PDF sudah terlampir di Mendeley"),
   return. If the list call itself is rate-limited → throw
   `MendeleyRateLimitedException`; if it fails otherwise → throw
   `MendeleyUnavailableException` (job retries; do NOT mark `failed` yet).
7. Set `pdf_status='pending'` + start a `pdf_upload` sync log (`running`).
8. Download: `FullTextService::download($paper, $tmpPath)` with
   `$tmpPath = tempnam(sys_get_temp_dir(), 'oa-pdf-')`, deleted in `finally`
   (copy `FullTextService::fetch()` exactly).
   - `['unavailable' => true]` → `pdf_status='unavailable'`, finish log
     `done` with message "Tidak ada PDF open access untuk paper ini.",
     return `['unavailable' => true]`. Metadata is untouched.
   - `['error' => ...]` (other errors): transient-looking (network/5xx/timeout)
     → throw `MendeleyUnavailableException` so the job retries; permanent
     ("PDF terlalu besar") → `pdf_status='failed'` + log, return.
     Distinguish by message prefix — keep the list of permanent signals in
     one place in the service (see §5).
   - `ProviderRateLimitedException` from Unpaywall → let it bubble: the job
     catches it and releases (mirrors `FetchFullText`).
9. Upload: `uploadFile($documentId, $tmpPath, $filename)`:
   - 201 → store `mendeley_file_id`, `pdf_filehash` (verify
     `sha1_file($tmpPath)` matches the returned `filehash`; on mismatch log
     a warning but do NOT fail — the docs guarantee byte-for-byte storage),
     `pdf_status='uploaded'`, finish log `done` ("PDF terunggah ke Mendeley
     (file {id}, {size} byte)."), `touchSync($user)`.
   - 400 "already attached" → do NOT fail: re-run step 6's `listFiles` and
     adopt the file; if the list is still empty, mark `failed` with the
     honest message (something is genuinely wrong).
   - 429 → throw `MendeleyRateLimitedException`.
   - 403/404/413/other → `pdf_status='failed'` + log with Mendeley's message,
     return `['failed' => true]` (no exception — the job must not retry
     permanent failures; see §5).

**`app/Jobs/SaveToMendeley.php`** — one addition, in `handle()` after
`$service->savePaper($saved);` succeeds:

```php
UploadPdfToMendeley::dispatch($saved->id);
```

No other change. The existing `catch` blocks stay exactly as they are — a
metadata failure still dispatches nothing. (Dispatch also happens on the
`already_saved` early-return path? No — that path returns before `handle()`
reaches `savePaper()`. The upload dispatch must ALSO be added there: when
`mendeley_document_id` is already set, `markExportDone()` runs and then the
upload job is dispatched. Both places, same one-liner.)

**`app/Jobs/UploadPdfToMendeley.php`** (new) — mirror `SaveToMendeley`'s shape:

```php
public int $tries = 3;
public int $timeout = 300; // ≤ worker --timeout=300
// queue: config('mendeley.queue', 'mendeley')
handle(MendeleyService $service, FullTextService $fullText): void
```

- Row gone → return. No `mendeley_document_id` → return (nothing to attach to).
- `pdf_status === 'uploaded'` or `mendeley_file_id` set → return (dedupe).
- Try `$service->uploadPdf($saved)`:
  - `MendeleyRateLimitedException` → `release($exception->retryAfter)` while
    attempts remain (same pattern as `SaveToMendeley`); on the final attempt
    mark `pdf_status='failed'` via a small service method or a direct update
    + log (do not leave it `pending` forever — a stuck `pending` is a lie).
  - `ProviderRateLimitedException` (Unpaywall) → `release(60)` while attempts
    remain, else `pdf_status='failed'`.
  - `MendeleyUnavailableException` → retry while attempts remain
    (`release(60)` then `release(300)` — use `$this->attempts()` to pick the
    delay), else `pdf_status='failed'` + log. NOTE: `uploadPdf()` itself
    converts permanent failures into `failed` without throwing, so an
    exception here means "transient or unexpected" by construction.
- `failed()` → log `mendeley.pdf_upload.failed` (same shape as
  `SaveToMendeley::failed()`).

**`app/Models/SavedPaper.php`** — add `pdf_status`, `mendeley_file_id`,
`pdf_filehash` to `$fillable`.

**`app/Http/Controllers/MendeleyController.php`**:

- `saveStatus()` (`:111-136`): add `pdf_status` and `mendeley_file_id` to the
  `saved` response, and to the log-based response (read the latest
  `pdf_upload` log for that paper when the export log says `done` but the
  PDF state is newer — simplest correct rule: always include the row's
  `pdf_status`/`mendeley_file_id` in every response shape).
- `store()` (`:104-105`): when the paper is ALREADY saved
  (`mendeley_document_id` set) and `pdf_status === 'failed'`, dispatch
  `UploadPdfToMendeley` again instead of a silent no-op (this is the manual
  retry). Do NOT re-dispatch from `unavailable` (it would just fail again
  until the OA status changes) — the button in the UI only appears for
  `failed`. Rate-limit the endpoint as the existing `store` route is
  (check `routes/web.php` — the `mendeley.store` route already has a
  throttle; reuse it).

**`resources/js/Components/SaveToMendeleyPanel.vue`**:

- After the `saved` block, render a second status line for the PDF, driven by
  the new `pdf_status` field from the poll response:
  - `null` → "Metadata tersimpan. PDF belum dicoba." (only shown while the
    upload job may still be queued — the poll keeps running while
    `pdf_status` is `null` or `pending`, same 3 s interval).
  - `pending` → "Mengunggah PDF open access ke Mendeley…".
  - `uploaded` → "PDF terlampir di Mendeley" (+ file id in small text).
  - `unavailable` → "Tidak ada PDF open access untuk paper ini — metadata tetap tersimpan."
  - `failed` → "Gagal mengunggah PDF." + error + a **"Coba lagi"** button
    (calls the retry path in `store()`).
- Add the five Indonesian labels to `statusLabels`; keep the existing
  `queued/saved/failed` metadata labels untouched.
- No change to `MendeleyConnectionPanel.vue` in v1 (connection-level panel).

### 4.3 What is deliberately NOT changed

- `MendeleyService::savePaper()` — not one line.
- `addDocument()` payloads (both clients) — the metadata document is created
  exactly as today.
- The two dispatch sites (`SavedPaperController@store`,
  `MendeleyController@store`) — the upload chain hangs off the job, not the
  controllers.
- `config/ai.php` full-text caps (20 MB / 60 s) — the upload reuses them.
- `bin/start.sh` — the `mendeley` queue already runs.
- No new OAuth scope, no app re-registration, no token migration.

---

## 5. Retry, failure taxonomy, and dedupe (exact rules)

### Retry policy

| Failure | Action |
|---|---|
| Mendeley `429` (metadata or file call) | `release(retryAfter)` (default 60 s), once per attempt; final attempt → `pdf_status='failed'` + log. |
| Unpaywall `429` (`ProviderRateLimitedException`) | `release(60)`, while attempts remain; final → `failed`. |
| Network / timeout / Mendeley `5xx` / list-files failure | `release(60)` on attempt 1, `release(300)` on attempt 2; attempt 3 fails → `failed`. |
| Permanent: `400` already-attached | NOT a failure — adopt via `listFiles` (§4.2 step 9). |
| Permanent: `403` (no permission), `404` (document gone), `413` (too large), "PDF terlalu besar" from the downloader | `pdf_status='failed'` immediately, no retry, honest message in the log. |
| No OA PDF (`unavailable`) | NOT a failure — `pdf_status='unavailable'`, metadata intact, no retry. |

- `$tries = 3` on the job; the worker-level `--tries=2` in `bin/start.sh`
  caps effective attempts at 2 on the host — **the builder must decide:
  raise the worker `--tries` to 3, or accept 2 attempts for this job.**
  Record the decision in PHASE11-STATE.md. (The metadata job lives with
  `--tries=2` today; the PDF job wants one more chance because it has two
  failure domains — download + upload.)
- A `pending` row must never stay `pending` after the job's final attempt:
  the job's last-attempt path always writes a terminal status
  (`uploaded | unavailable | failed`).

### Dedupe (three layers, in order)

1. **Local flag:** `mendeley_file_id` set or `pdf_status='uploaded'` → skip,
   zero API calls. Also the job's first lines (`mendeley_document_id` null →
   return) prevent orphan uploads.
2. **Cross-project:** same `paper_id` elsewhere with a file id → copy id +
   status (mirrors the metadata reuse in `savePaper()`).
3. **Remote check:** `GET /files?document_id=` before every upload; non-empty
   → adopt. Plus the 400-adopt fallback (§4.2 step 9) for the race where two
   jobs pass the check simultaneously.

---

## 6. Risks + open questions

1. **Accept header on `POST /files` is unverified.** Docs show none; `*/*` is
   the best guess from the 406 fix. A `406` blocks the whole feature until
   the right value is found. Mitigation: Step 0 probe first (tiny file).
2. **Scope `all` should cover `/files`, but a `403` is possible** if the app
   registration or an old token lacks it. Mitigation: probe first; fix is
   re-connect (new authorize), not code. Note: the user's own tokens were all
   granted with scope `all`.
3. **No documented per-file size limit.** Our 20 MB download cap is the only
   guard. A 10–20 MB PDF could still be rejected by Mendeley. Mitigation:
   permanent-failure handling (§5); optional mid-size probe in Step 0.
4. **Mendeley account storage quota** (reported 2 GB free, unofficial) is
   invisible to the API — no endpoint reports remaining quota. Repeated
   uploads could silently start failing when full. The plan has no fix for
   this; record it as a known monitoring gap (the `failed` log message will
   be the signal).
5. **Vault path has no file support in v1** (by design — production is OAuth).
   Local dev cannot exercise the upload path except through tests + the
   probe script. If the user later wants local parity, Step 8 adds helper
   subcommands (`files`, `upload-file`) + connector-doc updates.
6. **Timeout vs. 20 MB:** download (60 s) + upload on a slow link can exceed
   the 300 s job/worker timeout; a kill mid-upload + retry is safe ONLY
   because the retry re-runs the `GET /files` check and adopts the file.
   Never remove that check.
7. **Temp-file hygiene:** every code path that creates the temp PDF must
   delete it (`finally`, as in `FullTextService::fetch()`). A leaked 20 MB
   file per failed job would fill the small VM disk.
8. **Privacy:** PDF bytes transit the server (temp file, deleted after use) —
   same as the existing journal-download feature; no new retention. The file
   lands in the USER'S OWN private Mendeley library, not a shared space.
9. **Mendeley filehash mismatch:** if `sha1_file()` of the download differs
   from the 201 `filehash`, log a warning but do not fail (docs guarantee
   byte-for-byte storage; a mismatch would indicate a proxy/transfer issue
   worth knowing about, not a sync failure).
10. **Open question — filename:** the `Content-Disposition` filename is only a
    suggestion; Mendeley may rename. The plan uses a title slug; if the live
    probe shows Mendeley ignoring it, drop the concern (the file id, not the
    name, is the source of truth).

---

## 7. Tests to add (builder must keep the 319 existing tests green)

- **Unit — `HttpMendeleyClientTest` (new):** `uploadFile` sends raw bytes
  (assert `Content-Type: application/pdf`, `Content-Disposition` with the
  filename, `Link: <.../documents/{id}>; rel="document"`,
  `Content-Length` = filesize, body = exact bytes) via `Http::fake()`;
  201 → success with parsed file object; 400 → adopt-signal; 429 →
  `rateLimited`; 401 → token refresh then retry (binary path included).
  `listFiles` parses `[]` and a one-file array.
- **Unit — `MendeleyServiceTest` (extend):** `uploadPdf()` — happy path
  (download stubbed → upload stubbed → columns set + `done` log); no OA PDF
  → `unavailable`, metadata columns untouched; already-uploaded → zero client
  calls; cross-project file reuse; remote-adopt via `listFiles`; 400-adopt;
  rate-limit throws; vault client → skipped with NULL status; missing
  document id → skipped.
- **Feature — `MendeleyTest` (extend):** save paper (fake client) → job chain
  dispatches the upload job (assert via `Queue::fake()` or the fake client's
  `callsTo()`); `saveStatus` JSON includes `pdf_status` + `mendeley_file_id`;
  manual retry endpoint re-dispatches only from `failed`.
- **Job test — `UploadPdfToMendeley`:** missing row → no-op; missing document
  id → no-op; temp file is deleted after success AND after failure
  (assert `! file_exists($tmp)` — use a fixed temp path the test can check);
  final-attempt failure leaves a terminal status, never `pending`.
- **No changes** to `FullTextService` tests (the download path is reused
  as-is) or to `SaveToMendeley` tests (its behaviour is unchanged — the new
  dispatch is asserted in the feature test, not by rewriting the job test).

---

## 8. End-to-end test plan (live, manual — no claim without verification)

### 8.1 Test paper (VERIFIED 2026-12-03 — do not substitute without re-verifying)

**arXiv 1706.03762 — "Attention Is All You Need" (Vaswani et al., 2017)**

- `curl -I https://arxiv.org/pdf/1706.03762` → **HTTP 200,
  `content-type: application/pdf`** (checked during this audit).
- OpenAlex: DOI `10.48550/arXiv.1706.03762`, `is_oa: true`, title matches —
  the app's OpenAlex provider will return it as OA with a `pdf_url`.
- In-app path: search "Attention Is All You Need" → save to a throwaway test
  project ("PDF Upload Test") with auto-sync ON → metadata syncs → upload job
  runs.

**Verify ALL of these before calling it done:**

1. `GET /files?document_id={id}` (vault helper or curl with the user's token)
   returns exactly 1 file; its `size` equals the arXiv PDF's byte size and
   its `filehash` equals `sha1_file()` of the downloaded PDF.
2. In the Mendeley web library, the entry shows a PDF attached (open the entry,
   confirm the file is listed / previewable).
3. Download the file back from Mendeley (`GET /files/{file_id}` → 303 → S3)
   and byte-compare with the arXiv original.
4. Re-save the same paper in a SECOND project → no duplicate document, no
   duplicate file (both rows share the same `mendeley_document_id` and
   `mendeley_file_id`).

### 8.2 Negative controls (same session)

- **Paywalled paper:** "Ürogenital Sistem Anatomisi"
  (DOI `10.37609/akya.3789.c861`, already in the user's library as document
  `7ebb4273-…` from the 2026-12-03 auto-sync proof) → save again in the test
  project → `pdf_status='unavailable'`, metadata intact, no upload attempted.
- **Forced failure:** temporarily point the paper at a dead PDF URL (or
  disconnect Mendeley mid-run in a test project) → `pdf_status='failed'` +
  honest log message → press "Coba lagi" → `uploaded`.
- **Duplicate race:** dispatch the upload job twice for the same paper in a
  row → exactly one file in Mendeley afterwards.

### 8.3 Step 0 — live probe (DO THIS FIRST, before writing feature code)

With the user's OAuth token (vault helper `mendeley.py` can already call the
API; add a one-off throwaway document + tiny 1-page PDF):

1. Create a throwaway document (`POST /documents`, metadata only).
2. `POST /files` with a ~50 KB test PDF, `Accept: */*` → expect `201` +
   `Location` + JSON file object. If `406`, try `Accept: application/pdf`,
   then no `Accept` — record which one works in PHASE11-STATE.md.
3. `GET /files?document_id=` → expect 1 file. `DELETE /files/{id}` → expect
   `204`. Delete the throwaway document. If any step fails with `403`,
   stop: scope/permission issue, not a code issue — report it before
   proceeding.
4. (Optional) Repeat with a ~15 MB PDF to probe the size boundary.

---

## 9. Implementation order (small steps, each testable, metadata never broken)

| Step | Work | Done when… |
|---|---|---|
| **0** | Live probe (§8.3) with a tiny PDF + throwaway doc. | 201 + list + delete all proven; the working `Accept` value is written down. GO/NO-GO gate for the whole feature. |
| **1** | Migration `000018` (3 columns) + `SavedPaper::$fillable` + migration test (up/down). | `composer test` green; no behaviour change; `pdf_status` NULL on all existing rows. |
| **2** | Interface + `HttpMendeleyClient::listFiles/uploadFile` (+ binary `send` variant) + `FakeMendeleyClient` + `ProcessMendeleyClient` stubs + unit tests (§7). | Unit tests green; **no caller yet** — dead code, zero user impact. |
| **3** | `MendeleyService::uploadPdf()` + `UploadPdfToMendeley` job + unit/job tests (§4.2, §5, §7). | Unit tests green; still no caller — the feature cannot run yet. |
| **4** | Chain: dispatch from `SaveToMendeley::handle()` (both paths) + feature tests. | Existing 319 tests green; a saved OA paper now uploads end-to-end in tests; metadata-only papers behave exactly as before. |
| **5** | `saveStatus` JSON + `SaveToMendeleyPanel` five states + manual retry (`store()` re-dispatch from `failed`) + feature tests. | UI shows the PDF state; retry works from `failed` only. |
| **6** | Live E2E (§8.1 + §8.2) on the test project with the user's real account. | API + web-library + byte-compare all pass; negative controls pass. **No claim of success before this step.** |
| **7** | Docs (`docs/PHASE11-STATE.md`, DECISION-MVP § if needed, README feature line), commit, push, deploy, verify live on the user's real project. | Live deploy healthy; one real paper shows `PDF uploaded` in the UI. |
| **8** | (Optional follow-up) Vault-helper file support (`mendeley.py` `files` + `upload-file` subcommands + connector doc) for local parity. | Only if the user asks for it. |

**Rollback at any step:** the feature is additive — reverting the migration
(`migrate:rollback` for `000018`) + removing the dispatch line in
`SaveToMendeley::handle()` restores pure metadata sync. The backup branch
`backup/pre-pdf-upload-20261203` restores the pre-feature tree.
