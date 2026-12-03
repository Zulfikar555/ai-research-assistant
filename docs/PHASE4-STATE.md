# PHASE 4 STATE — AI Research Assistant

Tanggal: 2026-12-02/03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse, menunggu persetujuan sebelum Fase 5

## Ringkasan

Fase 4 (validasi metadata + workspace jurnal tersimpan, modul 10 SPEC + Metadata Validator) telah diselesaikan dalam batas scope MVP. Sebuah paper kini dapat divalidasi ulang terhadap catatan resmi Crossref (utama) + OpenAlex dengan status per-field (match/mismatch/unverifiable) dan status keseluruhan (verified/partial/unverified); hasil validasi di-cache dan 429 dilaporkan sebagai rate limit, bukan kegagalan. Paper dapat disimpan dari hasil pencarian ke workspace per proyek (daftar + detail + catatan + hapus), dengan otorisasi kepemilikan proyek yang sama seperti Fase 2. Detail artikel menampilkan status ketersediaan PDF dan badge open-access dari API; PDF hanya ditautkan ke sumber legal yang diberikan API — aplikasi tidak mengunduh, mem-proxy, atau menyimpan salinan PDF.

Catatan serah terima: Fase 4 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB ("lu aja yg buatlah" / "lanjutin project Hermes") — Hermes TIDAK dipanggil, karena Hermes terblokir oleh policy egress proaktif. TIDAK ada analisis AI, TIDAK ada Mendeley, TIDAK ada ekspor RIS/BibTeX — itu Fase 5.

## Keputusan desain

- **Validasi dimuat client-side** di `Article.vue` lewat endpoint JSON `GET /projects/{project}/articles/validate` (async, dengan status loading + rate-limit), BUKAN sinkron di controller article — halaman tetap cepat dan suite JournalSearchTest tetap aman tanpa panggilan live tambahan di jalur article. Halaman detail paper tersimpan (`Show.vue`) memuat validasi SERVER-SIDE di `show()` karena itu halaman baru dengan test sendiri yang mem-fake HTTP.
- **Simpan paper = server re-fetch.** Client hanya mengirim `provider` + `provider_id`; server mengambil ulang artikel dari provider dan menyimpan HANYA metadata asli provider. Client tidak pernah memasok metadata.
- **Dedupe:** DOI bila ada, jika tidak `title_key` + tahun. Baris `Paper` yang sudah ada hanya diperkaya dengan field yang masih kosong. Menghapus `SavedPaper` tidak menghapus `Paper` (bisa tersimpan di proyek lain).
- **Status keseluruhan validator:** `verified` = record ditemukan DAN semua field yang bisa dicek cocok DAN DOI + judul keduanya match; `partial` = tidak ada mismatch tapi ≥1 field unverifiable; `unverified` = record tidak ditemukan ATAU ada mismatch ATAU rate-limited (dengan flag `rate_limited: true` supaya UI bisa membedakan). Pencarian judul tanpa DOI: Crossref title search, hanya hit terbaik dengan similaritas judul ≥ 0.9.
- **Penulis:** match bila ≥80% penulis klaim ditemukan (token-subset atau surname + inisial). **Penerbit:** containment ternormalisasi terhadap publisher ATAU source otoritatif. **Judul:** exact ternormalisasi atau `similar_text` ≥ 90%.
- **`open_access` ketat:** true hanya bila API secara eksplisit menyatakan OA (OpenAlex `is_oa`, Semantic Scholar `openAccessPdf`); Crossref = false (tidak diketahui). `pdf_status` tetap sinyal jujur "ada tautan PDF".
- **404 provider = 404 HTTP:** `ProviderUnavailableException` dengan status 404 dari provider (artikel tidak ada) dikembalikan sebagai 404 di endpoint simpan + validate, bukan 502.

## File diubah atau ditambahkan

- `app/Services/AcademicSearch/MetadataValidator.php` (BARU) — `validate()` (dengan cache), `fetchByDoi()` (Crossref lalu OpenAlex), `findByTitle()` (Crossref title search, ambang similaritas 0.9), `compare()` + `overall()`, pencocokan judul/penulis/penerbit/tahun/DOI.
- `app/Services/AcademicSearch/PaperNormalizer.php` — `finish()` kini default `open_access` false kecuali disediakan provider.
- `app/Services/AcademicSearch/OpenAlexSearchProvider.php` — map menambah `'open_access' => (bool) ($item['open_access']['is_oa'] ?? false)`.
- `app/Services/AcademicSearch/SemanticScholarSearchProvider.php` — map menambah `'open_access' => ! empty($item['openAccessPdf']['url'])`.
- `app/Models/Paper.php` (BARU) — `findOrCreateFromNormalized()`, `fillMissingFromNormalized()`, `toNormalizedArray()`, casts `authors` array / `open_access` bool; relasi `savedPapers()` + `projects()` (pivot `saved_papers`, FK eksplisit).
- `app/Models/SavedPaper.php` (BARU) — `project()` (FK `project_id`), `paper()`; `belongsToMany`/`hasMany` memakai FK eksplisit `project_id` (default Laravel `research_project_id` tidak cocok dengan nama kolom).
- `app/Models/ResearchProject.php` — `savedPapers()` + `papers()` (FK pivot eksplisit `project_id`).
- `app/Http/Controllers/SavedPaperController.php` (BARU) — index (pagination 15), store (201 baru / 200 `already_saved`, throttle 20/menit, 404 bila artikel tidak ada, 429 bila rate-limited), show (validasi server-side), update (catatan), destroy (hapus saved, paper tetap).
- `app/Http/Controllers/ProjectJournalSearchController.php` — konstruktor kini inject `MetadataValidator`; `index()` mengirim `savedKeys` (dois + titleKeys); `article()` mengirim `savedPaperId`; endpoint baru `validate()` (JSON paper + validation, 404 bila artikel tidak ada, rate-limit sebagai flag); `savedPaperId()` (dedupe DOI/title_key + tahun).
- `app/Http/Controllers/ProjectJournalSearchController.php` — `validate()` + `store()` di SavedPaperController membedakan `ProviderUnavailableException` status 404 → HTTP 404.
- `app/Providers/AppServiceProvider.php` — `MetadataValidator` di-bind sebagai singleton.
- `config/academic.php` — `'validation_ttl' => (int) env('ACADEMIC_VALIDATION_TTL', 86400)` (default 1 hari).
- `database/migrations/2026_12_03_000001_create_papers_table.php` (BARU) — `doi` unik nullable, `title_key`, title, authors JSON, year, publisher, source, abstract, pdf_url, pdf_status, open_access.
- `database/migrations/2026_12_03_000002_create_saved_papers_table.php` (BARU) — `project_id` FK cascade, `paper_id` FK cascade, notes nullable, timestamps, unique project+paper.
- `database/factories/PaperFactory.php`, `database/factories/SavedPaperFactory.php` (BARU).
- `routes/web.php` — `GET /projects/{project}/articles/validate` (projects.articles.validate); `GET/POST /projects/{project}/papers` (index/store); `GET/PATCH/DELETE /projects/{project}/papers/{savedPaper}` (show/update/destroy). Semua auth + ownership.
- `resources/js/Components/MetadataValidation.vue` (BARU) — badge status + baris per-field + catatan rate-limit/error.
- `resources/js/Components/SavePaperButton.vue` (BARU) — tombol simpan dari hasil pencarian/detail, penanganan 429/404, emit `saved`.
- `resources/js/Pages/Projects/SavedPapers/Index.vue` (BARU) — daftar jurnal tersimpan per proyek, pagination, hapus, empty state.
- `resources/js/Pages/Projects/SavedPapers/Show.vue` (BARU) — detail paper tersimpan + validasi + form catatan (PATCH) + hapus + PDF/open-access.
- `resources/js/Pages/Projects/Search.vue` — SavePaperButton per hasil, prop `savedKeys`, helper `paperKey`/`isSaved`/`markSaved`, tautan "Jurnal tersimpan", footer diperbarui (penyimpanan tersedia; ekspor tetap Fase 5).
- `resources/js/Pages/Projects/Article.vue` — validasi dimuat saat mount via endpoint validate, SavePaperButton (state dari prop `savedPaperId`), badge open-access, footer diperbarui.
- `tests/Feature/MetadataValidationTest.php` (BARU, 12 test) — verified/partial/unverified (mock Crossref/OpenAlex), 404 di kedua provider, 429 → flag rate_limited, fallback OpenAlex, title lookup tanpa DOI, caching, endpoint validate JSON + rate-limit + ownership 404.
- `tests/Feature/PaperWorkspaceTest.php` (BARU, 11 test) — simpan 201 + metadata asli provider, idempotensi simpan ulang (200 `already_saved`), simpan artikel tidak dikenal 404, simpan rate-limited 429, daftar + ownership 404, detail + validasi verified, update catatan, hapus (paper tetap), tamu redirect.
- `docs/PHASE4-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code. Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 2 migrasi baru Ran (`2026_12_03_000001_create_papers_table`, `2026_12_03_000002_create_saved_papers_table`); total 6 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`).
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset (data smoke test dihapus manual setelah smoke, lihat di bawah).

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **79 tests passed, 340 assertions**, durasi 5.83s. Naik dari 57 test Fase 3 (+22 test Fase 4, 0 regresi).

Dua bug ditemukan dan diperbaiki selama pengujian:

1. Relasi Eloquent memakai FK default Laravel `research_project_id` padahal kolomnya `project_id` — 10 test gagal (`no such column: saved_papers.research_project_id`). Diperbaiki dengan FK eksplisit di `SavedPaper::project()`, `ResearchProject::savedPapers()`/`papers()`, `Paper::projects()`.
2. `v-else` di `Article.vue` tidak lagi bersebelahan dengan `v-else-if` setelah blok validasi disisipkan di tengah rantai — Vite build gagal (`v-else/v-else-if has no adjacent v-if`). Diperbaiki dengan memindahkan blok validasi ke setelah rantai `v-if`/`v-else-if`/`v-else`, dengan guard `v-if="paper"`.

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 5.46s (termasuk chunk baru `MetadataValidation`, `Index` SavedPapers, `Show`, `Article`).

Smoke test lokal via `php artisan serve --host=127.0.0.1 --port=8000` (user smoke + proyek smoke dibuat via tinker, login nyata via curl + cookie XSRF):

| Endpoint | Hasil |
|---|---|
| `/` | 200 |
| `/login` | 200 |
| `/projects` tanpa autentikasi | 302 ke `/login` |
| `/projects/1/papers` tanpa autentikasi | 302 ke `/login` |
| `POST /login` | 302 ke `/dashboard` |
| `/projects` (login) | 200 |
| `/projects/1/search` (login) | 200 |
| `/projects/1/papers` (login) | 200 |
| `GET /projects/1/articles?provider=crossref&id=10.1038/nature12373` (live Crossref) | 200 |
| `GET /projects/1/articles/validate?provider=crossref&id=10.1038/nature12373` (live) | **verified** — doi/title/authors/year/publisher semua `match`, sumber `crossref`, `rate_limited: false`; judul asli "Nanometre-scale thermometry in a living cell" |
| `POST /projects/1/papers` (live Crossref, DOI sama) | 201 (percobaan pertama), lalu 200 `already_saved: true` (idempotensi live terbukti), `pdf_status: available` |
| `GET /projects/1/papers/1` (detail tersimpan, validasi server-side) | 200 |
| `PATCH /projects/1/papers/1` (catatan) | 302 |
| `DELETE /projects/1/papers/1` | 302 |
| `GET /projects/1/papers/1` setelah hapus | 404 |

Setelah smoke: user + proyek + paper smoke dihapus via tinker (papers=0, projects=0, users=0 di DB dev). Server `artisan serve` dihentikan.

## Environment

Tidak ada VM restart selama Fase 4 (boot terakhir ~22:51 WIB, restart ke-5 malam 2 Des). Toolchain dari pemulihan 23:04 WIB tetap utuh: PHP 8.3.6, MySQL 8.0.46, Redis PONG, composer, nginx (tetap mati). Relay Milionseek Hermes hidup (bukan dipakai Fase 4 — Hermes tidak dipanggil atas delegasi user).

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (23:29 WIB):

- RAM total 7.7 GiB; used 7.0 GiB; free 247 MiB; available 773 MiB.
- Swap total 1.0 GiB; used 442 MiB; free 581 MiB.
- Filesystem `/`: 7.5 GiB total, 441 MiB used, 6.9 GiB available (6%).
- Load average: 0.72, 0.63, 0.56.
- Uptime 39 menit (tidak ada restart ke-6).
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` juga telah dihentikan.

## Status akhir

Fase 4 selesai dan terverifikasi. Aplikasi UP, migrasi berjalan (6/6), tes lulus (79/79), Vite build OK, validasi live terbukti dengan DOI nyata (verified, semua field match), alur simpan/hapus live terbukti end-to-end termasuk idempotensi. Menunggu persetujuan sebelum Fase 5 (ekspor RIS/BibTeX + validasi lanjutan; BUKAN analisis AI/Mendeley — itu di luar MVP).
