# PHASE 9 STATE — AI Research Assistant

Tanggal: 2026-12-03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse. Integrasi Telegram bot (modul CHATBOT SPEC, Telegram dulu; WhatsApp hanya adapter terdokumentasi). **Fase 9 dari 9 — proyek selesai sampai fase terakhir.**

## Ringkasan

Fase 9 (bot Telegram) telah diselesaikan. Bot **@amoeba_agentbot** kini hidup dan menjawab di Telegram dengan backend + orchestrator yang sama seperti website: pengguna bisa `/search <topik>` (cari jurnal, balasan singkat 5 hasil teratas + tautan ke halaman pencarian web), `/analyze <DOI atau nomor paper>` (analisis AI paper tersimpan, hasilnya dikirim sebagai notifikasi saat selesai + tautan ke halaman analisis), `/status` (ringkasan proyek, paper, analisis, Mendeley, polling terakhir), `/start` (bind chat pemilik) dan `/help`. Hasil panjang tidak pernah dibuang ke chat — selalu tautan ke workspace web. Bot TIDAK PERNAH mengirim PDF (tidak ada jalur sendDocument sama sekali, dibuktikan test). Bot hanya menjawab chat pemilik yang terhubung; chat lain (termasuk grup) ditolak dengan satu kalimat pendek tanpa data apa pun.

Catatan serah terima: Fase 9 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB 2 Des ("lu aja yg buatlah") dan persetujuan "gas" 11:06 WIB 3 Des — Hermes TIDAK dipanggil. Token Telegram sudah terverifikasi live SEBELUM fase ini dimulai (getMe 200, 11:16 WIB) — tidak ada pendaftaran bot baru, tidak ada secret yang diminta atau dicatat. Bot sudah menjawab pesan asli user: 4x `/start` + "pp" diproses live 11:24 WIB (welcome + hint terkirim, owner ter-bind).

## Keputusan desain

- **Polling, bukan webhook (keputusan arsitektur, dicatat di sini):** VM tidak punya port publik (keputusan mengikat DECISION-MVP.md §1 — jangan buka port publik), jadi webhook Telegram TIDAK BISA mencapai VM ini. Fase 9 memakai **long polling**: `telegram:poll` (satu pass) dijadwalkan tiap menit via scheduler + worker queue memproses job bot. `TelegramWebhookController` (POST /telegram/webhook, cek secret header, CSRF di-except di bootstrap/app.php) tetap diimplementasikan untuk deployment publik di masa depan — di sana set webhook via helper + `TELEGRAM_WEBHOOK_SECRET`, dan polling berhenti otomatis (webhook dan polling saling eksklusif di sisi Telegram). `config/telegram.php` mendokumentasikan keputusan ini.
- **Adaptasi vault (penyimpangan dari SPEC, dicatat di sini):** seperti Mendeley Fase 8 — tidak ada token di Laravel atau di database. Token bot dipegang vault Muse sebagai `custom.telegram-bot` (host api.telegram.org, placement url_path_segment `/bot{}`); Laravel hanya memanggil Telegram lewat helper terverifikasi (`~/workspace/custom-connectors/custom.telegram-bot/bin/telegram.py`), yang mencetak `hsurr:` surrogate per panggilan dan runtime menukar jadi token asli hanya saat egress ke `api.telegram.org`. Ini memenuhi keputusan (5) DECISION-MVP.md (kredensial via vault, jangan pernah ada secret di source code).
- **RAW SURROGATE — pelajaran kritis (dibuktikan live 11:16 WIB 3 Des, sudah masuk CONNECTOR.md):** `url_with_surrogate_path_segment` meng-URL-quote surrogate (`hsurr%3A...`) dan egress sentinel hanya menukar string LITERAL `hsurr:...` — bentuk ter-quote tidak pernah tertukar, Telegram menjawab 404 "Not Found" (itulah yang terjadi pada dua percobaan vault pertama; tokennya sendiri benar — tes langsung mengembalikan 200 untuk bot yang sama). Perbaikan yang terverifikasi 2x getMe 200: ambil surrogate via `dynamic_credential_entry("custom.telegram-bot", "access_token")` dan sisipkan MENTAH (tanpa quote) ke path URL: `f"https://api.telegram.org/bot{surrogate}/{method}"` — ":" di dalam `hsurr:...` legal di path segment. SATU percobaan mentah sempat kena `RemoteDisconnected` sesaat; retry langsung berhasil — helper me-retry error koneksi sesaat sekali. JANGAN "perbaiki" kembali ke `url_with_surrogate_path_segment` — itu persis bug-nya.
- **Owner binding (single-user):** pemilik = user pertama yang terdaftar di aplikasi (`User::orderBy('id')->first()`). `/start` pertama dari chat pribadi mengikat chat itu sebagai owner (`bot_chats`, chat_id unik sebagai string — id Telegram 64-bit, id grup negatif). `/start` berikutnya dari chat lain ditolak ("sudah terhubung ke chat Telegram lain"). Sebelum ada binding, hanya `/start` yang dijawab; pesan lain dari orang asing ditolak singkat. Pesan dari bot lain dan update non-message di-skip diam-diam (tetap dicatat). Pesan grup ditolak (bot hanya melayani chat pribadi).
- **Dedupe welcome per batch:** user menekan `/start` 4x berturut-turut — dalam satu pass polling, welcome hanya dikirim sekali per chat (`welcomedThisBatch`, di-reset tiap `pollOnce()`). Tanpa ini user kebanjiran 4 pesan yang sama.
- **Offset offset-durable:** offset `getUpdates` disimpan di tabel `bot_settings` (bukan cache — cache hilang saat restart dan update lama akan diproses ulang). Offset maju per update SETELAH update itu ditangani; update "beracun" (handler throw) dicatat error-nya lalu dilewati supaya satu update buruk tidak pernah memblokir antrean. `getUpdates` TANPA offset hanya mengintip (tidak mengonsumsi) — dipakai smoke test supaya `/start` user tidak hilang sebelum bot sempat bind.
- **/search asinkron:** `/search` hanya memvalidasi + dispatch `TelegramSearchJob` (queue `telegram`, tries 2, timeout 180) lalu langsung membalas "Mencari jurnal...". Job menjalankan `AcademicSearchService::search` yang sama seperti web, lalu mengirim ringkasan: total hasil, 5 teratas (judul, tahun, maks 2 penulis, sumber, DOI), catatan jujur bila sebagian provider gagal (mis. rate limit), dan tautan ke halaman pencarian web dengan `?q=` terisi (tempat menyimpan paper). Proyek yang dipakai: proyek aktif terbaru milik owner; bila belum ada proyek, bot membalas minta buat proyek di web dulu.
- **/analyze + notifikasi:** `/analyze <DOI>` (atau nomor saved paper) mencari saved paper di proyek owner (DOI dinormalisasi via `PaperNormalizer::doi`, lalu id). Bila ada analisis yang sedang berjalan → balasan "sudah berjalan", tanpa duplikat. Bila belum ada → buat `PaperAnalysis` (status queued, `requested_via='telegram'`, `notify_chat_id`=chat) + dispatch `AnalyzeSavedPaper`. `AnalyzeSavedPaper::handle` — setelah mencapai status terminal (done/failed, termasuk gagal full-text hilang dan gagal rate-limit setelah tries habis; TIDAK saat release karena rate limit, karena status kembali queued) — dispatch `NotifyTelegramAnalysisJob`, yang memanggil `TelegramService::notifyAnalysisDone`: ringkasan (dipotong 1200 karakter) + relevansi + tautan halaman analisis, atau pesan gagal + error. Notifikasi hanya dikirim bila chat masih terikat (cek `bot_chats`); analisis dari web (`notify_chat_id` null) tidak pernah notifikasi — dibuktikan test.
- **/status:** hitung proyek, paper tersimpan, analisis selesai/berjalan, status Mendeley (`isConnected`), polling terakhir dari `bot_settings` + tautan workspace. Tanpa panggilan API live tambahan (identitas bot di-cache 1 jam).
- **Audit log:** setiap update masuk dan setiap pesan keluar dicatat di `bot_messages` (arah, perintah, teks dipotong 1000 karakter, status received/sent/failed/skipped/refused, error). Kegagalan kirim (mis. bot diblokir user, 403) dicatat sebagai nilai, bukan exception — halaman/polling tidak crash.
- **Rate limit:** 429 Telegram → `TelegramResult` rateLimited + retryAfter (dari `parameters.retry_after`); poll berhenti untuk pass itu dan mencoba lagi menit berikutnya; job search me-release sesuai retryAfter (tries 2).
- **Tidak ada PDF:** `TelegramClientInterface` tidak punya method kirim file sama sekali (dibuktikan test: tidak ada `sendDocument`/`sendPhoto`). Aturan SPEC "jangan kirim PDF otomatis" dipenuhi di level arsitektur, bukan sekadar janji.
- **WhatsApp (hanya dokumentasi):** SPEC meminta WhatsApp + Telegram, tapi WhatsApp butuh Meta Business app + nomor (belum ada) — adapter WhatsApp TIDAK dibangun. Bentuk adapter yang disiapkan: satu `TelegramService`-style service per channel di atas service yang sama (`AcademicSearchService`, `LiteratureAnalysisService`), webhook terpisah dengan verifikasi token Meta, tabel `bot_chats`/`bot_messages` yang sama dengan kolom channel. Detail di bagian bawah dokumen ini. Telegram didahulukan sesuai arahan user.

## File diubah atau ditambahkan

- `config/telegram.php` (BARU) — `helper_path` (env `TELEGRAM_HELPER_PATH`), `timeout` 30, `queue` telegram, `poll_limit` 100, `poll_sleep_seconds` 5, `bot_username` amoeba_agentbot, `max_reply_chars` 3800, `webhook_secret` env.
- `app/Services/Telegram/TelegramResult.php` (BARU) — DTO seperti `MendeleyResult` + `retryAfter`.
- `app/Services/Telegram/TelegramClientInterface.php` (BARU) — `getMe()`, `getUpdates(?offset, timeout)`, `sendMessage()`, `deleteMessage()`, `setWebhook()`, `deleteWebhook()`, `getWebhookInfo()`.
- `app/Services/Telegram/ProcessTelegramClient.php` (BARU) — Symfony Process → helper, parse JSON, pemetaan 401/403/404/429 (+retry_after), helper hilang / JSON tidak valid / output kosong / timeout → unavailable.
- `app/Services/Telegram/TelegramService.php` (BARU) — `ownerUser()`, `boundChat()`, `statusSummary()` (identitas bot di-cache 1 jam), `botIdentity()`, `handleUpdate()` (router perintah + otorisasi owner), `pollOnce()` (fetch + tangani + majukan offset per update), `beginBatch()` (reset dedupe welcome), `sendToChat()`/`sendToOwner()` (potong ke `max_reply_chars` + log), `notifyAnalysisDone()`, `workspaceUrl()`, `handleStart()` (bind/ tolak/ welcome sekali per batch), `handleSearch()` (dispatch job), `handleAnalyze()` (cari paper → buat analisis + dispatch), `handleStatus()`, `parseCommand()` (strip `@namabot`, case-insensitive).
- `app/Models/BotChat.php`, `BotMessage.php`, `BotSetting.php` (BARU) — binding chat owner, log pesan, key/value poller (offset, last_poll_at, last_poll_error).
- `app/Models/User.php` — relasi `botChats()` HasMany.
- `app/Models/PaperAnalysis.php` — `requested_via` + `notify_chat_id` masuk `$fillable`.
- `app/Jobs/TelegramSearchJob.php` (BARU) — queue telegram, tries 2, timeout 180; cek chat masih terikat → cari via `AcademicSearchService` → kirim ringkasan 5 teratas + total + tautan web; `failed()` mengirim pesan gagal (best effort).
- `app/Jobs/NotifyTelegramAnalysisJob.php` (BARU) — queue telegram, tries 2, timeout 60; hanya untuk status done/failed, delegasi ke `notifyAnalysisDone()`.
- `app/Jobs/AnalyzeSavedPaper.php` — hook notifikasi: `notifyTelegramIfTerminal()` dipanggil saat status terminal tercapai (gagal full-text hilang, selesai/gagal setelah try/catch, `failed()`); status queued (release rate limit) tidak notifikasi; analisis web tidak notifikasi.
- `app/Console/Commands/PollTelegramUpdates.php` (BARU) — `telegram:poll [--loop] [--timeout=N]`; satu pass default, `--loop` mengulang tiap `poll_sleep_seconds` detik sampai dihentikan.
- `app/Http/Controllers/TelegramWebhookController.php` (BARU) — POST /telegram/webhook: 404 bila secret belum dikonfigurasi, 403 bila secret header salah (`hash_equals`), 422 bila body bukan update, lalu `handleUpdate()`.
- `app/Providers/AppServiceProvider.php` — binding `TelegramClientInterface → ProcessTelegramClient` (singleton) + `TelegramService` (singleton).
- `routes/console.php` — `Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping()` (butuh `schedule:work` jalan).
- `routes/web.php` — dashboard mengirim prop `telegram` (`statusSummary`); route POST `/telegram/webhook` (throttle 60/menit, di luar grup auth).
- `bootstrap/app.php` — CSRF di-except untuk `/telegram/webhook` (Telegram tidak bisa mengirim token CSRF; autentikasi memakai secret header).
- `database/migrations/2026_12_03_000013_create_bot_chats_table.php` (BARU) — user_id FK cascade, chat_id string unique, chat_type, first_name, username, bound_at, last_seen_at.
- `database/migrations/2026_12_03_000014_create_bot_messages_table.php` (BARU) — user_id nullable, chat_id index, direction in/out, command, text (dipotong 1000), telegram_message_id, status enum, error.
- `database/migrations/2026_12_03_000015_create_bot_settings_table.php` (BARU) — key PK string, value text.
- `database/migrations/2026_12_03_000016_add_telegram_notify_to_paper_analyses_table.php` (BARU) — `requested_via` string 20 nullable, `notify_chat_id` string 30 nullable.
- `database/factories/BotChatFactory.php`, `BotMessageFactory.php` (BARU).
- `resources/js/Components/TelegramPanel.vue` (BARU) — panel dashboard: badge bot aktif, tautan @amoeba_agentbot, chat terikat + sejak kapan, polling terakhir, mode polling/webhook, daftar perintah, catatan "tidak pernah mengirim PDF".
- `resources/js/Pages/Dashboard.vue` — prop `telegram` + `TelegramPanel`.
- `tests/Support/FakeTelegramClient.php` (BARU) — fake scripted batas API Telegram (hasil per-metode + override error + pencatat panggilan + `sentTexts()`).
- `tests/Unit/TelegramServiceTest.php` (BARU, 23 test) — bind /start pertama; /start chat kedua ditolak; welcome sekali per batch; orang asing ditolak + tidak ada job; grup ditolak; pesan dari bot di-skip; /search dispatch job + balasan; /search tanpa proyek; query terlalu pendek; /analyze via DOI + via id; DOI tidak dikenal; analisis berjalan tidak diduplikat; /status berisi hitungan; perintah tidak dikenal + teks biasa → hint; notifikasi done (ringkasan + skor + tautan) dan failed; notifikasi di-skip bila chat tidak terikat; `pollOnce` memajukan offset + mencatat last_poll_at; rate limit tidak memajukan offset; identitas bot di-cache (getMe 1x); kegagalan kirim dicatat bukan throw; tidak ada method kirim file.
- `tests/Unit/ProcessTelegramClientTest.php` (BARU, 7 test) — stub helper Python (mode dibakar ke file per test, pelajaran Fase 8): getMe/getUpdates/send/delete OK; 401 → unauthorized; 429 → rateLimited + retryAfter 30; JSON tidak valid / output kosong → unavailable; helper hilang → unavailable.
- `tests/Feature/TelegramTest.php` (BARU, 9 test) — dashboard berisi panel Telegram (prop bound false); `telegram:poll` mengikat owner + memajukan offset + 2 balasan; poll tanpa update = no-op; webhook butuh secret (404 tanpa secret, 403 secret salah, 200 secret benar + bind, 422 body tidak valid); `TelegramSearchJob` mengirim ringkasan + tautan (stub search, termasuk catatan provider gagal); job search melewati chat tidak terikat; `NotifyTelegramAnalysisJob` done/failed/queued; analisis Telegram selesai → dispatch job notifikasi; analisis web selesai → TIDAK dispatch.
- `~/workspace/custom-connectors/custom.telegram-bot/` (BARU) — `connector.yaml`, `CONNECTOR.md` (termasuk pelajaran raw-surrogate yang menonjol + cara reconnect), `bin/telegram.py` (perintah getMe, getUpdates [--offset --timeout], sendMessage, deleteMessage, setWebhook, deleteWebhook, getWebhookInfo; surrogate RAW di path; retry sekali untuk error koneksi sesaat).
- `docs/PHASE9-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code (token hanya di vault; helper mencetak surrogate, bukan token asli). Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 4 migrasi baru Ran (000013 bot_chats, 000014 bot_messages, 000015 bot_settings, 000016 requested_via + notify_chat_id di paper_analyses); total 20 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`).
- `php artisan route:list --name=telegram`: POST `telegram/webhook` terdaftar; `php artisan list` menampilkan `telegram:poll`.
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset.

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **247 tests passed, 1046 assertions**, durasi ~20 detik. Naik dari 208 test Fase 8 (+39 test Fase 9: 23 unit service + 7 unit process client + 9 feature, 0 regresi).

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 6,63 detik (chunk Dashboard ikut ter-build ulang dengan panel baru).

Smoke test live terhadap API Telegram asli via helper (11:16–11:25 WIB 3 Des):

| Langkah | Hasil |
|---|---|
| `getMe` via helper | **200** — @amoeba_agentbot (id 9225338230, "Ambatukam") |
| `getUpdates` (intip, tanpa offset) | **200** — 5 update: 4x `/start` + 1x "pp", semua chat id owner, update_id terakhir 89944971 |
| `sendMessage` smoke test ke chat owner | **200** — message_id 7 |
| `deleteMessage` message_id 7 | **200** — `deleted: true` |
| `getUpdates` lagi (tanpa offset) | **200** — 5 update masih antre (tidak terkonsumsi smoke test) |
| `telegram:poll` (satu pass, setelah akun owner dibuat di DB dev) | **5/5 updates handled** — owner ter-bind (bot_chats 1, chat owner, username kucingorencleo), offset maju ke 89944972, last_poll_at tercatat; 2 balasan terkirim ke user: welcome + hint untuk "pp" (dedupe: 4x /start → 1 welcome) |
| `getUpdates --offset 89944972` | **200** — 0 update (offset bekerja terhadap API asli) |
| Dry-run live `AcademicSearchService` ("machine learning untuk pendidikan") | **20 hasil** dari Crossref (OpenAlex + Semantic Scholar sedang 429 — dilaporkan jujur di `errors`, seperti yang dilakukan job bot); 3 teratas paper nyata dengan DOI asli |

Pelajaran yang ditemukan dan diverifikasi live selama Fase 9 (semuanya sudah masuk `CONNECTOR.md`):

1. **Raw surrogate (lihat Keputusan desain):** `url_with_surrogate_path_segment` meng-quote surrogate → Telegram 404; sisipkan surrogate MENTAH ke path → 200 (2x getMe + 2x raw getMe + seluruh smoke di atas). Satu percobaan mentah kena `RemoteDisconnected` sesaat — retry langsung berhasil.
2. **Offset adalah konsumsi:** `getUpdates` tanpa offset hanya mengintip; offset hanya maju bila dilewatkan ke panggilan berikutnya. Offset yang disimpan di DB (bukan cache) bertahan melewati restart.
3. **Rate limit provider akademik saat smoke:** OpenAlex 429 ("daily budget shared IP habis") + Semantic Scholar 429 — Crossref tetap mengembalikan 20 hasil; job bot melaporkan provider yang gagal secara jujur, bukan gagal total.
4. **`user_id` tidak fillable di ResearchProject:** seed smoke pertama gagal (SQL 1364) karena `firstOrCreate(['user_id' => ...])` membuang user_id. Perbaiki: buat proyek lewat relasi `$user->researchProjects()->firstOrCreate(...)`. (Bukan bug aplikasi — hanya skrip seed; tidak ada perubahan model.)

Yang TIDAK diverifikasi live: perintah `/search` dan notifikasi `/analyze` yang dipicu user sungguhan (user belum mengirim `/search` saat fase ini selesai; jalur kirim pesan sudah terbukti live lewat smoke send/delete, dan logika perintah + job + notifikasi dicover 39 test dengan fake + dry-run search live di atas). Begitu user mengirim `/search` atau `/analyze`, poller + worker yang sudah jalan akan memprosesnya — periksa `bot_messages` dan `storage/logs/queue.log` bila tidak ada balasan.

## Environment

**VM restart ke-9 terjadi ~10:28 WIB 3 Des** (uptime 58 menit saat pengecekan 04:25 UTC) — SEBELUM Fase 9 dimulai. Toolchain sudah dipulihkan di awal sesi via `bash ~/workspace/recover-toolchain.sh` (PHP 8.3.6, MySQL aktif, Redis PONG, DB dibuat ulang + 16 migrasi, `composer test` 208 lolos), lalu 4 migrasi Fase 9 dijalankan di atasnya. Tidak ada restart selama Fase 9. Direct egress tetap mati (semua HTTP keluar lewat proxy env); relay LLM Milionseek tidak dipakai Fase 9 (tidak ada panggilan LLM selama build — analisis live tetap memakai relay yang sama seperti Fase 6 bila user meminta `/analyze`).

**Proses latar yang dibiarkan jalan (supaya bot menjawab):** `schedule:work` (pid 14933, menjalankan `telegram:poll` tiap menit) dan `queue:work redis --queue=telegram,academic-search,ai-analysis --timeout=300 --sleep=3 --tries=2` (pid 14970), log di `storage/logs/schedule.log` dan `storage/logs/queue.log`. Keduanya MATI saat VM restart — nyalakan lagi dengan dua perintah di atas (dari folder proyek). Akun smoke di DB dev: user `owner@localhost` ("Zulfikar Ahmad", password dev lokal — nilainya TIDAK dicatat di repo ini, HANYA akun dev lokal — DB dev dibuat ulang tiap restart, bukan akun asli user) + proyek "Riset Kopi (smoke)".

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (11:25 WIB, akhir Fase 9):

- RAM total 7,7 GiB; used 6,8 GiB; free 172 MiB; **available 946 MiB** (lebih lega dari akhir Fase 8: 596 MiB — cache ter-reclaim setelah restart; dua proses latar baru ~50–100 MiB).
- Filesystem `/`: 7,5 GiB total, 392 MiB used, 6,9 GiB available (6%).
- Load average: 0,89 / 0,93 / 0,57.
- Uptime 58 menit (restart ke-9).
- Proses Nginx/PHP-FPM tetap mati; `schedule:work` + `queue:work` jalan.

## WhatsApp — jalur yang disiapkan (belum dibangun)

WhatsApp butuh Meta Business app + nomor telepon (belum ada) — di luar fase ini. Bentuk adapter yang disiapkan, mengikuti pola Telegram di atas: satu service per channel (`WhatsappService`) di atas service yang sama (`AcademicSearchService`, `LiteratureAnalysisService`, `MendeleyService`), webhook terpisah (`POST /whatsapp/webhook`, verifikasi `hub.verify_token` + signature `X-Hub-Signature-256`), kredensial via vault (token akses Meta), dan tabel `bot_chats`/`bot_messages` yang sama dengan kolom `channel` (telegram/whatsapp). Aturan yang sama berlaku: balasan singkat + tautan workspace, tidak pernah kirim PDF otomatis, hanya jawab chat pemilik yang terhubung.

## Status akhir

Fase 9 selesai dan terverifikasi — **proyek AI Research Assistant selesai sampai fase terakhir (0–9).** Bot Telegram @amoeba_agentbot hidup dan menjawab dengan API asli: getMe 200, kirim 200 + hapus 200, polling live 5/5 update (owner ter-bind, offset 89944972), pencarian live 20 hasil, tes lulus (247/247), Vite build OK, migrasi berjalan (20/20), aplikasi UP, poller + worker jalan di latar. BERHENTI di sini — tidak ada fase berikutnya tanpa persetujuan user; yang tersisa adalah pemakaian (user mengirim /search atau /analyze) dan WhatsApp bila suatu hari Meta Business app + nomor disiapkan.
