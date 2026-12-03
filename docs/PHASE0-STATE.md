## PHASE 0 STATE — AI Research Assistant

**Tanggal:** 2026-12-02 (WIB, UTC+07)
**Relay AI:** APInex lokal di 127.0.0.1:20129 (dipindah dari PecutAI, kuota habis)
**Combo model:** free/deepseek-v4.1-flash + free/gpt-6-luna, aggregator free/deepseek-v4-pro-0813
**Instalasi:** Laravel 12.75.0 sudah terpasang (PHP 8.3.6, MySQL aktif, artisan about hijau) — SUDAH BERES, tidak diubah.

---

### 1. Status layanan (Redis, Nginx, PHP-FPM)

| Layanan | Status | Catatan |
|---------|--------|---------|
| Redis | ON (daemon hidup, `redis-cli ping` = PONG) | systemd melaporkan `failed` karena masalah USER (status 217), tetapi daemon siap melayani koneksi di 127.0.0.1:6379. Queue driver Redis bekerja. |
| Nginx | OFF (inactive) | Dibiarkan mati sengaja demi RAM VM (~1,1 GB tersedia). Tidak dibutuhkan untuk CLI (`artisan`, `composer test`, `queue:work`). |
| PHP-FPM | OFF (inactive) | Dibiarkan mati sengaja demi RAM. Tidak dibutuhkan untuk CLI. Aktifkan saat siap serve HTTP via Nginx. |

Alasan intentional off: VM hanya punya ~1,1 GB RAM available (DECISION-MVP.md prioritas hemat RAM). Nginx + PHP-FPM hanya diperlukan saat HTTP endpoint perlu diakses, belum di Fase 0.

---

### 2. Job dummy lewat Redis queue

- `.env`: `QUEUE_CONNECTION=redis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6379` (sudah terkonfigurasi).
- Job dibuat: `app/Jobs/TestDummyJob.php` (implementasi `ShouldQueue`).
- `handle()`: `Log::info('Dummy job executed via Redis queue')` + tulis `storage/logs/dummy.log`.
- Dispatch via `php artisan tinker` → `App\Jobs\TestDummyJob::dispatch()`.
- Worker: `php artisan queue:work --once --queue=default --sleep=1 --tries=1` → exit 0.
- Hasil: **BERHASIL**. Worker output: `TestDummyJob RUNNING ... DONE (96.68ms)`. `storage/logs/dummy.log` berisi: `Dummy job executed at 2026-12-02 11:55:26`. Redis queue `queues:default` terisi dan diproses.

---

### 3. composer test

- Perintah: `COMPOSER_ALLOW_SUPERUSER=1 composer test` (dijalankan sebagai root, butuh override).
- Hasil: **LULUS**.
  - `Tests\Unit\ExampleTest` — that true is true — 0.01s — PASS
  - `Tests\Feature\ExampleTest` — the application returns a successful response — 0.61s — PASS
  - Tests: 2 passed (2 assertions), Duration: 0.89s

---

### 4. Penggunaan resource VM (free -m)

```
              total        used        free      shared  buff/cache   available
Mem:            7934        7552         137          41         552         381
Swap:           1023         402         621
```

- MemTotal: ~7.9 GB (container), available: ~381 MB
- Swap: 1 GB total, ~402 MB digunakan, ~621 MB tersisa
- `/dev/loop0` partition 1024M, prioritas -1

---

### 5. Catatan penting

- Tidak ada modul MVP apa pun yang dibangun (sesuai instruksi: berhenti sebelum Fase 1).
- Dokumen referensi telah dibaca: PHASE0-AUDIT.md, SPEC.md, DECISION-MVP.md.
- Sistem siap untuk Fase 1 setelah persetujuan pengguna.
