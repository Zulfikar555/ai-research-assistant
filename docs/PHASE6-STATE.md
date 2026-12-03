# PHASE 6 STATE — AI Research Assistant

Tanggal: 2026-12-03 (WIB, UTC+07)
Status: SELESAI — dibangun + diverifikasi Muse. Fase AI pertama di luar MVP.

## Ringkasan

Fase 6 (analisis literatur AI — Literature Analyst + Relevance Analyst + Quality Checker + orkestrasi, modul F-07 SPEC/HERMES-ASSESSMENT) telah diselesaikan. Paper yang tersimpan di sebuah proyek kini dapat dianalisis oleh LLM secara async via Laravel Queue: LLM mengekstrak metode, sampel, hasil, dan keterbatasan dari teks yang TERSEDIA SAJA (abstrak atau metadata), setiap klaim wajib punya bukti berupa kutipan verbatim + lokator yang disimpan di tabel terpisah, skor relevansi 0–100 terhadap topik proyek, lalu Quality Checker menyaring klaim tanpa bukti SEBELUM analisis ditampilkan. Dua atau lebih paper yang sudah dianalisis dapat dibandingkan (tabel perbandingan metode/sampel/hasil/keterbatasan/relevansi) dan dari perbandingan itu dihasilkan kandidat research gap yang ditandai jelas sebagai KANDIDAT, bukan fakta. Kolom `input_scope` eksplisit (metadata/abstract/full_text) dan UI menampilkan scope itu — tidak pernah diklaim analisis full text bila hanya abstrak/metadata. LLM tidak boleh membuat/mengarang metadata, judul, DOI, atau sitasi.

Catatan serah terima: Fase 6 dikerjakan SELURUHNYA oleh Muse (builder subagent) atas delegasi user 23:03 WIB 2 Des ("lu aja yg buatlah" / "lanjutin project Hermes") dan persetujuan "gas" 06:33 WIB 3 Des — Hermes TIDAK dipanggil. TIDAK ada Keyword Researcher, Journal Finder (sudah Fase 3), Metadata Validator (sudah Fase 4), Citation Agent (sudah Fase 5), Mendeley, atau bot WA/Telegram — itu di luar scope Fase 6.

## Keputusan desain

- **LLM adapter = interface `LlmClient` + `OpenAiCompatibleLlmClient`** di `app/Services/AiAnalysis/` (provider bisa diganti). Default provider: relay lokal Milionseek di `http://127.0.0.1:20129/v1` (model `deepseek-v4.1-flash-free`) — URL + model + timeout dari env (`LLM_BASE_URL`, `LLM_MODEL`, `LLM_TIMEOUT`), BUKAN hardcode rahasia; relay yang menangani auth (surrogate per request), jadi TIDAK ada API key di kode dan client TIDAK PERNAH mengirim header Authorization. HTTP 429 → `LlmRateLimitedException` (Retry-After diparse dari header, dibatasi 300 detik); 5xx/koneksi gagal → 1 retry terbatas lalu `LlmUnavailableException` ("LLM tidak tersedia, coba lagi nanti."); 4xx lain / jawaban kosong → `LlmUnavailableException`. Parser JSON tahan pagar ```json dan teks di luar objek.
- **Input scope:** `abstract` bila paper tersimpan punya abstrak, `metadata` bila tidak; `full_text` TIDAK PERNAH dipakai di Fase 6 (tidak ada sumber full text legal). Teks sumber untuk LLM = judul + penulis + tahun + jurnal/publisher + DOI + abstrak (penuh, untuk pencocokan bukti), dipotong ke `max_input_chars` 8000.
- **Traceability bukti:** setiap poin metode/sampel/hasil/keterbatasan disimpan sebagai baris `paper_analysis_evidences` (claim, quote verbatim, locator, source_field) — bukan sekadar JSON. QualityChecker hanya mempertahankan bukti yang cocok dengan teks sumber: substring ternormalisasi (lowercase, non-alfanumerik → spasi, whitespace diringkas) ATAU ≥90% token kutipan dalam urutan yang sama (fallback ordered-subsequence); bukti <10 karakter ternormalisasi ditolak; bukti <3 token tidak boleh memakai fallback. Bukti kosong → dibuang ("tanpa bukti"); bukti tidak cocok → dibuang ("bukti tidak ditemukan pada sumber"). DOI asing di ringkasan diganti "[DOI dihapus — tidak sesuai sumber]" + flagged. Skor relevansi harus numerik dan dijepit 0–100 (penjepitan = flagged); hilang → null + flagged. Status kualitas: `failed` bila ringkasan kosong DAN semua seksi kosong setelah penyaringan; `flagged` bila ada yang dibuang/disesuaikan; selain itu `passed`. Gap perbandingan hanya dipertahankan bila basisnya cocok dengan ≥1 paper yang dibandingkan (id paper atau judul ternormalisasi); gap yang lolos mendapat `basis_paper_ids`.
- **Orkestrasi:** `LiteratureAnalysisService::analyze()` — prompt sistem JSON-only (jangan mengarang fakta/DOI/sitasi, bukti harus kutipan verbatim), maks. 3 poin per seksi, array kosong bila tidak disebutkan; parse → quality-check → transaksi DB (gagal kualitas → analysis `failed` "Analisis tidak menghasilkan klaim yang dapat diverifikasi dari sumber."; selain itu `done` + bukti dihapus lalu dibuat ulang dari klaim yang lolos; locator via `QualityChecker::locatorFor` — "abstrak (karakter N)" bila kutipan ditemukan verbatim di abstrak). `ResearchComparisonService::build()` — butuh ≥2 paper dengan analisis selesai; tabel perbandingan DETERMINISTIK dari analisis yang ada (baris Metode/Sampel/Hasil/Keterbatasan/Relevansi × paper, sel = klaim digabung atau "—"); LLM hanya untuk ringkasan + kandidat gap (maks. 5); ringkasan kosong → comparison `failed`.
- **Job:** `AnalyzeSavedPaper` dan `BuildResearchComparison` (queue `ai-analysis`, tries 2, timeout 300). Rate limit → bila masih ada percobaan, status kembali `queued` + `release(min(retryAfter,300))`, bila habis → `failed` "Batas laju LLM tercapai, coba lagi nanti."; LLM tidak tersedia → `failed` dengan pesan ramah. Catatan driver sync: `release()` hanya menandai, TIDAK menjalankan ulang job — test rate-limit menegaskan analysis tetap `queued` lalu sukses pada dispatch manual kedua.
- **Otorisasi:** proyek dicek lewat `$request->user()->researchProjects()->findOrFail()` (proyek orang lain 404); paper harus milik proyek itu; perbandingan memvalidasi `saved_paper_ids` 2–8, masing-masing ada di proyek DAN punya analisis selesai (bila tidak → redirect dengan errors). Throttle 10/menit pada POST analisis dan POST perbandingan.
- **UI:** `AnalysisPanel.vue` (tombol "Mulai Analisis", polling status tiap 3 detik sampai done/failed, badge kualitas + skor relevansi, tautan ke halaman hasil, tombol analisis ulang); halaman `Projects/Analyses/Show` (badge scope + catatan "HANYA berdasarkan abstrak — bukan full text" / "Berdasarkan metadata saja", ringkasan, alasan relevansi, seksi dari bukti yang dikelompokkan dengan klaim + blockquote kutipan + lokator + source_field, catatan kosong "Tidak disebutkan pada abstrak/metadata — dikosongkan, bukan dikarang", catatan kualitas); halaman `Projects/Comparisons/Index` (form checkbox paper yang sudah dianalisis, 2–8, riwayat perbandingan) dan `Projects/Comparisons/Show` (polling status, tabel aspek × paper, gap sebagai kartu "KANDIDAT" dengan judul paper basis, catatan kualitas). Tombol "Perbandingan literatur" di header SavedPapers/Index; panel analisis di SavedPapers/Show.

## File diubah atau ditambahkan

- `config/ai.php` (BARU) — llm.base_url/model/timeout/max_tokens/temperature/attempts, analysis.max_input_chars/max_claims_per_section, comparison min/max_papers/max_gaps.
- `app/Services/AiAnalysis/LlmClient.php` (BARU) — interface `chat(array $messages, array $options = []): string`.
- `app/Services/AiAnalysis/OpenAiCompatibleLlmClient.php` (BARU) — POST `{base_url}/chat/completions` via Laravel Http, tanpa header Authorization, 429/5xx/4xx seperti di atas, 1 retry terbatas.
- `app/Services/AiAnalysis/Exceptions/LlmUnavailableException.php` (BARU) — `userMessage()`.
- `app/Services/AiAnalysis/Exceptions/LlmRateLimitedException.php` (BARU) — `public readonly int $retryAfter`.
- `app/Services/AiAnalysis/LlmJsonParser.php` (BARU) — `extractObject()` (strip pagar json, ambil `{` pertama … `}` terakhir).
- `app/Services/AiAnalysis/QualityChecker.php` (BARU) — `checkAnalysis()`, `checkComparisonGaps()`, `locatorFor()`, pencocokan bukti ternormalisasi + fallback ordered-subsequence ≥90%.
- `app/Services/AiAnalysis/LiteratureAnalysisService.php` (BARU) — `inputScope()`, `sourceText()`, `analyze()`, prompt JSON-only, transaksi simpan.
- `app/Services/AiAnalysis/ResearchComparisonService.php` (BARU) — `build()`, tabel deterministik, LLM hanya ringkasan + gap.
- `app/Jobs/AnalyzeSavedPaper.php` (BARU) — tries 2, timeout 300, queue ai-analysis, pola rate-limit/unavailable seperti di atas.
- `app/Jobs/BuildResearchComparison.php` (BARU) — pola yang sama untuk perbandingan.
- `app/Models/PaperAnalysis.php` (BARU) — konstanta seksi/status, casts, `savedPaper()`, `evidences()`, `project()`, `sectionClaims()`.
- `app/Models/PaperAnalysisEvidence.php` (BARU) — **`protected $table = 'paper_analysis_evidences'`** (pluralizer Laravel menganggap "evidence" uncountable; tanpa ini default tabelnya singular `paper_analysis_evidence` — bug yang ditemukan saat test).
- `app/Models/ResearchComparison.php` (BARU) — `paperIds()`.
- `app/Models/SavedPaper.php` — `analyses()` (terbaru dulu) + `latestAnalysis()` (latestOfMany).
- `app/Models/ResearchProject.php` — `comparisons()` + `analyses()` (hasManyThrough via SavedPaper).
- `app/Http/Controllers/PaperAnalysisController.php` (BARU) — `store` (analisis berjalan dikembalikan 200 already_running, baru dibuat 201 + dispatch job), `show` (Inertia Analyses/Show), `status` (JSON poll).
- `app/Http/Controllers/ResearchComparisonController.php` (BARU) — `index`, `store` (validasi 2–8 paper + analisis selesai), `show`, `status`.
- `app/Http/Controllers/SavedPaperController.php` — `show()` kini mengirim `latestAnalysis` (id, status, input_scope, quality_status, relevance_score, error_message, updated_at).
- `app/Providers/AppServiceProvider.php` — binding singleton LlmClient → OpenAiCompatibleLlmClient, QualityChecker, LiteratureAnalysisService, ResearchComparisonService.
- `routes/web.php` — `POST /projects/{project}/papers/{savedPaper}/analyses` (throttle 10,1), `GET …/analyses/{analysis}`, `GET …/analyses/{analysis}/status`; `GET /projects/{project}/comparisons`, `POST` sama (throttle 10,1), `GET …/comparisons/{comparison}`, `GET …/status`. Semua auth + ownership.
- `database/migrations/2026_12_03_000004_create_paper_analyses_table.php` (BARU) — saved_paper_id FK cascade, input_scope enum metadata/abstract/full_text, status queued/running/done/failed, summary, methods/sample/results/limitations JSON, relevance_score, relevance_reason, quality_status pending/passed/flagged/failed, quality_notes JSON, error_message.
- `database/migrations/2026_12_03_000005_create_paper_analysis_evidences_table.php` (BARU) — paper_analysis_id FK cascade, section enum methods/sample/results/limitations, claim, locator varchar 100, quote, source_field varchar 50.
- `database/migrations/2026_12_03_000006_create_research_comparisons_table.php` (BARU) — project_id FK cascade, saved_paper_ids JSON, status, summary, comparison_table JSON, gap_candidates JSON, quality_status, quality_notes, error_message.
- `database/migrations/2026_12_03_000007_widen_papers_title_key.php` (BARU) — **perbaikan bug Fase 4**: `papers.title_key` 64 karakter terlalu pendek; judul nyata yang dinormalisasi bisa 74+ karakter dan save paper gagal `SQLSTATE[22001] Data too long for column 'title_key'` (ditemukan saat smoke: "Temperature mapping of operating nanoscale devices by scanning probe thermometry"). Dilebarkan ke VARCHAR(500) via pernyataan raw MySQL (hanya bila driver mysql; SQLite tidak menegakkan batas).
- `database/factories/PaperAnalysisFactory.php`, `PaperAnalysisEvidenceFactory.php`, `ResearchComparisonFactory.php` (BARU).
- `.env` + `.env.example` — `LLM_BASE_URL=http://127.0.0.1:20129/v1`, `LLM_MODEL=deepseek-v4.1-flash-free`, `LLM_TIMEOUT=180` (URL relay lokal + nama model, bukan rahasia).
- `resources/js/Components/AnalysisPanel.vue` (BARU) — tombol analisis + polling status + badge.
- `resources/js/Pages/Projects/Analyses/Show.vue` (BARU) — hasil analisis + bukti/kutipan + scope.
- `resources/js/Pages/Projects/Comparisons/Index.vue` (BARU) — form buat perbandingan + riwayat.
- `resources/js/Pages/Projects/Comparisons/Show.vue` (BARU) — tabel perbandingan + kartu gap KANDIDAT.
- `resources/js/Pages/Projects/SavedPapers/Show.vue` — panel analisis (prop latestAnalysis).
- `resources/js/Pages/Projects/SavedPapers/Index.vue` — tombol "Perbandingan literatur".
- `tests/Support/FakeLlmClient.php` (BARU) — antrean jawaban/throwable berskrip, penghitung panggilan, pesan terakhir.
- `tests/Unit/OpenAiCompatibleLlmClientTest.php` (BARU, 8 test) — sukses, tanpa header Authorization, 429 → rate-limited + Retry-After 45, 500-lalu-sukses (retry), 500 dua kali → unavailable, koneksi gagal → unavailable, 401 → unavailable, konten kosong → unavailable.
- `tests/Unit/QualityCheckerTest.php` (BARU, 10 test) — valid lolos, bukti karangan dibuang + flagged, bukti kosong dibuang, DOI asing dihapus, relevansi dijepit, relevansi hilang, tanpa konten terverifikasi → failed, pencocokan bukti toleran kata hilang / tolak word salad / tolak <10 karakter, gap basis, LlmJsonParser (pagar + non-JSON).
- `tests/Feature/PaperAnalysisTest.php` (BARU, 12 test) — store → done + 4 bukti + scope abstract + quality passed + relevansi 85; bukti karangan dibuang → flagged; scope metadata bila tanpa abstrak; LLM unavailable → failed "LLM tidak tersedia, coba lagi nanti."; rate limit → tetap queued lalu dispatch manual kedua → done (2 panggilan); show render + 4 bukti; status JSON; analisis ulang buat baris ke-2; analisis berjalan → 200 already_running; proyek orang lain 404; tamu redirect login.
- `tests/Feature/ResearchComparisonTest.php` (BARU, 8 test) — store → tabel 5 baris + 1 gap dipertahankan / 1 dibuang → flagged; validasi min 2 + paper tanpa analisis → 302 dengan errors; LLM unavailable → failed; <2 analisis → failed "minimal 2 paper"; index + show render; status endpoint; orang lain 404; tamu redirect.
- `tests/Feature/PaperWorkspaceTest.php` — test baru `test_save_paper_with_long_title_succeeds` (regresi title_key 74 karakter, DOI nyata 10.1038/ncomms10874).
- `docs/PHASE6-STATE.md` — laporan fase ini.

Tidak ada token rahasia yang ditambahkan ke source code. Nginx dan PHP-FPM tetap mati.

## Migrasi dan verifikasi backend

- `php artisan migrate --force`: 4 migrasi baru Ran (000004 paper_analyses, 000005 paper_analysis_evidences, 000006 research_comparisons, 000007 widen_papers_title_key); total 11 migrasi Ran.
- `php artisan up` dijalankan dan status maintenance akhir UP (tidak ada file `storage/framework/down`; "Application is already up.").
- Migrasi tes memakai konfigurasi PHPUnit SQLite in-memory; database development tidak di-reset (data smoke test dihapus manual setelah smoke, lihat di bawah).

## Tes dan smoke test

Perintah akhir dari kondisi aplikasi UP:

`COMPOSER_ALLOW_SUPERUSER=1 composer test`

Hasil: **129 tests passed, 578 assertions**, durasi 12.72s. Naik dari 90 test Fase 5 (+39 test Fase 6: 8 unit client + 10 unit quality checker + 12 feature analisis + 8 feature perbandingan + 1 regresi title_key, 0 regresi).

`NODE_OPTIONS='--max-old-space-size=256' npm run build` — sukses 6.68s.

Smoke test live via `php artisan serve --host=127.0.0.1 --port=8000` + worker `queue:work redis --queue=ai-analysis --timeout=300 --sleep=3 --tries=2` (user + proyek smoke dibuat via tinker, login nyata via cookie XSRF). LLM asli via relay Milionseek lokal (deepseek-v4.1-flash-free), tanpa 429 selama smoke.

Jalur metadata (sebelum restart): paper DOI 10.1038/nature12373 via Crossref — Crossref TIDAK memberi abstrak untuk DOI ini (juga tidak di OpenAlex) → analisis scope `metadata`, status done, quality `passed`, relevansi 95, ringkasan berbasis metadata, 0 bukti (tidak ada klaim seksi yang dikarang dari metadata kosong — perilaku jujur yang benar).

Jalur abstrak + perbandingan (setelah restart ke-8, DB kosong, diulang penuh):

| Langkah | Hasil |
|---|---|
| `POST /login` | 302 |
| `POST /projects/1/papers` (OpenAlex W2789268865, DOI 10.1007/s00424-018-2113-4, abstrak 1281 karakter) | 201 — "Intracellular thermometry with fluorescent sensors for thermal biology" |
| `POST /projects/1/papers` (OpenAlex W2329323614, DOI 10.1038/ncomms10874, abstrak 1014 karakter) | 201 — "Temperature mapping of operating nanoscale devices by scanning probe thermometry" (save ini yang tadinya gagal 22001 sebelum fix title_key) |
| `POST /projects/1/papers/1/analyses` | 201 → status done (~90 dtk), scope `abstract`, quality `passed`, relevansi 92 |
| `POST /projects/1/papers/2/analyses` | 201 → status done, scope `abstract`, quality `passed`, relevansi 55, 8 bukti (metode 2, sampel 2, hasil 2, keterbatasan 2 — semua kutipan verbatim + locator "abstrak (karakter N)") |
| Analisis paper A (sebelum restart) | done, scope `abstract`, quality `passed`, relevansi 95, 6 bukti (metode 1, sampel 2, hasil 2, keterbatasan 1) |
| `POST /projects/1/comparisons` (paper 1 + 2) | 302 → comparison 1 → status done (~45 dtk), quality `passed`, tabel 5 baris (Metode/Sampel/Hasil/Keterbatasan/Relevansi), 5 kandidat gap — semuanya dengan `basis_paper_ids` [1, 2] |
| Halaman UI | analysis show A 200, analysis show B 200, comparison show 200, comparisons index 200, saved paper show 200 |

Catatan selama smoke: Semantic Scholar 429 saat mencoba menyimpan (batas laju tanpa API key, aplikasi mengembalikan pesan rate-limit yang benar); OpenAlex 429 sebelum tengah malam UTC, pulih setelah reset 00:00 UTC. Relay Milionseek menjawab "OK" untuk prompt tes dan semua panggilan LLM smoke selesai 26–45 detik per job.

Setelah smoke: user + proyek + paper smoke dihapus via tinker (users=0, projects=0, papers=0, saved_papers=0, export_histories=0, paper_analyses=0, paper_analysis_evidences=0, research_comparisons=0 di DB dev). Server `artisan serve` dan queue worker dihentikan.

## Environment — pemulihan setelah restart ke-8

VM restart ke-8 terjadi ~00:11 UTC 3 Des (07:11 WIB; uptime 0 menit saat dicek) — toolchain (PHP/Composer/MySQL/Redis) dan data MySQL hilang lagi; proses smoke yang sedang berjalan mati bersama /tmp. Script recovery persisten `~/workspace/recover-toolchain.sh` dijalankan via `bash` (bit executable-nya hilang setelah restart — jalankan dengan `bash <script>`, bukan langsung) — replay runtime + instalasi dari ledger, MySQL aktif, Redis PONG, DB ai_research dibuat ulang + migrate 11/11, `composer test` 129 passed di dalam recovery. Total pemulihan ~2 menit. Relay Milionseek dihidupkan ulang via `milionseek-relay-check.sh` (health `{"status":"ok"}`), lalu smoke diulang penuh dari DB kosong dan lolos.

## Resource VM — snapshot sesudah build/test

Diukur dengan `free -m`, `df -h /`, dan `uptime` (07:16 WIB, setelah restart ke-8):

- RAM total 7.7 GiB; used 6.4 GiB; free 256 MiB; available 1390 MiB.
- Swap total 1.0 GiB; used 303 MiB.
- Filesystem `/`: 7.5 GiB total, 369 MiB used, 6.9 GiB available (5%).
- Load average: 0.83, 0.94, 0.49.
- Uptime 6 menit (restart ke-8).
- Proses Nginx/PHP-FPM tidak ditemukan pada snapshot akhir; `artisan serve` dan queue worker juga telah dihentikan.

## Status akhir

Fase 6 selesai dan terverifikasi. **Analisis literatur AI bekerja end-to-end dengan LLM asli:** analisis per paper (scope metadata/abstract jujur, bukti terverifikasi dengan kutipan + lokator), skor relevansi, perbandingan 2 paper dengan tabel deterministik, dan 5 kandidat gap yang semuanya tertaut ke paper basis — aplikasi UP, migrasi berjalan (11/11), tes lulus (129/129), Vite build OK, smoke live terbukti dengan DOI nyata. BERHENTI di sini — Keyword Researcher, Mendeley, bot WA/Telegram, dan fase berikutnya TIDAK dimulai tanpa persetujuan user.
