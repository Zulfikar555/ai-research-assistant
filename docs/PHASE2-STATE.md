# PHASE 2 STATE — AI Research Assistant

Tanggal: 2026-12-02 (WIB, UTC+07)
Status: SELESAI — menunggu persetujuan sebelum Fase 3

## Ringkasan

Fase 2 (F-02 Modul Proyek Riset) telah diselesaikan dalam batas scope. Skema menggunakan kolom `title` dan `description` sesuai model/migrasi yang sudah ada; status yang diizinkan ialah `active` dan `archived`. Tabel memiliki `user_id` foreign key ke `users` dengan cascade delete dan timestamps. CRUD lengkap tersedia pada `/projects` melalui Laravel resource routes dan Vue 3 + Inertia. Index dan seluruh operasi proyek dibatasi ke relasi pemilik terautentikasi; akses lintas pemilik menghasilkan 404. `user_id` selalu ditetapkan server-side.

Tidak ada fitur pencarian jurnal, validasi metadata, penyimpanan jurnal, RIS/BibTeX, atau modul lain yang dibangun.

## Migrasi dan verifikasi backend

- Migrasi existing `2026_12_02_121330_create_research_projects_table` dijalankan sukses dengan `php artisan migrate --force` (Batch 2).
- `php artisan migrate:status`: semua migrasi termasuk `research_projects` berstatus Ran.
- Resource routes terverifikasi: index, store, create, show, update, destroy, edit.
- `php artisan up` dijalankan dan status maintenance akhir UP.
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset.

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **38 tests passed, 144 assertions**, durasi 3.12s. Termasuk 6 feature tests proyek untuk guest redirect, daftar terisolasi, create/server-side ownership, validasi, CRUD pemilik dan isolasi show/edit/update/delete lintas pemilik.

`NODE_OPTIONS='--max-old-space-size=256' npm run build`: sukses, Vite mentransformasi 801 modul.

Smoke test lokal via `php artisan serve --host=127.0.0.1 --port=8227`:

| Endpoint | Hasil |
|---|---|
| `/` | 200 |
| `/login` | 200 |
| `/register` | 200 |
| `/projects` tanpa autentikasi | 302 ke `/login` |
| `/projects/create` tanpa autentikasi | 302 ke `/login` |

Tes feature memverifikasi halaman Inertia Projects/Index, Create, Edit, dan Show bagi user terautentikasi serta alur CRUD. Server smoke test dihentikan setelah tes.

## File diubah atau ditambahkan

- `app/Models/ResearchProject.php` — mempertahankan model yang sudah ada; statuses constant, fillable, belongsTo.
- `database/migrations/2026_12_02_121330_create_research_projects_table.php` — migrasi existing diperiksa dan dijalankan, tidak dibuat ulang.
- `app/Models/User.php` — inverse `researchProjects()` hasMany.
- `app/Http/Controllers/ResearchProjectController.php` — CRUD, validasi, scoped lookup pemilik.
- `routes/web.php` — stub `/projects` diganti resource routes dengan auth middleware.
- `app/Http/Middleware/HandleInertiaRequests.php` — share flash success.
- `resources/js/Components/ProjectForm.vue` — form create/edit bersama.
- `resources/js/Pages/Projects/Index.vue` — dashboard daftar, pagination, status, actions.
- `resources/js/Pages/Projects/Create.vue` — form create.
- `resources/js/Pages/Projects/Edit.vue` — form edit.
- `resources/js/Pages/Projects/Show.vue` — detail proyek dan actions.
- `resources/js/Layouts/AuthenticatedLayout.vue` — navigasi Proyek riset desktop/mobile.
- `tests/Feature/ResearchProjectTest.php` — feature tests CRUD, validasi, dan ownership isolation.
- `docs/PHASE2-STATE.md` — laporan fase ini.
- `public/build/*` — hasil produksi `npm run build` (diabaikan Git menurut `.gitignore`).

Tidak ada token rahasia yang ditambahkan ke source code. Nginx dan PHP-FPM tetap mati.

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -h`, `df -h /`, dan `uptime`:

- RAM total 7.7 GiB; used 7.1 GiB; free 190 MiB; available 647 MiB.
- Swap total 1.0 GiB; used 340 MiB; free 683 MiB.
- Filesystem `/`: 7.5 GiB total, 392 MiB used, 6.9 GiB available (6%).
- Load average: 1.87, 1.52, 0.95.
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` juga telah dihentikan.

## Status akhir

Fase 2 selesai. Aplikasi UP, migrasi berjalan, tes lulus, build sukses, proses smoke-test dihentikan. Menunggu persetujuan sebelum Fase 3.
