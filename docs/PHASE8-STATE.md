# PHASE 8 STATE — AI Research Assistant

Tanggal: 2026-12-03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse. Integrasi Mendeley (modul F-07 Mendeley OAuth SPEC §6, diadaptasi ke realitas vault — lihat "Keputusan desain").

## Ringkasan

Fase 8 (integrasi Mendeley) telah diselesaikan. Aplikasi Laravel kini dapat: menampilkan status koneksi Mendeley live di dashboard (nama profil, jumlah dokumen library, tombol Hubungkan/Putuskan), menyimpan satu saved paper ke library Mendeley ("Save to Mendeley", idempotent — tidak membuat duplikat bila paper yang sama sudah tersimpan, termasuk di proyek lain), mengimpor dokumen library Mendeley menjadi saved paper (dedupe DOI dulu, lalu judul+ tahun — aturan yang sama seperti Fase 4), dan mencatat setiap sinkronisasi di tabel `mendeley_sync_logs` (arah import/export, jumlah baru/sudah ada/gagal, status, pesan). Semua sinkronisasi berjalan sebagai queued job (queue `mendeley`, tries 2). Bila Mendeley tidak tersedia / tidak berizin / kena rate limit, halaman tidak crash — kegagalan dicatat jujur di log dan UI menampilkan pesan yang jelas, dan ekspor RIS/BibTeX Fase 5 tetap tersedia sebagai fallback (disebutkan di UI).

Catatan serah terima: Fase 8 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB 2 Des ("lu aja yg buatlah" / "lanjutin project Hermes") dan persetujuan "gas" 10:31 WIB 3 Des — Hermes TIDAK dipanggil. Kredensial Mendeley sudah terhubung + terverifikasi live SEBELUM fase ini dimulai (10:29 WIB 3 Des, profil 200) — tidak ada pendaftaran app baru, tidak ada secret yang diminta atau dicatat. TIDAK ada bot WA/Telegram — itu Fase 9, terpisah.

## Keputusan desain

- **Adaptasi vault (penyimpangan dari SPEC, dicatat di sini):** SPEC §6 menulis alur OAuth Laravel sendiri (redirect ke Mendeley, callback, simpan token terenkripsi di backend). Itu TIDAK diimplementasikan — dan sengaja: token OAuth sudah dipegang vault Muse sebagai `custom.mendeley` (app "Ai Research Assistant", client ID 28168, scope `all`, redirect URI vault `https://agent.meta.ai/api/hatch/oauth/callback`), dan callback itu milik vault, bukan localhost. Maka: **tidak ada route/callback OAuth di Laravel, tidak ada token apa pun di database Laravel.** Vault adalah penyimpanan token terenkripsi — ini memenuhi maksud SPEC ("store tokens encrypted in backend") sekaligus keputusan (5) DECISION-MVP.md (kredensial via vault, jangan pernah ada secret di source code). Laravel hanya memanggil Mendeley lewat helper yang sudah terverifikasi (`~/workspace/custom-connectors/custom.mendeley/bin/mendeley.py`), yang mencetak `hsurr:` surrogate per panggilan dan runtime menukar jadi token asli hanya saat egress ke `api.mendeley.com`.
- **Disconnect = lokal saja:** tombol "Putuskan Mendeley" hanya mengubah status baris `mendeley_connections` jadi `disconnected` dan menghentikan semua sync — kredensial di vault TIDAK dicabut (ditulis eksplisit di teks UI dan di sini). Pencabutan sesungguhnya dilakukan di pengaturan Muse. Reconnect hanya menjalankan live check ulang (profil + daftar dokumen) dan mengembalikan status `connected`.
- **MendeleyClient = `ProcessMendeleyClient` via Symfony Process:** path helper bisa diatur lewat env `MENDELEY_HELPER_PATH` (default path helper terverifikasi), timeout 30 detik. Output JSON helper di-parse ke `MendeleyResult` (ok/status/data/error/rateLimited/unauthorized); helper hilang / exit non-zero / JSON tidak valid / output kosong → `unavailable` dengan pesan jelas, bukan exception yang merobohkan halaman. 401 → `unauthorized`, 429 → `rateLimited`, 403/404 → pesan error dari API.
- **Status koneksi di-cache 10 menit** (`status_cache_ttl` 600): `statusSummary()` memakai `Cache::remember` untuk profil + hitung library; baris `disconnected` tidak pernah memanggil API (dibuktikan test: 0 panggilan). `fresh: true` memaksa live check (dipakai reconnect + tombol "Periksa koneksi").
- **Save idempotent dua lapis:** (1) bila `saved_papers.mendeley_document_id` sudah terisi → `already_saved`, tanpa panggilan API; (2) bila paper yang sama (paper_id) sudah punya id Mendeley di proyek lain milik user yang sama → id itu dipakai ulang, tanpa panggilan API. Bila belum ada, `POST /documents` dengan title/type/DOI (+authors/year/source/abstract bila ada) dan id hasil disimpan di saved paper.
- **Import dedupe = aturan Fase 4:** per dokumen Mendeley, cari paper lewat `Paper::findOrCreateFromNormalized` (DOI dulu, lalu title_key+tahun); dokumen tanpa judul yang bisa dipakai dihitung `failed` (bukan crash); hasil akhir `done` / `partial` (ada yang gagal) / `failed` (semua gagal / API gagal). Id Mendeley disimpan di saved paper hasil impor, supaya save berikutnya jadi no-op.
- **Job:** `SaveToMendeley` (queue `mendeley`, tries 2, timeout 120) dan `ImportFromMendeley` (queue `mendeley`, tries 2, timeout 300). Rate limit → job di-release 60 detik (pola yang sama seperti Fase 6/7; driver sync tidak menjalankan ulang job yang di-release — test menegaskan log tetap `running` lalu sukses pada dispatch manual kedua). Unavailable → job menandai log `failed` dengan pesan, bukan melempar. Duplicate dispatch di-save dicegah dengan `markExportDone` bila log sudah `done`.
- **Otorisasi:** proyek dicek lewat `$request->user()->researchProjects()->findOrFail()` (proyek orang lain 404); tamu di-redirect ke login (web) / 401 (JSON). Throttle 10/menit pada semua POST Mendeley.
- **UI:** `MendeleyConnectionPanel.vue` (dashboard: badge status, nama + email profil, jumlah dokumen, tombol Hubungkan/Periksa/Putuskan + catatan vault + fallback RIS/BibTeX); `SaveToMendeleyPanel.vue` (halaman saved paper: tombol simpan, polling status tiap 3 detik, label tersimpan + ID Mendeley, pesan gagal + fallback); `MendeleyImportPanel.vue` (halaman daftar saved paper: tombol impor, polling, ringkasan jumlah baru/sudah ada/gagal). Semua mengikuti pola `FullTextPanel.vue`/`KeywordPanel.vue` (axios + polling 3 detik, label Bahasa Indonesia).
- **Insiden saat build:** satu edit `AppServiceProvider.php` sempat menghapus binding `KeywordResearchService` dan merusak file; diperbaiki dengan penulisan ulang penuh file yang sama. `composer test` penuh sesudahnya (208/208, termasuk semua test keyword Fase 7) membuktikan tidak ada regresi.

## File diubah atau ditambahkan

- `config/mendeley.php` (BARU) — `helper_path` (env `MENDELEY_HELPER_PATH`, default path helper terverifikasi), `timeout` 30, `status_cache_ttl` 600, `queue` mendeley, `import_limit` 100, + dokumentasi adaptasi vault.
- `app/Services/Mendeley/MendeleyResult.php` (BARU) — DTO: ok/status/data/error/rateLimited/unauthorized + factory `success()`/`failure()`.
- `app/Services/Mendeley/MendeleyClientInterface.php` (BARU) — `profile()`, `listDocuments()`, `getDocument()`, `addDocument()`, `deleteDocument()`.
- `app/Services/Mendeley/ProcessMendeleyClient.php` (BARU) — Symfony Process → helper, parse JSON, pemetaan 401/429, helper hilang / JSON tidak valid / output kosong → unavailable.
- `app/Services/Mendeley/MendeleyService.php` (BARU) — `statusSummary()` (cache + live check), `refreshStatus()`, `isConnected()`, `disconnect()` (lokal saja), `reconnect()`, `savePaper()` (idempotent + reuse lintas proyek), `importDocuments()` (dedupe DOI lalu title_key+tahun), `normalizeDocument()`, `startSyncLog()`/`finishSyncLog()`/`touchSync()`.
- `app/Services/Mendeley/MendeleyUnavailableException.php`, `MendeleyRateLimitedException.php` (BARU).
- `app/Models/MendeleyConnection.php` (BARU) — status connected/disconnected/unavailable; profile_name/email, mendeley_user_id, library_count, connected_at, last_sync_at, last_error; `user_id` unique.
- `app/Models/MendeleySyncLog.php` (BARU) — direction import/export, status running/done/failed/partial, imported/skipped/failed counts, message; scope `latestFor()`.
- `app/Models/User.php` — relasi `mendeleyConnection()` HasOne + `mendeleySyncLogs()` HasMany.
- `app/Models/SavedPaper.php` — `mendeley_document_id` masuk `$fillable`.
- `app/Jobs/SaveToMendeley.php` (BARU) — queue mendeley, tries 2, timeout 120; rate limit → release 60; unavailable → log failed.
- `app/Jobs/ImportFromMendeley.php` (BARU) — queue mendeley, tries 2, timeout 300; pola yang sama.
- `app/Http/Controllers/MendeleyController.php` (BARU) — `status` (GET), `reconnect` (POST), `disconnect` (POST, lokal saja), `save` (POST 200 already_saved / 202 queued / 503 belum terhubung), `saveStatus` (GET polling), `import` (POST 202 / 503), `importStatus` (GET polling, kunci `*_count`). Perbaikan saat test: `importStatus` sempat memakai kunci `imported/skipped/failed` — diseragamkan ke `imported_count/skipped_count/failed_count` agar cocok dengan komponen Vue.
- `app/Http/Controllers/SavedPaperController.php` — constructor inject `MendeleyService`; `index()` mengirim prop `mendeley` {connected, lastImport}; `show()` mengirim prop `mendeley` {document_id, connected}.
- `app/Providers/AppServiceProvider.php` — binding `MendeleyClientInterface → ProcessMendeleyClient` (singleton) + `MendeleyService` (singleton). Lihat insiden di atas.
- `routes/web.php` — 7 route Mendeley: `GET /mendeley/status`, `POST /mendeley/reconnect`, `POST /mendeley/disconnect`, `POST /projects/{project}/papers/{savedPaper}/mendeley`, `GET …/mendeley/status`, `POST /projects/{project}/mendeley/import`, `GET …/mendeley/import/status` (POST throttle 10,1); closure dashboard kini mengirim prop `mendeley`.
- `database/migrations/2026_12_03_000010_create_mendeley_connections_table.php` (BARU) — user_id FK cascade unique, status enum, profil + library_count + connected_at/last_sync_at/last_error.
- `database/migrations/2026_12_03_000011_create_mendeley_sync_logs_table.php` (BARU) — user_id + project_id + saved_paper_id (nullable, FK cascade/set null), direction/status enum, counts, message.
- `database/migrations/2026_12_03_000012_add_mendeley_document_id_to_saved_papers_table.php` (BARU) — string 100 nullable.
- `database/factories/MendeleyConnectionFactory.php`, `MendeleySyncLogFactory.php` (BARU) — data fake generik (bukan data profil asli user).
- `resources/js/Components/MendeleyConnectionPanel.vue` (BARU), `SaveToMendeleyPanel.vue` (BARU), `MendeleyImportPanel.vue` (BARU).
- `resources/js/Pages/Dashboard.vue` — prop `mendeley` + `MendeleyConnectionPanel`.
- `resources/js/Pages/Projects/SavedPapers/Show.vue` — prop `mendeley` + `SaveToMendeleyPanel` (setelah FullTextPanel).
- `resources/js/Pages/Projects/SavedPapers/Index.vue` — prop `mendeley` + `MendeleyImportPanel` (di atas daftar).
- `tests/Support/FakeMendeleyClient.php` (BARU) — fake scripted untuk batas API Mendeley (hasil per-metode + override error + pencatat panggilan).
- `tests/Unit/MendeleyServiceTest.php` (BARU, 15 test) — save menyimpan id + log done; idempotent bila sudah tersimpan; reuse id lintas proyek; save saat disconnected → exception + 0 panggilan API; gagal 403 → log failed; rate limit → exception; impor dedupe DOI + judul/tahun (1 baru, 2 dilewati); dokumen tanpa judul → failed/partial; impor disconnected / rate limit; disconnect menonaktifkan sync; statusSummary live + cache (panggilan ke-2 tanpa API, `fresh: true` memanggil lagi); disconnected tanpa panggilan API; unauthorized → status unavailable + last_error.
- `tests/Unit/ProcessMendeleyClientTest.php` (BARU, 9 test) — stub helper Python: profile/documents/add/delete OK; 401 → unauthorized; 429 → rateLimited; JSON tidak valid / output kosong → unavailable; helper hilang → unavailable. Pelajaran saat test: mode stub yang dikirim lewat `putenv()` TIDAK sampai ke child process (Symfony Process mewarisi `$_SERVER`, bukan env hasil `putenv`) — mode kini dibakar langsung ke file stub per test.
- `tests/Feature/MendeleyTest.php` (BARU, 18 test) — dashboard berisi seksi Mendeley (connected + nama + jumlah) dan disconnected tanpa panggilan API; status/reconnect/disconnect endpoint; disconnect lalu save → 503 + 0 panggilan; save dispatch (sync: langsung tersimpan, polling → saved; Queue::fake: assertPushed + polling → running); already_saved tanpa dispatch; gagal save → polling failed; rate limit → log tetap running lalu dispatch manual kedua sukses; impor dispatch + 1 dokumen masuk + polling done; impor via Queue::fake; impor gagal → polling failed; impor disconnected → 503; show/index berisi prop mendeley; tamu redirect/401; proyek orang lain 404.
- `~/workspace/custom-connectors/custom.mendeley/bin/mendeley.py` — perintah BARU `delete-document` (DELETE /documents/{id}); perbaikan `add-document` (lihat pelajaran di bawah); perbaikan respons kosong 204; dokumentasi di `CONNECTOR.md` diperbarui dengan dua pelajaran baru.
- `docs/PHASE8-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code (token hanya di vault; helper mencetak surrogate, bukan token asli). Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 3 migrasi baru Ran (000010 mendeley_connections, 000011 mendeley_sync_logs, 000012 mendeley_document_id di saved_papers); total 16 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`).
- `php artisan route:list --name=mendeley`: 7 route tampil (status, reconnect, disconnect, save, save status, import, import status).
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset.

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **208 tests passed, 910 assertions**, durasi ~20 detik. Naik dari 166 test Fase 7 (+42 test Fase 8: 15 unit service + 9 unit process client + 18 feature, 0 regresi).

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 12,35 detik (chunk Dashboard, Show, Index ikut ter-build ulang dengan panel baru).

Smoke test live terhadap API Mendeley asli via helper (10:45–10:47 WIB 3 Des):

| Langkah | Hasil |
|---|---|
| `profile` | **200** — zulfikar Ahmad Naqshabandi, id profil `b6ed79db-…`, email terdaftar |
| `documents --limit 5` | **200** — count 0 (library masih kosong, sesuai kondisi awal) |
| `add-document` "SMOKE TEST — DELETE ME" (DOI 10.9999/smoke-test-delete-me) — percobaan 1 | **400** `"'Content-Disposition' header is required"` — body JSON polos ditolak (lihat pelajaran 3) |
| `add-document` yang sama — percobaan 2 (multipart) | **400** sama — multipart bukan jalurnya |
| `add-document` yang sama — percobaan 3 (vendor media type) | **201** — id `d4722de0-e0c7-3eb9-b5aa-e6d02845b7ff`; `documents` lalu count 1 |
| `delete-document` id tersebut | **204** — count kembali 0 (perintah delete sempat melaporkan error parse JSON karena body 204 kosong — lihat pelajaran 5; dokumennya sendiri sudah terhapus) |
| `add-document` "SMOKE TEST 2 — DELETE ME" (siklus verifikasi ke-2) | **201** — id `8713e089-f99e-3d5f-a128-9a4cd7c69bcf`; count 1 |
| `delete-document` id tersebut (setelah perbaikan 204) | **204** — output bersih `{"status": 204, "deleted": true}`; count kembali 0 |
| `profile` + `documents` akhir | **200** / **200** count 0 — library kembali kosong, tidak ada dokumen smoke yang tertinggal |

Pelajaran Mendeley yang ditemukan dan diverifikasi live selama Fase 8 (semuanya sudah masuk `CONNECTOR.md`):

1. **Scope `all` saja** (ditemukan sebelum Fase 8, diulang di sini karena fondasi): scope granular (`library:read library:write profile:read`) ditolak `invalid_scope`; hanya `all` yang diterima.
2. **Cloudflare 1010:** User-Agent default urllib diblokir 403; helper mengirim User-Agent browser di setiap panggilan.
3. **Vendor media type untuk POST /documents:** membuat dokumen dari metadata butuh `Content-Type: application/vnd.mendeley-document.1+json` (+ `Accept` yang sama). Dengan `application/json` polos, gateway menganggap panggilan itu upload PDF dan menjawab 400 `"'Content-Disposition' header is required"`. Multipart/form-data juga BUKAN jalurnya (tetap 400) — dibuktikan dua percobaan gagal sebelum percobaan ke-3 berhasil 201. Referensi: dev.mendeley.com "Add a document to a group" (POST /documents body JSON).
4. **Vendor Accept bersifat per-resource:** `Accept: application/vnd.mendeley-document.1+json` yang dikirim ke `/profiles/me` dijawab **406** — profil kembali 200 hanya setelah header itu dibatasi ke pembuatan dokumen saja.
5. **DELETE 204 body kosong:** DELETE menjawab 204 tanpa body; helper lama mencoba mem-parse body kosong sebagai JSON dan melaporkan error padahal dokumen sudah terhapus. Helper kini memperlakukan body kosong sebagai sukses.

Setelah smoke: library Mendeley kembali kosong (count 0, terverifikasi). Tidak ada data smoke di database development (semua test memakai SQLite in-memory). `php artisan up` dijalankan.

## Environment

**VM restart ke-9 terjadi ~10:31 WIB 3 Des** (uptime 2 menit saat pengecekan 03:32 UTC) — TEPAT sebelum Fase 8 dimulai, sesaat setelah user berkata "gas". Toolchain sudah dipulihkan di awal sesi via `bash ~/workspace/recover-toolchain.sh` (PHP 8.3.6, MySQL aktif, Redis PONG, DB dibuat ulang + 13 migrasi, `composer test` 166 lolos), lalu 3 migrasi Fase 8 dijalankan di atasnya. Relay Milionseek health `{"status":"ok"}` (diperiksa ulang 07:17 WIB; relay tidak dipakai Fase 8 — tidak ada panggilan LLM). Direct egress tetap mati (semua HTTP keluar lewat proxy env).

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (10:47 WIB, akhir Fase 8):

- RAM total 7.7 GiB; used 7.2 GiB; free 142 MiB; available 596 MiB.
- Filesystem `/`: 7.5 GiB total, 377 MiB used, 7.2 GiB available (5%).
- Load average: 1.20, 0.91, 0.71.
- Uptime 16 menit (restart ke-9).
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir.

RAM available 596 MiB lebih tipis dari akhir Fase 7 (930 MiB) — sebagian besar dipakai cache/buffer (774 MiB) dan proses build Vite; tidak ada proses baru yang dibiarkan jalan.

## Status akhir

Fase 8 selesai dan terverifikasi. **Integrasi Mendeley bekerja end-to-end dengan API asli:** profil live 200, library count live, save-to-Mendeley idempotent (termasuk reuse lintas proyek), impor dengan dedupe DOI + judul/tahun, disconnect lokal tanpa mencabut kredensial vault, kegagalan Mendeley dilaporkan jujur dengan fallback RIS/BibTeX — aplikasi UP, migrasi berjalan (16/16), tes lulus (208/208), Vite build OK, smoke live terbukti (tambah 201 + hapus 204, dua siklus, library kembali kosong). BERHENTI di sini — Fase 9 (bot WA/Telegram) adalah fase terpisah dan TIDAK dimulai tanpa persetujuan user + kredensial (token Telegram dari BotFather via vault; WhatsApp butuh Meta Business app + nomor — paling berat, Telegram dulu).
