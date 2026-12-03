# PHASE 7 STATE — AI Research Assistant

Tanggal: 2026-12-03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse. Fase AI kedua di luar MVP (Keyword Researcher + full-text analysis legal).

## Ringkasan

Fase 7 (Keyword Researcher + full-text analysis legal — modul F-06 Keyword Researcher SPEC/HERMES-ASSESSMENT §3.1 + prinsip full text legal) telah diselesaikan. Per proyek riset, LLM kini dapat menghasilkan variasi kata kunci Bahasa Indonesia + Inggris dari judul/deskripsi proyek (sinonim, istilah terkait, akronim — BUKAN mengarang paper), disimpan di tabel `keyword_sets`, ditampilkan di halaman proyek, dan dipakai untuk prefill form pencarian (Fase 3) lewat parameter `?q=`. Untuk saved paper yang punya PDF open-access legal, teks lengkap paper kini dapat diambil — HANYA dari OpenAlex `best_oa_location` (`pdf_url`) dan/atau Unpaywall API (tanpa API key, mailto dari `OPENALEX_MAILTO` yang sudah ada) — diunduh maksimal 20 MB + timeout, diekstrak dengan `pdftotext` (poppler-utils), disimpan di tabel `paper_full_texts`, lalu `LiteratureAnalysisService` dijalankan dengan `input_scope=full_text` HANYA bila teks berhasil diekstrak dan cukup panjang (≥1000 karakter); bila PDF tidak tersedia/tidak bisa diekstrak, analisis menolak jujur (422 + `full_text_available: false`) atau fallback ke scope abstract/metadata — tidak pernah diklaim full text bila teksnya tidak ada. UI menampilkan badge "Full text tersedia" + tombol analisis full-text di halaman saved paper, dan halaman hasil analisis menampilkan label "Berdasarkan full text".

Catatan serah terima: Fase 7 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB 2 Des ("lu aja yg buatlah" / "lanjutin project Hermes") dan persetujuan "semua" 07:19 WIB 3 Des — Hermes TIDAK dipanggil. TIDAK ada Mendeley, bot WA/Telegram, atau fase berikutnya — itu Fase 8 dan 9, terpisah.

## Keputusan desain

- **Keyword Researcher = `KeywordResearchService`** di `app/Services/AiAnalysis/` — memakai `LlmClient` yang sudah ada (TIDAK ada client LLM baru). Prompt sistem JSON-only meminta variasi kata kunci spesifik (sinonim, istilah terkait, akronim, ejaan alternatif) dari judul + deskripsi proyek, maks. 12 per locale (ID/EN), panjang maks. 100 karakter; hasil dibersihkan (trim, dedupe case-insensitive, buang kosong/non-string/terlalu panjang, cap 12). Hasil kosong → `failed` "LLM tidak menghasilkan kata kunci yang dapat dipakai."; LLM tidak tersedia → `failed` "LLM tidak tersedia, coba lagi nanti."; rate limit → set tetap `queued`, job di-release (pola yang sama seperti analisis Fase 6; driver sync tidak menjalankan ulang job yang di-release — test menegaskan set tetap `queued` lalu sukses pada dispatch manual kedua).
- **Full-text legal SAJA = `FullTextService` + `PdfTextExtractor`** — sumber HANYA (1) `pdf_url` tersimpan yang provider isi dari lokasi OA dan hanya bila record ditandai open access, (2) lookup Unpaywall by DOI (tanpa key, mailto saja) yang dihormati hanya bila `is_oa` true DAN ada `url_for_pdf`. Paywall, Sci-Hub, dan sumber bajakan lain TIDAK PERNAH disentuh. Download di-stream ke file temp (RAM aman), cap 20 MB, timeout 60 detik, tolak Content-Type `text/html` (landing page, bukan PDF), file kosong, dan PDF rusak. Ekstraksi via `pdftotext -layout` (poppler-utils) lewat `Symfony Process`; bila binary tidak ada → `failed` dengan pesan jelas (bukan crash job). Teks <1000 karakter → `failed` "terlalu pendek" (PDF mungkin hasil pindaian tanpa teks); teks disimpan terpotong maks. 300.000 karakter. Status `unavailable` (bukan `failed`) bila tidak ada PDF OA yang ditemukan — pembedaan yang jujur untuk UI.
- **Fallback Unpaywall saat download provider gagal:** link provider tidak selalu bisa diunduh — link `pdf_url` OpenAlex untuk Nature (DOI 10.1038/ncomms10874) mengarah ke redirect transit `idp.nature.com` yang hang untuk client server-side, sementara Unpaywall menunjuk PDF langsung `www.nature.com/articles/ncomms10874.pdf`. Bila download provider gagal DAN paper punya DOI, service melakukan lookup Unpaywall secara lazy (HANYA setelah gagal — download provider yang sukses tidak memakan panggilan API ekstra) dan mencoba URL-nya bila berbeda; bila keduanya gagal, pesan error menggabungkan keduanya ("Semua sumber PDF gagal — provider: … | unpaywall: …"). Download memakai User-Agent browser (`config ai.full_text.user_agent`) karena sebagian publisher menggantung/memblokir agen library generik.
- **Scope full text di `LiteratureAnalysisService`:** `inputScope(Paper, ?PaperFullText)` mengembalikan `full_text` HANYA bila `PaperFullText::isReady()` (status ready + `text_chars` ≥ min 1000); `sourceText()` memakai metadata + abstrak + teks lengkap (dipotong ke `max_full_text_chars` 30.000) bila scope full text, dan pesan sistem LLM menyebut scope itu. `QualityChecker::locatorFor()` mendapat parameter ke-4 `?string $fullText` → lokator "full text (karakter N)" bila kutipan ditemukan verbatim di teks lengkap; `evidenceSourceField()` memeriksa full text dulu. `AnalyzeSavedPaper` mendapat flag `useFullText`: bila full text yang diminta sudah tidak ada saat job jalan, analisis ditandai `failed` dengan jujur (bukan diam-diam fallback ke abstrak).
- **Job:** `GenerateKeywords` dan `FetchFullText` (queue `ai-analysis`, tries 2, timeout 300) — pola rate-limit/unavailable yang sama seperti Fase 6. `FetchFullText` hanya melempar rate limit ke job (status kembali `queued` + release); semua kegagalan lain dicatat di baris `paper_full_texts` sebagai `failed`/`unavailable`.
- **Otorisasi:** proyek dicek lewat `$request->user()->researchProjects()->findOrFail()` (proyek orang lain 404); paper harus milik proyek itu; tamu di-redirect ke login. Throttle 10/menit pada POST keywords dan POST full-text. `POST /projects/{project}/papers/{savedPaper}/analyses` kini menerima boolean opsional `full_text` (422 + `full_text_available: false` bila tidak ada full text yang siap).
- **UI:** `KeywordPanel.vue` (tombol "Generate kata kunci", polling status tiap 3 detik, chip ID+EN yang mengarah ke pencarian dengan `?q=`); `FullTextPanel.vue` (tombol ambil full text, polling, badge "Full text tersedia" + jumlah karakter + sumber, pesan gagal/unavailable + retry); `AnalysisPanel.vue` diperluas (props `fullTextAvailable`/`fullTextChars`, tombol "Analisis full text" bila tersedia dan scope terakhir ≠ full_text, penanganan 422); `Projects/Show.vue` (KeywordPanel + tautan pencarian/paper/perbandingan); `SavedPapers/Show.vue` (FullTextPanel + badge + props AnalysisPanel); `Search.vue` (prefill query dari `?q=` + chip kata kunci); `Analyses/Show.vue` (label scope "Berdasarkan full text" + catatan, dan perbaikan wording catatan kosong untuk scope full_text).

## File diubah atau ditambahkan

- `config/ai.php` — seksi BARU `keywords` (max_per_locale 12, max_keyword_length 100) dan `full_text` (max_pdf_mb 20, min_text_chars 1000, max_stored_chars 300000, download_timeout 60, extract_timeout 60, pdftotext_binary, user_agent browser); `analysis.max_full_text_chars` 30000.
- `config/academic.php` — provider BARU `unpaywall` (base_url `https://api.unpaywall.org/v2`, mailto dari `OPENALEX_MAILTO`, interval 1000, attempts 2, timeout 20).
- `app/Services/AiAnalysis/KeywordResearchService.php` (BARU) — `generate(ResearchProject): KeywordSet`, prompt JSON-only, pembersihan/dedupe/cap kata kunci.
- `app/Services/AiAnalysis/PdfTextExtractor.php` (BARU) — `available()`, `extract($pdfPath, $txtPath): ?string` via Process `pdftotext -layout`, normalisasi whitespace.
- `app/Services/AiAnalysis/FullTextService.php` (BARU) — `resolvePdfUrl()` (provider dulu, lalu Unpaywall), `resolveViaUnpaywall()` (hanya bila `is_oa` + `url_for_pdf`, 404 = null), `fetch()` (download + fallback Unpaywall lazy + ekstrak + simpan hasil jujur), `downloadPdf()` (stream ke temp, cap ukuran, tolak HTML/kosong, User-Agent browser).
- `app/Services/AiAnalysis/LiteratureAnalysisService.php` — `inputScope(Paper, ?PaperFullText)`, `sourceText(Paper, ?PaperFullText)`, `analyze(PaperAnalysis, ?PaperFullText)`, pesan sistem per scope, `evidenceSourceField()` memeriksa full text dulu.
- `app/Services/AiAnalysis/QualityChecker.php` — `locatorFor(..., ?string $fullText = null)` → "full text (karakter N)".
- `app/Jobs/GenerateKeywords.php` (BARU) — queue ai-analysis, tries 2, timeout 300, pola rate-limit seperti Fase 6.
- `app/Jobs/FetchFullText.php` (BARU) — pola yang sama; hanya rate limit yang dilempar ke job.
- `app/Jobs/AnalyzeSavedPaper.php` — flag `$useFullText`; memuat `PaperFullText` ready; bila hilang saat job jalan → analisis `failed` jujur.
- `app/Models/KeywordSet.php` (BARU) — status queued/running/done/failed, `keywords_id`/`keywords_en` JSON casts, helper `keywordsId()`/`keywordsEn()`.
- `app/Models/PaperFullText.php` (BARU) — status pending/running/ready/failed/unavailable, source provider/unpaywall, `isReady()` (ready + text_chars ≥ min).
- `app/Models/ResearchProject.php` — `keywordSets()` HasMany.
- `app/Http/Controllers/KeywordSetController.php` (BARU) — `store` (201 + dispatch, 200 already_running bila sedang jalan), `status` JSON.
- `app/Http/Controllers/FullTextController.php` (BARU) — `store` (201 + dispatch; 200 already_running / already_ready; failed/unavailable di-reset + re-dispatch), `status` JSON. Perbaikan saat test: `firstOrCreate` yang baru dibuat berstatus `pending` langsung kena cabang already_running — dibedakan dengan `wasRecentlyCreated`.
- `app/Http/Controllers/PaperAnalysisController.php` — `store` menerima `full_text` boolean (422 bila tidak ada full text siap).
- `app/Http/Controllers/SavedPaperController.php` — `show()` mengirim prop `fullText` (status, text_chars, source).
- `app/Http/Controllers/ResearchProjectController.php` — `show()` mengirim `latestKeywordSet`.
- `app/Http/Controllers/ProjectJournalSearchController.php` — `index()` mengirim `keywordSet` + `initialQuery` (dari `?q=`).
- `app/Providers/AppServiceProvider.php` — binding KeywordResearchService, PdfTextExtractor, FullTextService.
- `routes/web.php` — `POST /projects/{project}/keywords`, `GET …/keywords/{keywordSet}/status`, `POST /projects/{project}/papers/{savedPaper}/full-text`, `GET …/full-text/status` (POST throttle 10,1). Semua auth + ownership.
- `database/migrations/2026_12_03_000008_create_keyword_sets_table.php` (BARU) — project_id FK cascade, status enum, keywords_id/en JSON, generated_at, error_message.
- `database/migrations/2026_12_03_000009_create_paper_full_texts_table.php` (BARU) — paper_id FK cascade unique, source enum, source_url 2048, status enum, text LONGTEXT, text_chars, error_message.
- `database/factories/KeywordSetFactory.php`, `PaperFullTextFactory.php` (BARU).
- `resources/js/Components/KeywordPanel.vue` (BARU), `FullTextPanel.vue` (BARU).
- `resources/js/Components/AnalysisPanel.vue` — props fullTextAvailable/fullTextChars, tombol analisis full text, penanganan 422.
- `resources/js/Pages/Projects/Show.vue` — KeywordPanel.
- `resources/js/Pages/Projects/SavedPapers/Show.vue` — FullTextPanel + badge + props AnalysisPanel.
- `resources/js/Pages/Projects/Search.vue` — prefill dari `initialQuery` + chip kata kunci.
- `resources/js/Pages/Projects/Analyses/Show.vue` — perbaikan wording catatan kosong untuk scope full_text.
- `tests/Fixtures/sample.pdf` (BARU) — PDF kecil 838 byte, 3 baris teks yang bisa diekstrak (dibuat via skrip `/tmp/make-fixture-pdf.php`).
- `tests/Unit/PdfTextExtractorTest.php` (BARU, 4 test) — ekstrak fixture, file hilang → null, binary hilang → available false + null, available true.
- `tests/Unit/FullTextServiceTest.php` (BARU, 7 test) — resolvePdfUrl: provider diutamakan + tanpa panggilan Unpaywall; pdf tersimpan diabaikan bila tidak OA; Unpaywall OA / bukan OA / 404 / tanpa pdf_url / tanpa DOI-atau-pdf → null.
- `tests/Feature/KeywordGenerationTest.php` (BARU, 10 test) — store → done + kata kunci bersih; dedupe + cap 12; LLM kosong → failed; LLM unavailable → failed; rate limit → tetap queued lalu dispatch manual kedua → done (2 panggilan); sudah jalan → 200; proyek orang lain 404; tamu redirect; halaman proyek berisi latestKeywordSet; halaman pencarian berisi chip + prefill.
- `tests/Feature/FullTextTest.php` (BARU, 16 test) — fetch dari pdf_url provider → ready + tanpa panggilan Unpaywall; teks terlalu pendek → failed; via Unpaywall OA → ready source unpaywall; Unpaywall bukan OA / 404 → unavailable; tautan halaman web → failed; pdftotext hilang → failed; **fallback provider gagal → Unpaywall → ready**; kedua sumber gagal → failed "Semua sumber PDF gagal"; analisis full text → scope full_text + evidence source_field full_text + locator "full text (karakter…"; analisis full text tanpa full text → 422; full text pendek → fallback scope abstract; sudah ready → 200 already_ready; status endpoint; proyek orang lain 404; tamu redirect.
- `docs/PHASE7-STATE.md` — laporan fase ini.
- `~/workspace/recover-toolchain.sh` — `poppler-utils` ditambahkan ke daftar apt install, supaya `pdftotext` selamat dari VM restart berikutnya.
- `~/workspace/smoke7-final.sh` (BARU) — skrip smoke live Fase 7 (login XSRF, keyword, save paper, full text, analisis full text, cek render halaman, cleanup).

Tidak ada token rahasia yang ditambahkan ke source code (Unpaywall tanpa key; mailto dari env yang sudah ada). Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 2 migrasi baru Ran (000008 keyword_sets, 000009 paper_full_texts); total 13 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`).
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset (data smoke test dihapus manual setelah smoke, lihat di bawah).

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **166 tests passed, 717 assertions**, durasi ~15s. Naik dari 129 test Fase 6 (+37 test Fase 7: 4 unit extractor + 7 unit full-text service + 10 feature keyword + 16 feature full text, 0 regresi).

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 7.26s.

Smoke test live via `php artisan serve --host=127.0.0.1 --port=8001` + worker `queue:work redis --queue=ai-analysis --timeout=300 --sleep=3 --tries=2` (user + proyek smoke dibuat via tinker, login nyata via cookie XSRF — catatan: token XSRF BERUBAH setelah login karena session regenerate, jadi script smoke mengekstrak ulang token dari cookie jar setelah login; kalau tidak, semua POST berikutnya 419). LLM asli via relay Milionseek lokal (deepseek-v4.1-flash-free), tanpa 429 selama smoke. Skrip: `~/workspace/smoke7-final.sh`.

Jalur sukses (run ke-6, setelah 2 run gagal karena gangguan transien — lihat catatan di bawah):

| Langkah | Hasil |
|---|---|
| `POST /login` | 302 |
| `POST /projects/2/keywords` ("Termometri intraseluler dengan sensor fluoresen untuk biologi termal") | 201 → status done (~30 dtk), 12 kata kunci ID + 12 EN, spesifik dan relevan (mis. "termometri intraseluler", "nanothermometer fluoresen", "transien termal mitokondria" / "intracellular thermometry", "fluorescent nanothermometer", "mitochondrial heat generation") |
| `POST /projects/3/papers` (OpenAlex W2329323614, DOI 10.1038/ncomms10874, Nature Communications OA) | 201 — "Temperature mapping of operating nanoscale devices by scanning probe thermometry" |
| `POST /projects/3/papers/4/full-text` | 201 → status ready (~10 dtk), **33.610 karakter**, source `provider` (PDF Nature langsung 839 KB, 12 halaman) |
| `POST /projects/3/papers/4/analyses` `{full_text: true}` | 201 → status done (~40 dtk), **input_scope `full_text`**, quality `passed`, relevansi **12** — rendah tapi jujur: paper ini termometri perangkat nanoelektronik, bukan intraseluler, jadi judge relevansi yang ketat menilainya jauh dari topik proyek |
| Halaman UI | project show 200, search `?q=termometri` 200, saved paper show 200 |

Catatan selama smoke (3 run sebelum sukses — semuanya masalah lingkungan, bukan bug kode):

1. **Run 1 (gagal total):** ekstraksi `PROJECT_ID` via `tinker | tail -1` menghasilkan string kosong → semua URL `/projects//…` → 404. Diperbaiki: PID ditulis ke file dari dalam tinker + guard abort bila kosong.
2. **Run 2 (gagal di setup):** `ResearchProject::firstOrCreate(['user_id' => …])` gagal `SQLSTATE[1364] Field 'user_id' doesn't have a default value` — `user_id` TIDAK ada di `$fillable` model (di-set lewat relasi di controller). Diperbaiki: buat proyek via `$user->researchProjects()->firstOrCreate(…)`.
3. **Run 3 (gagal di keyword POST):** 419 CSRF — token XSRF berubah setelah login (session regenerate). Diperbaiki: ekstrak ulang XSRF dari cookie jar setelah login (token lama → 419, token fresh → 201, dibuktikan langsung).
4. **Run 4 (full text gagal):** PDF provider = link transit `idp.nature.com` → timeout 60 detik, 0 byte; analisis lalu 422 dengan benar (tidak ada full text). Temuan ini yang melahirkan fitur fallback Unpaywall + User-Agent browser di service.
5. **Run 5 (full text gagal lagi):** link provider sudah berubah menjadi PDF Nature langsung (OpenAlex memperbarui `best_oa_location`), TAPI download-nya tetap timeout 60 detik — padahal panggilan persis yang sama via tinker sesudahnya berhasil 200 dalam 4,9 detik (839.290 byte). Disimpulkan gangguan transien proxy egress / nature.com saat itu; bukti: direct egress mati total di VM ini (curl `--noproxy` → HTTP 000 untuk nature DAN OpenAlex), semua HTTP keluar harus lewat proxy env — dan Guzzle Laravel terbukti memakai proxy itu (tinker: OpenAlex 200, nature 200). Run 6 (10 menit kemudian) membuktikan jalur yang sama lolos: full text ready dalam ~10 detik.

Setelah smoke: user + proyek + paper smoke dihapus via tinker (users=0, projects=0, papers=0, saved=0, analyses=0, keywords=0, fulltexts=0 di DB dev). Server `artisan serve` dan queue worker dihentikan. `php artisan up` dijalankan.

## Environment

Tidak ada VM restart selama pengerjaan Fase 7. Restart terakhir (ke-8) terjadi ~00:11 UTC 3 Des (07:11 WIB) — sesaat SEBELUM Fase 7 dimulai; toolchain sudah dipulihkan saat sesi Fase 7 berjalan (PHP 8.3.6, MySQL aktif, Redis PONG, relay Milionseek health `{"status":"ok"}`). `poppler-utils` (`pdftotext` 24.02.0) sudah terinstal dan kini masuk daftar apt di `recover-toolchain.sh` untuk restart berikutnya.

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (07:55 WIB, akhir Fase 7):

- RAM total 7.7 GiB; used 6.8 GiB; free 310 MiB; available 930 MiB.
- Swap total 1.0 GiB; used ~303–351 MiB.
- Filesystem `/`: 7.5 GiB total, 394 MiB used, 6.9 GiB available (6%).
- Load average: 1.11, 0.75, 0.60.
- Uptime 44 menit (restart ke-8).
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` dan queue worker juga telah dihentikan.

## Status akhir

Fase 7 selesai dan terverifikasi. **Keyword Researcher + full-text analysis legal bekerja end-to-end dengan LLM dan PDF asli:** generate 12+12 kata kunci spesifik per proyek (LLM asli via relay Milionseek), prefill pencarian dari kata kunci, fetch full text OA legal (33.610 karakter dari PDF Nature Communications nyata) dengan fallback Unpaywall yang teruji, analisis full text dengan scope jujur + quality passed + bukti terverifikasi — aplikasi UP, migrasi berjalan (13/13), tes lulus (166/166), Vite build OK, smoke live terbukti. BERHENTI di sini — Fase 8 (Mendeley) dan Fase 9 (bot WA/Telegram) adalah fase terpisah dan TIDAK dimulai tanpa persetujuan user.
