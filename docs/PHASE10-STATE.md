# PHASE 10 STATE — AI Research Assistant

## Ringkasan

Fase 10 — "Public Mendeley + Journal Download" (3 Des 2026, dikonfirmasi user
~12:17 WIB). Aplikasi ini dipakai untuk UMUM, bukan single-user pribadi —
merevisi keputusan MVP (4). Setiap pengguna mendaftar akun sendiri,
menghubungkan akun Mendeley-nya sendiri di dalam aplikasi (OAuth per pengguna,
token terenkripsi per pengguna di database), dan mendapat fitur download
jurnal + simpan ke Mendeley. Paper yang disimpan tersinkron otomatis ke
Mendeley milik pengguna itu (toggle auto-sync, default aktif). Bot Telegram
tetap owner-only — pemakaian bot untuk umum butuh redesign terpisah dan bukan
bagian dari Fase 10.

## Keputusan desain

- **Dua jalur Mendeley, dipilih per pengguna.** Jalur vault Fase 8 tetap
  jalan lokal (helper + kredensial vault). Jalur OAuth baru untuk deployment
  publik: `MendeleyClientFactory` mengembalikan `HttpMendeleyClient` (token
  OAuth pengguna) bila koneksinya OAuth dan punya token, selain itu client
  default container (vault helper lokal / fake di test).
- **App Mendeley KEDUA.** App pertama (client ID 28168) redirect URI-nya
  callback vault (`https://agent.meta.ai/api/hatch/oauth/callback`) dan tidak
  boleh diubah. OAuth di dalam aplikasi butuh app sendiri dengan redirect
  URI `APP_URL + /mendeley/callback` (live:
  `https://ai-research-assistant.ethiodeploy.app/mendeley/callback`).
  Env: `MENDELEY_CLIENT_ID`, `MENDELEY_CLIENT_SECRET`.
- **Token OAuth di-refresh otomatis.** Proaktif saat kedaluwarsa (atau
  tersisa < 60 detik) dan sekali saat 401. Refresh gagal → koneksi jadi
  `unavailable`, pengguna menghubungkan ulang lewat OAuth. Token tidak pernah
  ditulis ke log.
- **Download jurnal OA-only.** `FullTextService::download()` (baru): URL
  provider dulu, lalu lookup Unpaywall secara lazy sebagai fallback — OA
  saja, tidak pernah paywall atau Sci-Hub. File di-stream sebagai attachment
  dari file temp (`deleteFileAfterSend`), tidak pernah disimpan di server,
  sesuai SPEC. Cap 20 MB, timeout 60 detik, tolak text/html dan file kosong.
  Bila tidak ada PDF OA → error jujur (bukan file rusak).
- **Auto-sync tidak pernah fatal.** Saat paper baru disimpan dan pemiliknya
  terhubung + toggle aktif, `SaveToMendeley` di-dispatch ke queue
  `mendeley`. Dedupe dulu (pakai `mendeley_document_id` yang sudah ada untuk
  paper yang sama); kegagalan dicatat di `mendeley_sync_logs`, tidak pernah
  menggagalkan penyimpanan. Rate limit → job di-release sekali lalu dicatat.
- **Graceful "not connected".** Bila pengguna belum menghubungkan Mendeley,
  panel menampilkan state not-configured dan save/import menjawab 503 dengan
  pesan jelas + fallback RIS/BibTeX; tidak ada yang crash.
- **Queue `mendeley` di worker.** `bin/start.sh` sebelumnya tidak
  mendengarkan queue ini — job Mendeley tidak akan jalan di deployment.
  Sekarang worker mendengarkan
  `telegram,academic-search,ai-analysis,mendeley`.

## File diubah atau ditambahkan

- Migrasi `2026_12_03_000017_add_oauth_and_auto_sync_to_mendeley_connections_table.php`:
  kolom `source` (vault|oauth, default vault), `access_token` /
  `refresh_token` (text, terenkripsi lewat cast), `token_expires_at`,
  `auto_sync` (boolean, default true).
- `config/mendeley.php`: `client_id`, `client_secret`, `authorize_url`,
  `token_url`, `user_agent` (browser-like, Cloudflare 1010).
- `app/Services/Mendeley/MendeleyOAuthClient.php` (baru): Authorization
  Code flow, scope `all` (scope granular ditolak Mendeley — `invalid_scope`),
  `client_secret_post`, `redirectUri()` = `route('mendeley.callback')`,
  `exchangeCode()` / `refreshToken()` → array token atau null.
- `app/Services/Mendeley/HttpMendeleyClient.php` (baru): client HTTP
  langsung ke api.mendeley.com dengan token pengguna. Aturan Fase 8
  dipakai ulang: POST /documents butuh vendor media type
  `application/vnd.mendeley-document.1+json` sebagai Content-Type DAN
  Accept; vendor Accept bersifat per-resource (ke /profiles/me pakai
  `application/json`, kalau tidak 406); DELETE 204 body kosong = sukses.
  Refresh proaktif + sekali saat 401; refresh gagal → status unavailable.
- `app/Services/Mendeley/MendeleyClientFactory.php` (baru): memilih client
  per pengguna (OAuth bila koneksinya OAuth + punya token, selain itu
  client default container).
- `app/Services/Mendeley/MendeleyService.php`: konstruktor menerima factory
  opsional; `isConfigured()` = helper ATAU OAuth; `hasHelper()`,
  `isOAuthConfigured()`, `clientFor()`, disconnect menghapus token OAuth
  (vault tidak disentuh), `autoSyncEnabled()` / `setAutoSync()`, payload
  save lebih kaya (authors/year/source/abstract), summary membawa
  `source` / `auto_sync` / `oauth_configured`.
- `app/Models/MendeleyConnection.php`: cast `encrypted` untuk token,
  `isOAuth()`, `hasOAuthTokens()`.
- `app/Http/Controllers/MendeleyOAuthController.php` (baru): `connect`
  (state acak di session → redirect ke authorize), `callback` (validasi
  state, tangani denial, tukar code, simpan token terenkripsi, verifikasi
  profil + hitung library).
- `app/Http/Controllers/MendeleyController.php`: endpoint baru `autoSync`
  (POST /mendeley/auto-sync, validasi boolean); pesan disconnect dibedakan
  per source.
- `app/Services/AiAnalysis/FullTextService.php`: `download(Paper, $path)`
  baru (aturan sama seperti `fetch()`: provider dulu, lalu Unpaywall lazy
  — OA only; tidak menyentuh baris PaperFullText); `fetch()` dipasang ulang
  di atas `download()`; `downloadPdf()` sekarang mengembalikan ?string
  error (bukan bool); `resolveViaUnpaywall()` jadi public.
- `app/Http/Controllers/JournalDownloadController.php` (baru):
  `downloadSaved` (paper tersimpan) dan `downloadArticle` (artikel
  di-fetch ulang live dari provider — client tidak pernah memasok metadata,
  sama seperti save). Temp file, `response()->download()` +
  `deleteFileAfterSend(true)`, kegagalan jujur (redirect-back + flash, atau
  JSON 404/429/502 bila expectsJson).
- `app/Jobs/SaveToMendeley.php` (sudah ada dari Fase 8, dipakai Fase 10):
  queue `mendeley`, `tries = 2`, timeout 120 dtk; skip bila paper sudah
  tersimpan / sudah tidak ada; rate limit → release sekali; kegagalan lain
  → log warning, bukan crash.
- `app/Http/Controllers/SavedPaperController.php`: hook auto-sync saat
  paper baru dibuat (`wasRecentlyCreated` + `autoSyncEnabled` → startSyncLog
  + `SaveToMendeley::dispatch($saved->id)`).
- `routes/web.php`: `GET /mendeley/connect`, `GET /mendeley/callback`,
  `POST /mendeley/auto-sync`, `GET /projects/{project}/papers/{savedPaper}/download`,
  `GET /projects/{project}/articles/download` (download di-throttle 10/menit).
- `app/Providers/AppServiceProvider.php`: binding `MendeleyOAuthClient`
  dan `MendeleyClientFactory` (singleton), `MendeleyService` dengan factory.
- `app/Http/Middleware/HandleInertiaRequests.php`: berbagi flash
  `success` / `error` ke semua halaman Inertia.
- UI: `MendeleyConnectionPanel.vue` (tombol OAuth connect, toggle auto-sync,
  teks berbeda per source), tombol "Download PDF" di `Search.vue` (kartu
  hasil), `Article.vue`, `SavedPapers/Show.vue`; banner flash di
  `AuthenticatedLayout.vue`; kata-kata lama "aplikasi tidak pernah mengunduh
  PDF" dikoreksi.
- `bin/start.sh`: queue worker sekarang `telegram,academic-search,ai-analysis,mendeley`.
- `database/factories/MendeleyConnectionFactory.php`: field `source` /
  token / `auto_sync`.
- `.env.example`: `MENDELEY_CLIENT_ID` / `MENDELEY_CLIENT_SECRET` + catatan
  app kedua; `DECISION-MVP.md` §§6–7 (keputusan umum + scope Fase 10);
  `README.md` (bullets Mendeley + download, jumlah tes, tabel fase);
  `docs/DEPLOY.md` (tabel env, start command, checklist, "what runs where").

## Rute baru

| Rute | Tujuan |
| --- | --- |
| `GET /mendeley/connect` | Redirect ke authorize Mendeley (state di session) |
| `GET /mendeley/callback` | Tukar code → token terenkripsi, verifikasi profil |
| `POST /mendeley/auto-sync` | Toggle auto-sync pengguna (JSON `{enabled: bool}`) |
| `GET /projects/{project}/papers/{savedPaper}/download` | Download PDF OA paper tersimpan (attachment) |
| `GET /projects/{project}/articles/download?provider=&id=` | Download PDF OA hasil pencarian (live re-fetch) |

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 17/17 migrasi jalan, termasuk
  `2026_12_03_000017` (kolom `source`, `access_token`, `refresh_token`,
  `token_expires_at`, `auto_sync` terverifikasi ada di tabel
  `mendeley_connections`).
- `php artisan up`: aplikasi UP.
- `npm run build`: sukses (4.95 dtk).

## Tes

`composer test`: **318 passed (1.252 assertions), 0 gagal** — baseline 271 +
47 tes Fase 10 baru:

- `tests/Unit/MendeleyOAuthClientTest.php` (6): configured, authorize URL,
  exchange code (form + secret), exchange ditolak → null, refresh OK/ditolak.
- `tests/Unit/HttpMendeleyClientTest.php` (9): profil, list, add (vendor
  media type + payload lengkap), delete 204, 401 tanpa refresh token, 401 →
  refresh + retry sekali, refresh gagal → unavailable, refresh proaktif
  saat kedaluwarsa, 429 → rateLimited.
- `tests/Unit/FullTextDownloadTest.php` (5): provider OK, fallback
  Unpaywall saat provider gagal, unavailable saat tidak ada PDF OA, tolak
  halaman HTML, rate limit Unpaywall → exception.
- `tests/Feature/MendeleyOAuthTest.php` (12): connect redirect + state,
  connect tanpa config, callback tolak state salah / denial / exchange
  gagal, callback sukses (token tersimpan TERENKRIPSI di DB — dicek isi
  mentahnya tidak mengandung token), disconnect menghapus token, toggle
  auto-sync persist + validasi, status membawa field OAuth, guest redirect
  login.
- `tests/Feature/JournalDownloadTest.php` (7): download saved paper
  (attachment, isi PDF benar), tanpa PDF OA → redirect + error jujur,
  download artikel via Unpaywall fallback, 429 → JSON 429, artikel tidak
  ditemukan → 404, project orang lain → 404 (konvensi aplikasi), guest →
  login.
- `tests/Feature/AutoSyncTest.php` (8): dispatch saat terhubung + toggle
  on (+ log `running`, queue `mendeley`), tidak dispatch saat toggle off /
  belum terhubung, simpan ganda hanya dispatch sekali, job menyimpan ke
  Mendeley OAuth (token + vendor media type) dan mencatat document id,
  dedupe pakai document id tanpa panggilan API baru, kegagalan job dicatat
  `failed` dan tidak melempar, job skip paper yang sudah tidak ada.

Catatan: dua tes feature sempat gagal karena ekspektasi tes yang salah,
bukan bug aplikasi — `BinaryFileResponse::getContent()` mengembalikan
`false` (pakai `streamedContent()`), dan project orang lain dijawab 404
bukan 403 (konvensi aplikasi yang sama dipakai Export/FullText/Search).

## Bug yang ditemukan saat testing (diperbaiki di Fase 10)

`HttpMendeleyClient::ensureFreshToken()` memakai
`$expiresAt->diffInSeconds(now()) > 60` untuk mengecek token masih berlaku.
Di Carbon 3, `diffInSeconds()` mengembalikan nilai **bertanda** (tanggal di
masa depan = negatif, mis. -3600), jadi kondisi itu selalu salah dan client
me-refresh token pada SETIAP panggilan API — boros dan berbahaya (refresh
gagal bisa menandai koneksi unavailable padahal token masih valid).
Diperbaiki dengan `$expiresAt->greaterThan(now()->addSeconds(60))`.
Tes `test_401_refreshes_token_and_retries_once` sebelumnya "lolos" lewat
jalur refresh proaktif, bukan jalur 401 → retry; setelah perbaikan tes itu
benar-benar menguji jalur 401 → refresh → retry (2 panggilan profil + 1
panggilan token, diverifikasi lewat `Http::recorded()`).

## Hotfix pasca-deploy (2026-12-03, setelah verifikasi Fase 10)

**Gejala live:** user klik "Hubungkan Mendeley" di situs live → banner
"Mendeley terhubung" muncul (OAuth + simpan token berhasil), tapi panel
Mendeley menunjukkan "Tidak tersedia — Mendeley mengembalikan status 406."

**Penyebab:** `HttpMendeleyClient::send()` mengirim `Accept: application/json`
untuk semua panggilan GET/DELETE. Mendeley menjawab 406 untuk header itu di
`/profiles/me` DAN `/documents` (dibuktikan langsung ke api.mendeley.com
dengan token vault: tanpa header Accept → 200, `Accept: */*` → 200,
`Accept: application/json` → 406, vendor Accept ke `/profiles/me` → 406).
Klaim di docblock client bahwa "profile/list/get use plain application/json"
salah — helper vault Fase 8 bekerja karena tidak mengirim header Accept sama
sekali untuk panggilan-panggilan itu.

**Perbaikan:** default `Accept` di `send()` diubah dari `application/json`
menjadi wildcard (terbukti 200 di kedua endpoint); POST `/documents` tetap
mengirim vendor media type sebagai Content-Type + Accept. Tes regresi baru
`test_read_and_delete_requests_send_wildcard_accept` + asersi Accept di
`test_profile_returns_parsed_profile`. Suite penuh: 319 tes lolos
(sebelumnya 318).

**Dampak di live:** baris koneksi user sempat berstatus `unavailable`
(ditandai oleh `refreshFromLive` yang gagal). Setelah deploy hotfix ini,
status check berikutnya (cache 10 menit) akan berhasil dan mengembalikan
baris ke `connected` + mengisi nama profil dan jumlah library; auto-sync
ikut aktif kembali.

## Environment

| Variabel | Nilai / catatan |
| --- | --- |
| `MENDELEY_CLIENT_ID` | Client ID app Mendeley KEDUA (di EthioDeploy). Daftar di dev.mendeley.com dengan redirect URI di bawah. |
| `MENDELEY_CLIENT_SECRET` | Client secret app tersebut (di EthioDeploy; tidak pernah di repo). |
| `MENDELEY_HELPER_PATH` | Kosong di host (jalur vault hanya lokal). |
| Redirect URI app kedua | `https://ai-research-assistant.ethiodeploy.app/mendeley/callback` |
| Redirect URI app pertama (vault, client ID 28168) | `https://agent.meta.ai/api/hatch/oauth/callback` — **jangan diubah** |

**Yang masih harus dilakukan user (di luar kode):** daftarkan app Mendeley
kedua di dev.mendeley.com dengan redirect URI di atas, lalu set
`MENDELEY_CLIENT_ID` + `MENDELEY_CLIENT_SECRET` di env vars project
EthioDeploy dan redeploy (atau tunggu auto-deploy dari push main). Sampai
itu dilakukan, panel Mendeley di situs live menampilkan "Tidak
dikonfigurasi" — by design, bukan error. OAuth tidak bisa diuji live secara
lokal (Mendeley menolak redirect localhost yang tidak terdaftar); yang
diuji adalah alur lengkap dengan HTTP yang di-mock.

## Resource VM — snapshot sesudah build/test

- PHP 8.3.6 (CLI, lokal) / PHP 8.4 (host EthioDeploy), Laravel 12,
  MySQL 8, Redis 7.
- MemAvailable ~755 MB dari 7.934 MB; disk overlay 7,2 GB free dari 7,5 GB.
- VM restart lagi selama Fase 10 (toolchain + data MySQL hilang):
  `bash ~/workspace/recover-toolchain.sh` dipakai untuk memulihkan
  (DB + user dibuat ulang, migrasi 17/17, 318 tes hijau). Selama
  pemulihan ini ditemukan juga: Redis mati dan systemd unit-nya gagal
  start (exit 217/USER) — Redis dijalankan manual
  (`redis-server --daemonize yes`, PONG) dan MySQL via `service mysql
  start`. Keduanya mati lagi saat VM restart berikutnya; jalankan
  recovery script lagi bila itu terjadi.

## Batasan dan hal yang belum diverifikasi

- Alur OAuth live end-to-end (klik connect → authorize di Mendeley →
  callback di situs live) SUDAH diuji user 2026-12-03 13:00 WIB: token
  tersimpan + banner "Mendeley terhubung". Status check dashboard sempat
  gagal 406 karena bug header Accept — diperbaiki hotfix 2026-12-03;
  verifikasi ulang panel (harus tampil "Terhubung" + nama profil) setelah
  deploy hotfix.
- Download PDF live (provider/Unpaywall sungguhan) belum diuji dari
  browser — yang diuji adalah rutenya dengan PDF yang di-mock; logika
  resolve/download sama dengan yang dipakai AI analysis (Fase 7, sudah
  diverifikasi live).
- Bot Telegram tetap owner-only; tidak ada perubahan di Fase 10.
- EthioDeploy auto-deploy saat push ke main — deployment baru akan
  berjalan setelah push ini; worker di host memakai `bin/start.sh` yang
  diperbarui (termasuk queue `mendeley`).

## Status akhir

**FASE 10 SELESAI.** 318 tes hijau, Vite build OK, migrasi 17/17, aplikasi
UP. Commit + push ke main (EthioDeploy auto-deploy). Yang tersisa adalah
aksi user: daftarkan app Mendeley kedua + set env di EthioDeploy.
