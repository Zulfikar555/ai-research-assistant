# PHASE 3 STATE — AI Research Assistant

Tanggal: 2026-12-02 (WIB, UTC+07)
Status: SELESAI — diverifikasi Muse, menunggu persetujuan sebelum Fase 4

## Ringkasan

Fase 3 (F-03, F-04, F-05 Pencarian Jurnal) telah diselesaikan dalam batas scope. Adapter OpenAlex + Crossref + Semantic Scholar berada di balik satu interface dengan throttle per-provider, backoff, dan penanganan 429 sebagai rate limit. Pencarian berjalan via Laravel Queue (Redis) di dalam satu proyek riset, dengan filter tahun/penulis/DOI/tipe/sumber, halaman daftar hasil + detail artikel yang hanya menampilkan metadata ASLI dari API. Paper TIDAK disimpan ke database dan TIDAK ada ekspor — itu Fase 4–5.

Catatan serah terima: implementasi ditulis Hermes (via Milionseek) 19:50–20:18 WIB, tapi verifikasi + laporan ini dikerjakan Muse 23:03–23:20 WIB karena Hermes terblokir (policy egress proaktif) dan VM restart 5x malam ini. User 23:03 WIB: "lu aja yg buatlah" / "lanjutin project Hermes" — Muse mengambil alih verifikasi dan kelanjutan proyek.

## File diubah atau ditambahkan

- `app/Contracts/AcademicSearchProvider.php` — interface provider (key, label, search, article).
- `app/Services/AcademicSearch/AcademicApiClient.php` — HTTP client: throttle per-provider via cache, retry terbatas + exponential backoff (5xx/connect), 429 → ProviderRateLimitedException dengan Retry-After (retry hanya bila ≤5 detik).
- `app/Services/AcademicSearch/OpenAlexSearchProvider.php` — query `search` + `mailto` dari config, filter tahun, mapping hasil.
- `app/Services/AcademicSearch/CrossrefSearchProvider.php` — provider Crossref.
- `app/Services/AcademicSearch/SemanticScholarSearchProvider.php` — provider Semantic Scholar.
- `app/Services/AcademicSearch/AcademicSearchService.php` — orkestrasi multi-provider: merge + dedupe, filter, sorting tahun/judul, status per-provider (ok/rate_limited/error/disabled), error tercatat di log.
- `app/Services/AcademicSearch/PaperNormalizer.php` — normalisasi metadata paper.
- `app/Services/AcademicSearch/SearchRunStore.php` — status pencarian via cache (start/running/complete/fail).
- `app/Services/AcademicSearch/Exceptions/ProviderRateLimitedException.php` — 429 + retry_after.
- `app/Services/AcademicSearch/Exceptions/ProviderUnavailableException.php` — provider gagal.
- `app/Jobs/SearchAcademicPapers.php` — job queue (ShouldQueue) untuk pencarian.
- `app/Http/Controllers/ProjectJournalSearchController.php` — index/store/status/article; store memakai param route `searchId` (bukan `search_id`).
- `app/Http/Requests/JournalSearchRequest.php` — validasi kriteria pencarian.
- `app/Providers/AppServiceProvider.php` — binding singleton AcademicSearchService (3 provider).
- `config/academic.php` — konfigurasi provider; `mailto` dari `env('OPENALEX_MAILTO')`, Crossref fallback ke mailto yang sama.
- `routes/web.php` — `GET /projects/{project}/search`, `POST /projects/{project}/search`, `GET /projects/{project}/search/{searchId}/status`, `GET /projects/{project}/articles` (semua auth + ownership).
- `resources/js/Pages/Projects/Search.vue` — halaman pencarian.
- `resources/js/Pages/Projects/Article.vue` — halaman detail artikel.
- `tests/Feature/JournalSearchTest.php` — feature tests alur pencarian (mock HTTP).
- `tests/Unit/AcademicApiClientTest.php` — unit tests client (throttle/backoff/429).
- `docs/PHASE3-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code. `OPENALEX_MAILTO` sudah terisi di `.env` proyek (email user, bukan login — tanpa password). Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- Database `ai_research` dibuat ulang + user dibuat ulang (data hilang saat VM restart); `php artisan migrate --force`: 4 migrasi Ran (users, cache, jobs, research_projects).
- `php artisan migrate:status`: semua migrasi berstatus Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP.
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset.

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **57 tests passed, 239 assertions**, durasi 4.89s. Termasuk test Fase 3 (JournalSearchTest + AcademicApiClientTest) di atas 38 test Fase 0–2.

Smoke test lokal via `php artisan serve --host=127.0.0.1 --port=8227`:

| Endpoint | Hasil |
|---|---|
| `/` | 200 |
| `/login` | 200 |
| `/register` | 200 |
| `/projects` tanpa autentikasi | 302 ke `/login` |
| `/projects/1/search` tanpa autentikasi | 302 ke `/login` |

Smoke test live (tinker, `AcademicSearchService::search`, query "machine learning", sumber OpenAlex + Crossref):

- **Crossref: OK, 20 paper asli** (contoh DOI 10.3390/books978-3-7258-8744-6, 10.1002/9781119902881.fmatter).
- **OpenAlex: rate_limited (HTTP 429)** — budget harian gratis bersama untuk IP ini habis ($0 remaining, reset tengah malam UTC, retry_after 300 detik). Service menanganinya sesuai spesifikasi: status `rate_limited`, error tercatat, provider lain tetap mengembalikan hasil. Bukan kegagalan kode.
- Alur antrean (store → job → status) terverifikasi oleh feature tests dengan HTTP mock; smoke live end-to-end via antrean tidak dijalankan karena OpenAlex sedang 429.

## Environment — pemulihan setelah restart

Malam 2 Des VM restart 5x (~20:18, ~21:04, ~21:14, ~22:20, ~22:50 WIB). Restart ke-5 menghapus toolchain (PHP/Composer/MySQL/Redis/Nginx) dan data MySQL; auto-reinstall runtime tidak jalan. Muse menginstal ulang sendiri 23:04 WIB (`apt-get update` 72 MB dalam 14m49s, lalu install paket sesuai ledger os-intent + nginx, exit 0): PHP 8.3.6, MySQL 8.0.46 aktif, Redis PONG, composer, nginx. Relay Milionseek Hermes hidup (health OK, dipulihkan watchdog 22:57 WIB).

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (23:20 WIB):

- RAM total 7.7 GiB; used 6.9 GiB; free 167 MiB; available 890 MiB.
- Swap total 1.0 GiB; used 351 MiB; free 672 MiB.
- Filesystem `/`: 7.5 GiB total, 175 MiB used, 7.4 GiB available (3%).
- Load average: 0.78, 1.21, 0.78.
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` juga telah dihentikan.

## Status akhir

Fase 3 selesai dan terverifikasi. Aplikasi UP, migrasi berjalan, tes lulus (57/57), pencarian live terbukti lewat Crossref, OpenAlex 429 ditangani sesuai spesifikasi. Menunggu persetujuan sebelum Fase 4.
