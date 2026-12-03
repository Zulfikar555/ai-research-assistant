# PHASE 5 STATE — AI Research Assistant

Tanggal: 2026-12-03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse. MVP (Fase 0–5) SELESAI.

## Ringkasan

Fase 5 (ekspor RIS/BibTeX, modul 11 SPEC + Citation Agent) telah diselesaikan dalam batas scope MVP. Paper yang tersimpan di sebuah proyek kini dapat diunduh sebagai satu file RIS (`.ris`) atau BibTeX (`.bib`) — per proyek (semua paper tersimpan) atau per paper tunggal — dengan nama file dan Content-Type yang benar, otorisasi kepemilikan proyek yang sama seperti Fase 2/4, dan setiap unduhan tercatat di riwayat ekspor yang ditampilkan di halaman saved papers. Hanya metadata yang tersimpan yang diekspor; field kosong dilewati, bukan diisi asal.

Catatan serah terima: Fase 5 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB 2 Des ("lu aja yg buatlah" / "lanjutin project Hermes") dan persetujuan "gas" 06:16 WIB 3 Des — Hermes TIDAK dipanggil. TIDAK ada analisis AI, TIDAK ada literature comparison, TIDAK ada research gap analysis, TIDAK ada Mendeley — itu di luar MVP dan TIDAK dimulai tanpa persetujuan.

## Keputusan desain

- **Citation Agent = `ExportService`** di `app/Services/AcademicSearch/` (sejajar MetadataValidator). Tidak ada panggilan API eksternal saat ekspor — semua dari tabel `papers` yang sudah tersimpan.
- **RIS:** `TY JOUR` (semua paper berasal dari pencarian jurnal), `AU` per penulis dalam bentuk "Family, Given" (metadata tersimpan berbentuk "Given Family", token terakhir dijadikan family name; nilai yang sudah berkoma atau satu token dibiarkan), `TI`, `JO` (source, fallback publisher), `PY`, `DO`, `UR` (tautan DOI dulu, lalu pdf_url), `AB`, ditutup `ER`. Record dipisah baris kosong.
- **BibTeX:** entry `@article{key, ...}` dengan field author (digabung " and "), title, journal, year, doi, url, abstract. Key unik: surname penulis pertama + tahun + kata pertama judul (≥3 huruf), mis. `aminah2024automated`; bentrok mendapat sufiks huruf (`…a`, `…b`). Kurung kurawal dan backslash di dalam nilai di-escape. Paper tanpa penulis/tahun tetap punya key (`papernodate…`).
- **Nama file:** proyek → `project-{slug-judul}-references.ris/.bib` (fallback `project-{id}` bila slug kosong); per paper → `{slug-judul-paper}.ris/.bib` (dipotong 50 karakter, fallback `paper-{id}`). Content-Type RIS `application/x-research-info-systems`, BibTeX `application/x-bibtex`.
- **Proyek kosong:** tetap mengembalikan file kosong yang valid (200) dan tercatat di riwayat dengan `paper_count` 0 — bukan error.
- **Riwayat:** setiap unduhan (proyek maupun per-paper) mencatat satu baris `export_histories` (project_id, format, paper_count, exported_at); halaman Index menampilkan 10 terakhir, terbaru dulu.
- **Otorisasi:** proyek dicek lewat `$request->user()->researchProjects()->findOrFail()` (proyek orang lain 404); paper tunggal dicek lewat `savedPapers()` proyek itu (paper dari proyek lain 404). Format di luar `ris|bibtex` 404 via route constraint + validasi controller.

## File diubah atau ditambahkan

- `app/Services/AcademicSearch/ExportService.php` (BARU) — `toRis()`, `toBibtex()`, `bibtexKey()` (unik + dedupe sufiks), `risAuthor()`, `paperUrl()`, `bibtexEscape()`, konstanta FORMATS / CONTENT_TYPES / EXTENSIONS.
- `app/Http/Controllers/ExportController.php` (BARU) — `downloadAll()` (seluruh proyek), `downloadOne()` (satu paper), pencatatan riwayat, header download, throttle 20/menit.
- `app/Models/ExportHistory.php` (BARU) — fillable project_id/format/paper_count/exported_at, casts, relasi `project()`.
- `app/Models/ResearchProject.php` — `exportHistories()` (FK eksplisit `project_id`).
- `app/Http/Controllers/SavedPaperController.php` — `index()` kini mengirim `exportHistories` (10 terakhir) ke halaman Index.
- `routes/web.php` — `GET /projects/{project}/exports/{format}` (`projects.exports.download`, constraint `ris|bibtex`); `GET /projects/{project}/papers/{savedPaper}/exports/{format}` (`projects.papers.exports.download`). Semua auth + ownership.
- `database/migrations/2026_12_03_000003_create_export_histories_table.php` (BARU) — project_id FK cascade, format, paper_count, exported_at, index [project_id, exported_at].
- `database/factories/ExportHistoryFactory.php` (BARU).
- `resources/js/Pages/Projects/SavedPapers/Index.vue` — tombol Ekspor RIS/BibTeX (hanya bila ada paper tersimpan), tautan RIS/BibTeX per kartu paper, seksi "Riwayat ekspor".
- `resources/js/Pages/Projects/SavedPapers/Show.vue` — tombol Ekspor RIS/BibTeX per paper.
- `tests/Feature/ExportTest.php` (BARU, 11 test) — isi RIS/BibTeX benar untuk paper contoh nyata, key BibTeX unik, field kosong dilewati (tidak dikarang), riwayat tercatat + tampil di Index, proyek kosong (file kosong valid + riwayat 0), ekspor per-paper (hanya paper itu), ownership 404 (proyek orang lain + paper proyek lain), format invalid 404, tamu redirect ke login.
- `docs/PHASE5-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code. Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 1 migrasi baru Ran (`2026_12_03_000003_create_export_histories_table`); total 7 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`).
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset (data smoke test dihapus manual setelah smoke, lihat di bawah).

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **90 tests passed, 415 assertions**, durasi 6.21s. Naik dari 79 test Fase 4 (+11 test Fase 5, 0 regresi).

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 5.64s (chunk Index/Show SavedPapers terbarukan).

Smoke test live via `php artisan serve --host=127.0.0.1 --port=8000` (user + proyek smoke dibuat via tinker, login nyata via cookie XSRF — catatan: halaman login Inertia murni, token CSRF hanya ada di cookie; `_token` terenkripsi JANGAN dikirim, cukup header `X-XSRF-TOKEN`):

| Endpoint | Hasil |
|---|---|
| `/` | 200 |
| `POST /login` | 200 (redirect ke /dashboard diikuti) |
| `POST /projects/1/papers` (live Crossref, DOI 10.1038/nature12373) | 201 — "Nanometre-scale thermometry in a living cell" |
| `GET /projects/1/exports/ris` | 200, `application/x-research-info-systems`, `project-riset-smoke-fase-5-references.ris` — TY JOUR, AU "Kucsko, G." dkk., TI, JO Nature, PY 2013, DO 10.1038/nature12373, UR, ER |
| `GET /projects/1/exports/bibtex` | 200, `application/x-bibtex`, `project-riset-smoke-fase-5-references.bib` — `@article{kucsko2013nanometrescale, ...}` semua field benar |
| `GET /projects/1/papers/1/exports/ris` | 200, `nanometre-scale-thermometry-in-a-living-cell.ris`, isi hanya paper itu |
| `GET /projects/1/papers` (props Inertia) | 200 — `exportHistories` berisi 3 baris (ris/1, bibtex/1, ris/1), terbaru dulu |
| Riwayat di DB | 3 baris tercatat (ris 1, bibtex 1, ris 1) |

Setelah smoke: user + proyek + paper smoke dihapus via tinker (users=0, projects=0, papers=0, saved=0, exports=0 di DB dev). Server `artisan serve` dihentikan.

## Environment — pemulihan setelah restart ke-7

VM restart ke-7 terjadi ~06:27 WIB 3 Des (uptime 0 menit saat dicek 06:28 WIB) — toolchain (PHP/Composer/MySQL/Redis) dan data MySQL hilang lagi; percobaan recovery pertama ikut mati bersama restart (hanya sempat RECOVER-START). Script recovery dipindah ke path persisten `~/workspace/recover-toolchain.sh` (bukan /tmp yang ikut terhapus) dan dijalankan ulang: replay runtime selesai cepat, instalasi dari ledger (apt update 53 MB dalam 44 detik — mirror jauh lebih cepat kali ini; install exit 0), MySQL aktif, Redis PONG, DB ai_research dibuat ulang + migrate 7/7, `composer test` 90 passed. Total pemulihan ~3 menit dari script kedua.

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (06:32 WIB):

- RAM total 7.7 GiB; used 6.6 GiB; free 323 MiB; available 1174 MiB.
- Swap total 1.0 GiB (penggunaan tidak dicatat pada snapshot ini).
- Filesystem `/`: 7.5 GiB total, 416 MiB used, 6.9 GiB available (6%).
- Load average: 1.02, 1.00, 0.50.
- Uptime 5 menit (restart ke-7).
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` juga telah dihentikan.

## Status akhir

Fase 5 selesai dan terverifikasi. **MVP (Fase 0–5) SELESAI:** autentikasi, proyek penelitian, pencarian jurnal, validasi metadata, workspace jurnal tersimpan, dan ekspor RIS/BibTeX — aplikasi UP, migrasi berjalan (7/7), tes lulus (90/90), Vite build OK, ekspor live terbukti dengan DOI nyata (RIS + BibTeX benar, riwayat tercatat). BERHENTI di sini — modul AI analysis, literature comparison, research gap, Mendeley, dan bot WA/Telegram TIDAK dimulai tanpa persetujuan user.
