# Fase 11 — Automatic Open Access PDF Upload to Mendeley

**Status: DONE + VERIFIED LIVE 2026-12-03.** Spec: `docs/PDF-UPLOAD-PLAN.md`
(authoritative; this file records what was actually built and verified).
Backup branch `backup/pre-pdf-upload-20261203` (at 9d4aff3) untouched.

## What it does

After a paper's metadata is saved to Mendeley, the app now also attaches
the paper's **legal open-access PDF** to the same Mendeley entry — in the
background, never blocking the search or the metadata save.

- PDF source is **only** `FullTextService::download()` (provider OA link,
  Unpaywall fallback by DOI). Never paywall, never piracy. A paper with
  no OA PDF keeps its metadata exactly as before.
- Five states on the saved paper (`saved_papers.pdf_status`):
  `NULL` = metadata only (upload not attempted on this path),
  `pending` = upload in flight, `uploaded`, `unavailable` (no OA PDF),
  `failed` (upload failed, retryable). The saved-paper page shows all
  five, with a "Coba lagi unggah PDF" button only from `failed`.
- Dedupe on three levels: local flags (`mendeley_file_id` /
  `pdf_status='uploaded'`), cross-project reuse (same `paper_id` with a
  file elsewhere), and a live `GET /files?document_id=` check before
  every upload. A 400 re-upload is treated as "already attached" and
  adopted, never as a failure.
- Retry policy: Mendeley/Unpaywall 429 releases with the server's
  `Retry-After`; transient failures release 60 s then 300 s
  (`config/mendeley.php: pdf_upload.retry_backoff_seconds`); the final
  attempt always leaves a terminal status — no row is ever stuck on
  `pending`. Permanent failures (oversize PDF, HTML link, empty file,
  Mendeley 403/404/413) fail immediately with an honest message.
- Kill-switch: `config('mendeley.pdf_upload.enabled')` (default true).

## Scope (v1)

- **HTTP-client (OAuth) ONLY.** The vault-helper path stays metadata-only:
  `uploadPdf()` returns `['skipped' => true, 'reason' => 'vault']` and
  `pdf_status` stays NULL (never `failed`). `bin/mendeley.py` has NO file
  support (plan's optional Step 8, out of scope).
- `ProcessMendeleyClient` and `FakeMendeleyClient` implement the new
  interface methods as stubs (vault: "not supported"; fake: scriptable).

## Files changed

- Migration `2026_12_03_000018_add_pdf_status_to_saved_papers_table.php`:
  `pdf_status` (string 20, nullable), `mendeley_file_id` (string 100,
  nullable), `pdf_filehash` (string 64, nullable).
- `app/Services/Mendeley/MendeleyClientInterface.php`: `listFiles()` +
  `uploadFile()` + `MendeleyResult::$retryAfter` (from `MendeleyResult`).
- `app/Services/Mendeley/HttpMendeleyClient.php`: `listFiles()`
  (`GET /files?document_id=`, wildcard Accept), `uploadFile()` (raw
  binary `POST /files`, wildcard Accept, `Link` header, `Content-Disposition:
  attachment`, `Content-Type: application/pdf`), `requestBinary()` /
  `sendBinary()` (same token-refresh logic as the JSON path), `mapResponse()`
  (shared mapping + `Retry-After` parsing on 429), `sanitizeFilename()`.
- `app/Services/Mendeley/MendeleyService.php`: `uploadPdf()` (the 9-step
  flow: guards → local dedupe → vault skip → cross-project reuse →
  remote dedupe → `pending` + `pdf_upload` sync log → download →
  upload → adopt-on-400 → terminal status), `markPdfFailed()`,
  `isPermanentDownloadError()`, `pdfFilename()` (title slug, max 100
  chars, `paper-{id}.pdf` fallback), `finishPdf()` (column + log).
  FullTextService is an optional 3rd constructor param (wired in
  `AppServiceProvider`); the service never throws for "no PDF".
- `app/Jobs/UploadPdfToMendeley.php` (new): `tries=3`, `timeout=300`,
  queue `mendeley`, temp-file deletion in `finally` (service-side).
- `app/Jobs/SaveToMendeley.php`: chains `UploadPdfToMendeley::dispatch()`
  after a successful metadata save AND on the already-saved
  early-return path; never when the metadata save fails or is
  rate-limited.
- `app/Http/Controllers/MendeleyController.php`: `saveStatus` JSON gains
  `pdf_status` + `mendeley_file_id`; `save()` on an already-saved paper
  re-dispatches the upload job **only** from `pdf_status='failed'`
  (the retry path), and also returns the two new fields.
- `app/Http/Controllers/SavedPaperController.php`: Show page `mendeley`
  prop gains `pdf_status` + `mendeley_file_id`.
- `resources/js/Components/SaveToMendeleyPanel.vue`: five PDF states,
  "Coba lagi unggah PDF" button (failed only), polling continues while
  `pdf_status='pending'` (including on mount after a reload), optimistic
  `pending` after a retry click.
- `config/mendeley.php`: `pdf_upload` array (enabled, max_attempts=3,
  retry_backoff_seconds=[60, 300], filename_max_length=100).
- Tests: `tests/Unit/SavedPaperPdfStatusMigrationTest.php` (4),
  `HttpMendeleyClientTest.php` (+6), `MendeleyServiceTest.php` (+13),
  `UploadPdfToMendeleyTest.php` (6), `SaveToMendeleyTest.php` (4),
  `MendeleyTest.php` (+6 incl. a full OAuth save→upload chain with
  `Http::fake`); `tests/Support/StubFullTextService.php` (scriptable
  FullTextService that records the temp path it was given).

## Decisions (deviations from the plan, with reasons)

1. **No `bin/start.sh` change.** The worker runs with `--tries=2`, but
   the job's `$tries=3` (payload maxTries) takes precedence over the
   worker flag (verified in vendor `Queue.php:166` vs `Worker.php:594`),
   so the upload job genuinely gets 3 attempts.
2. **filehash is stored, never used as an integrity gate.** The Step 0
   probe proved Mendeley's `filehash` is deterministic per content but
   is NOT the SHA1 of the stored bytes (a byte-identical download-back
   hashes differently). A mismatch warning on every upload would be
   noise. **Size equality is the integrity signal** (a warning is
   logged only when the sizes differ).
3. **`MendeleyResult::$retryAfter`** was added (plan §1.6) and is parsed
   from the `Retry-After` header on 429 in both the JSON and binary
   paths.
4. **Job `handle()` takes only `MendeleyService`.** The plan sketched
   `handle(MendeleyService, FullTextService)`, but the service owns its
   FullTextService (injected via the provider), so the job needs no
   second argument.
5. **The `*/*` Accept header must never appear literally inside a PHP
   docblock** — `*/` closes the comment (same trap as the Fase 10 hotfix).
   Docblocks say "wildcard Accept" in words; only code strings carry
   the literal value.
6. **Temp-file deletion lives in the service's `finally`**, not the job
   (the service creates the temp file, so it owns the cleanup).

## Step 0 probe — GO (2026-12-03 ~15:08 WIB)

Script `/tmp/probe_mendeley_files.py` (mirrors `bin/mendeley.py`:
surrogate in the `Authorization: Bearer` header, browser-like UA,
wildcard Accept). Throwaway document `982e372c-ff17-3174-926b-9cce8f9f6198`
created (201); `POST /files` with a 602-byte hand-built 1-page PDF →
**201** + file object (file id `3e4be747-3b34-946d-50da-f5e075d9f6f5`,
size 602, filehash `e56ee8ad467d9fcb1628991388b9ee72484d26b6`);
`GET /files?document_id=` → exactly 1 file; `DELETE /files` → 204;
list after delete → `[]`; `DELETE /documents` → 204. Library restored
to 1 document. Probe 2 (`/tmp/probe_mendeley_bytes.py`) proved storage
is byte-for-byte (download-back SHA1 identical to upload) while the
returned `filehash` ≠ SHA1 of the bytes — hence decision 2 above.
Mendeley normalises the filename (`mendeley-probe.pdf` →
`mendeley_probe.pdf`).

## Live E2E — VERIFIED 2026-12-03 (local app + vault token, real API)

Harness: local test user/project + a `MendeleyConnection` row
(`source='oauth'`, token = a vault surrogate stored encrypted — the
egress swaps it for the real token; one surrogate served 3 consecutive
API calls, verified by `/tmp/test_surrogate_reuse.py`). The real
`SaveToMendeley → UploadPdfToMendeley` chain ran on the Redis queue
(`queue:work --queue=mendeley`).

**Main flow — PASS.** arXiv 1706.03762 "Attention Is All You Need"
(DOI 10.48550/arXiv.1706.03762):

- Direct API read: `GET /documents/4ac4ac02-64cb-3f13-a5c9-3a2385ace46c`
  → 200, title "Attention Is All You Need".
- `GET /files?document_id=` → exactly 1 file:
  id `22c40610-3119-8027-6a0f-742a1bd07a89`, file_name
  `attention_is_all_you_need.pdf`, size **2,215,244**, filehash
  `48308192702095581fd708151e9c5df916755cca`.
- Download-back (303 → S3) byte-compared with the arXiv original:
  **identical** (SHA1 `a639448e61be3ab2a6fb696c0e910b0a3e5fd57f` both
  ways, 2,215,244 bytes).

**Negative controls — all PASS.**

- (a) The paywalled "Ürogenital Sistem Anatomisi" (DOI
  10.37609/akya.3789.c861) turned out to HAVE a legal OA PDF on
  Unpaywall: the feature correctly found and uploaded it (file
  `02d582ee-faef-8a47-254d-473669f112e1`, 270,810 bytes; download-back
  `pdftotext` confirms it is Leyla Beytur's chapter). The control
  premise was wrong, not the feature.
- (a2) Genuine no-OA paper (nonexistent DOI 10.9999/e2e-no-such-paper.123,
  no pdf_url) → `pdf_status='unavailable'`, metadata saved
  (document `e2249316-82f0-3b04-9d95-935072d319bc`).
- (b) Forced failure: paper whose `pdf_url` is an HTML page
  (example.org) → `pdf_status='failed'`, log "provider: Tautan
  mengarah ke halaman web, bukan file PDF." Then the URL was fixed to
  the real arXiv PDF and the upload job re-dispatched (the "Coba lagi"
  path) → `pdf_status='uploaded'` (file
  `22c40610-3119-8027-3985-e90906e111b5`, same filehash).
- (c) Duplicate: `uploadPdf()` called again on the arXiv row →
  `already_uploaded`, same file id; API list still exactly 1 file.

**Cleanup — PASS.** All 4 test documents + their files deleted from
the library (DELETE /files → 204, DELETE /documents → 204, GET after
→ 404). Library back to exactly 1 document:
`7ebb4273-3269-345f-9d5f-12181acb9778`. Local E2E user/project/papers/
connection deleted; 0 failed jobs; queue empty.

**E2E incident (harness bug, not the app):** the first controls run
failed with `DecryptException: The payload is invalid` — the controls
script stored the surrogate with a query-builder `update()`, which
bypasses the `encrypted` cast, leaving a raw surrogate in the column.
Fixed by encrypting with the app's own encrypter first
(`Crypt::encryptString`) and writing the ciphertext. Lesson: never
write `mendeley_connections.access_token` through the query builder.

## Tests

Full suite **360 passed (1405 assertions)** (was 319/1261; +41 tests),
`npm run build` OK. `php artisan up` run at the end of the phase.

## Notes for later

- The `mendeley` queue worker on the host runs `--tries=2`; the upload
  job's own `tries=3` wins (see decision 1), so no start.sh change is
  needed if the worker flags ever change — but re-verify if the queue
  driver or Laravel version changes.
- If Mendeley ever returns a real `filehash` that matches SHA1, the
  size check can stay as-is — it already catches truncated transfers.
- The E2E harness scripts live in `/tmp` (`e2e_pdf_upload_*.php/py`,
  `probe_mendeley_*.py`, `mint_surrogate.py`); `/tmp` may not survive
  a VM restart. To re-run the E2E, recreate the setup from this doc
  (the surrogate must be minted fresh each run).
