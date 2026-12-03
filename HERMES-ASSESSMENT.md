# AI Research Assistant — Assessment Hermes (2 Des 2026, ~18:00 WIB)

Audit selesai, seluruhnya read-only. Tidak ada file yang dibuat, diubah, atau dihapus; `apt-get update` pun tidak dijalankan.

---

# 1. Verdict: bisa, tapi bertahap dan tidak semua bagian bisa saya selesaikan sendiri

**Bisa.** Spec ini koheren dan stack-nya standar — tidak ada yang mustahil dikerjakan di VM ini setelah toolchain dipasang. Tapi jujur soal ukurannya:

**Scope: besar.** Bukan satu sesi, bukan satu-dua hari. Rinciannya:

| Dimensi | Jumlah |
|---|---|
| Modul website | 12 modul |
| Agent | 8 agent + 1 orchestrator |
| Adapter sumber akademik | 6 provider |
| Kanal antarmuka | 3 (web, WhatsApp, Telegram) |
| Tabel inti + pendukung | ~18 tabel |
| Lapisan pengujian | unit, feature, integration, OAuth, queue, validasi metadata, akurasi pencarian, evaluasi kualitas AI |

Perkiraan realistis: **~9 fase, 6–10 blok kerja**, setara **3–5 minggu** pengerjaan serius. MVP (pencarian + validasi metadata) bisa jalan di fase awal; fitur penuh butuh waktu.

**Yang penting dipahami:** tiga bagian **tidak sepenuhnya di tangan saya**, karena bergantung pada persetujuan pihak ketiga:
- **WhatsApp** — butuh Meta Business verification, nomor telepon, dan HTTPS publik. Bisa berminggu-minggu dan bisa ditolak.
- **Mendeley** — butuh registrasi app untuk client ID/secret dari Zulfikar.
- **ScienceDirect / Springer / IEEE** — butuh kunci institusional. Tanpa itu, adapter tetap saya buat tapi statusnya "akses terbatas" sesuai spec.

Saya tidak akan mengklaim fitur itu "selesai" kalau kredensialnya belum ada. Spec sudah melarang itu, dan saya setuju.

---

# 2. Audit environment VM (hasil perintah nyata)

**Host:** Ubuntu 24.04.5 LTS (noble), kernel 7.0.0-44-generic, x86_64, **4 vCPU**, running sebagai root dengan sudo passwordless, systemd aktif sebagai PID 1.

## Matriks toolchain

| Komponen | Status | Versi / Bukti |
|---|---|---|
| PHP | **TIDAK ADA** | `php: command not found`; tidak ada `/etc/php*`, `/usr/share/php` |
| Composer | **TIDAK ADA** | `composer: command not found` |
| Laravel installer | **TIDAK ADA** | `laravel: command not found` |
| Node.js | **TERSEDIA** | v24.22.1 (`/usr/bin/node`) |
| npm | **TERSEDIA** | 10.9.4 |
| pnpm | **TERSEDIA** | 12.15.0 |
| yarn | TIDAK ADA | — |
| MySQL | **TIDAK ADA** | tidak ada client/server, tidak ada listener `:3306` |
| Redis | **TIDAK ADA** | tidak ada `redis-server`/`redis-cli`, tidak ada listener `:6379` |
| Nginx | TIDAK ADA | — |
| Supervisor | TIDAK ADA | — |
| cron / crontab | TIDAK ADA | hanya `systemctl` |
| Docker / Podman | TIDAK ADA | — |
| Git | TERSEDIA | 2.43.0 |
| curl / unzip / gcc / make | TERSEDIA | 8.5.0 / 6.00 / 13.3.0 / 4.3 |
| sqlite3 / jq / gh / python3 | TERSEDIA | — |

Catatan metodologis: **Laravel bukan binary sistem.** Yang menentukan kelayakan adalah PHP + Composer. Karena PHP belum terpasang, `php -m` tidak bisa dijalankan — jadi saya memverifikasi **ketersediaan paket** langsung dari indeks repo Ubuntu, bukan mengarang daftar ekstensi.

## Bisa diinstal? Ya — semua dari repo resmi Ubuntu

Daftar apt kosong (`0` file Packages), jadi `apt-get update` wajib dijalankan lebih dulu. Mirror `archive.ubuntu.com` dan `security.ubuntu.com` merespons **HTTP 200**. Versi yang tersedia (terverifikasi dari `Packages.gz`, belum diinstal):

| Paket | Versi |
|---|---|
| php8.3-cli, php8.3-common, php8.3-fpm | 8.3.6-0maysync1 |
| php8.3-{mysql, mbstring, xml, curl, zip, gd, intl, bcmath, opcache, sqlite3} | 8.3.6 |
| php8.3-redis | 5.3.7+4.3.0 |
| composer | 2.7.1-2 |
| mysql-server | 8.0.36-2ubuntu3 |
| redis-server | 7.0.15-1 |
| nginx | 1.24.0-2ubuntu7 |
| supervisor | 4.2.5-1 |

**PHP 8.3.6 → Laravel 12 valid** (butuh ≥ 8.2). Ini jalur yang saya rekomendasikan, bukan Laravel versi lama.

## Konektivitas keluar (diuji langsung)

| Target | Hasil |
|---|---|
| packagist.org / repo.packagist.org | **200** |
| registry.npmjs.org | **200** |
| github.com | **200** |
| api.crossref.org | **200** |
| **api.openalex.org** | **429 Too Many Requests** |
| **api.semanticscholar.org** | **429 Too Many Requests** |
| api.mendeley.com/oauth/token | 404 (endpoint hidup, normal untuk request kosong) |
| api.telegram.org | 302 (terjangkau) |

**429 di OpenAlex dan Semantic Scholar adalah temuan penting, bukan detail.** IP ini kemungkinan dipakai bersama, jadi tanpa parameter `mailto` (polite pool) atau API key, Journal Finder akan langsung kena rate limit. Crossref aman. Ini harus ditangani di desain adapter sejak fase pencarian, bukan ditemukan saat demo.

## Resource — ini batasan nyata

```
RAM   : 7.934 MB total | 6.809 used | ~1.124 MB available
Swap  : 1 GB (380 MB terpakai)
Disk  : 7,5 GB (79 MB terpakai, 7,5 GB bebas)
/tmp  : tmpfs 512 MB
```

**RAM adalah risiko utama.** Sisa ~1,1 GB harus menampung MySQL 8 (~350–450 MB), Redis (~30 MB), PHP-FPM, queue worker (~80 MB), plus puncak build Vite (~600 MB–1 GB). Secara teknis cukup, tapi **tidak lega**. Rencana penanganannya: MySQL di-tune (`innodb_buffer_pool_size=128M`, `performance_schema=OFF`), aset di-build sekali lalu di-cache, pakai pnpm. Saya akan ukur ulang saat instalasi dan laporkan kalau ternyata tidak muat.

Disk 7,5 GB cukup untuk `vendor` + `node_modules` (~700 MB), tapi tidak untuk menyimpan banyak PDF — sejalan dengan spec yang melarang menyimpan salinan dokumen tak berizin.

## Status repository

`/home/hatch/workspace/ai-research-assistant/` berisi **hanya `SPEC.md`** (6.554 byte, 140 baris). **Bukan git repository**, belum ada kode, belum ada `composer.json`. Workspace writable. Sesuai instruksi, saya tidak menginisialisasi apa pun.

---

# 3. Analisis dan rancangan

## 3.1 Analisis kebutuhan

**Aktor:** mahasiswa (primary), admin (opsional), sistem (agent pipeline), channel gateway (WA/TG).

**Kebutuhan fungsional** — dipetakan langsung ke spec:

| ID | Kebutuhan |
|---|---|
| F-01 | Auth + landing |
| F-02 | Proyek riset (CRUD, dashboard) |
| F-03 | Pencarian topik/judul/keyword |
| F-04 | Filter tahun, penulis, DOI, tipe, sumber |
| F-05 | Daftar hasil + detail artikel |
| F-06 | Validasi metadata (DOI resolve, cek silang) |
| F-07 | Analisis literatur, perbandingan, gap kandidat |
| F-08 | Workspace simpan jurnal per proyek |
| F-09 | Ekspor RIS + BibTeX |
| F-10 | Integrasi Mendeley (opsional) |
| F-11 | Status & unduh PDF legal |
| F-12 | Chatbot WA + Telegram, backend sama |

**Kebutuhan non-fungsional yang mengikat secara arsitektural:**

- **Traceability** — setiap klaim analisis harus menunjuk `paper_id` + lokator (halaman/seksi/kutipan). Ini memaksa tabel bukti terpisah, bukan sekadar JSON.
- **Scope teks eksplisit** — sistem harus tahu apakah analisis berbasis *metadata*, *abstrak*, atau *full text*, dan tidak boleh mengklaim lebih. Ini jadi kolom `input_scope` di analisis.
- **Anti-halusinasi** — paper hanya masuk DB setelah lolos validasi; tidak ada fallback "generate judul".
- **Rate limit & lisensi** — per-provider throttle + backoff, bukan satu limiter global.
- **Keamanan** — 9 butir wajib, termasuk enkripsi token OAuth dan proteksi webhook.
- **Idempotensi** — pencarian dan webhook harus aman di-retry (queue mewajibkan ini).

**Out of scope (diusulkan eksplisit agar tidak jadi scope creep):** billing/paket langganan, multi-tenant organisasi, scraping Google Scholar, OCR PDF, dan penyimpanan full text berhak cipta.

## 3.2 Arsitektur sistem

**Pilihan: modular monolith Laravel 12** — bukan microservice. Alasannya: satu tim, satu deployable, satu skema DB; microservice hanya menambah beban operasional tanpa manfaat pada skala ini.

```
            ┌──────────┐  ┌──────────┐  ┌──────────┐
            │  Web SPA │  │ Telegram │  │ WhatsApp │
            │ Vue/Inert│  │ webhook  │  │ webhook  │
            └────┬─────┘  └────┬─────┘  └────┬─────┘
                 └─────────────┼─────────────┘
                        ┌──────▼───────┐
                        │ Laravel HTTP │  Sanctum, RBAC, rate limit,
                        │   (REST API) │  CSRF, audit log
                        └──────┬───────┘
                        ┌──────▼────────────┐
                        │  Orchestrator     │  OrchestratorContract
                        │  (Muse adapter /  │  ├─ MuseOrchestrator
                        │   local pipeline) │  └─ LocalPipelineOrchestrator
                        └──────┬────────────┘
              ┌────────────────┼────────────────┐
        ┌─────▼─────┐   ┌──────▼──────┐  ┌──────▼──────┐
        │  8 Agents │   │ 6 Source    │  │ LLM Provider│
        │  (jobs)   │   │ Adapters    │  │ Adapter     │
        └─────┬─────┘   └──────┬──────┘  └──────┬──────┘
              └────────────────┼────────────────┘
                    ┌──────────▼──────────┐
                    │ Redis: queue, cache,│
                    │ throttle            │
                    └──────────┬──────────┘
                    ┌──────────▼──────────┐
                    │ MySQL 8 (OLTP)      │
                    │ object storage (PDF)│
                    └─────────────────────┘
```

**Prinsip kunci:**

1. **Semua integrasi di balik interface** — `AcademicSourceContract`, `LlmProviderContract`, `OrchestratorContract`. Diterapkan ke semua provider supaya bisa di-fake saat testing dan ditukar tanpa menyentuh domain.
2. **Pipeline asinkron, bukan request sinkron.** Satu klik pencarian = satu rantai job: `GenerateKeywords → SearchSources → NormalizeAndDedupe → ValidateMetadata → ScoreRelevance → RunAnalysis → CheckQuality → GenerateCitation`. Setiap job punya status, retry, timeout, idempotency key. Alasannya konkret: 6 provider × latensi 1–2 s + panggilan LLM akan menembus timeout HTTP.
3. **Frontend: Vue 3 + Inertia** — filter multi-kriteria, kartu hasil, tabel perbandingan, dan polling status agent butuh state klien yang reaktif; Livewire memaksa round-trip server tiap interaksi dan terasa lambat untuk halaman perbandingan. **Trade-off jujur:** Livewire lebih cepat dibangun untuk CRUD sederhana. Kalau prioritas Zulfikar adalah kecepatan MVP di atas UX, Livewire masuk akal. Rekomendasi saya tetap Vue 3.
4. **Dedup dua tahap**: exact `doi` match, lalu `normalized_title` (lowercase, hapus diakritik, buang tanda baca, collapse spasi) dengan fuzzy threshold. Tanpa ini, satu paper dari 3 provider akan muncul 3 kali.

## 3.3 ERD

Tabel wajib spec ditandai `*`. Sisanya pendukung yang benar-benar dipakai.

```
users ──1:N── research_projects *──1:N── search_queries *
  │                  │                          │
  │                  │                    search_query_results (rank, score)
  │                  │                          │
  │                  └──1:N── saved_papers * ───┼──N:1── papers *
  │                                     │       │
  │                             mendeley_sync_logs * ◄── mendeley_connections *
  │
  └──1:N── audit_logs, channel_accounts, export_histories *

papers * ──1:N── paper_authors *
       ├──1:N── paper_sources *  (satu paper, banyak provider)
       ├──1:N── paper_analyses *  ──1:N── analysis_citations
       └──N:M── research_comparisons *  (via comparison_papers)

agent_runs  (log orkestrasi)   webhook_events (idempotensi WA/TG)
```

| Tabel | Kolom kunci | Catatan |
|---|---|---|
| `users` * | id, name, email, password, role, timestamps | role untuk RBAC |
| `research_projects` * | id, user_id, title, topic, description, status | |
| `search_queries` * | id, project_id, user_id, raw_query, keywords_json, filters_json, language, status | menyimpan input apa adanya untuk audit |
| `search_query_results` | search_query_id, paper_id, rank, relevance_score, provider_hit | hasil per-query, bisa di-rerun |
| `papers` * | id, **doi (unique, nullable)**, title, **normalized_title (index)**, abstract, year, publication_type, publisher, journal, open_access_status, **pdf_availability** (available/unavailable/restricted), canonical_url, metadata_confidence, verified_at | inti anti-duplikasi & anti-halusinasi |
| `paper_authors` * | paper_id, position, given_name, family_name, orcid, affiliation | unique(paper_id, position) |
| `paper_sources` * | paper_id, provider, external_id, source_url, pdf_url, license, is_oa, raw_json, fetched_at | unique(paper_id, provider, external_id) |
| `saved_papers` * | project_id, paper_id, user_id, note, tags_json, reading_status | unique(project_id, paper_id) |
| `paper_analyses` * | paper_id, analysis_type, agent_name, model, prompt_version, **input_scope** (metadata/abstract/fulltext), output_json, confidence, status, tokens | `input_scope` wajib |
| `analysis_citations` | analysis_id, paper_id, locator, quote, claim | bukti traceable |
| `research_comparisons` * | project_id, user_id, dimensions_json, result_json, status | |
| `export_histories` * | project_id, user_id, format (ris/bibtex), paper_count, file_path, status | |
| `mendeley_connections` * | user_id, **access_token_encrypted**, **refresh_token_encrypted**, expires_at, scopes, status | enkripsi, unique(user_id) |
| `mendeley_sync_logs` * | connection_id, saved_paper_id, action, status, response_json, error | |
| `agent_runs` | project_id, agent_name, provider, model, status, input_json, output_json, latency_ms, error | observability pipeline |
| `audit_logs` | user_id, action, subject_type, subject_id, ip, meta_json | |
| `channel_accounts` | user_id, channel (telegram/whatsapp), external_id | unique(channel, external_id) |
| `webhook_events` | channel, **external_event_id (unique)**, payload, processed_at | idempotensi webhook |

Indeks wajib: `papers.doi`, `papers.normalized_title`, `papers.year`, `paper_authors.family_name`, `search_query_results(search_query_id, rank)`, `saved_papers(project_id)`.

## 3.4 Struktur folder

```
ai-research-assistant/
├── app/
│   ├── Http/
│   │   ├── Controllers/{Api,Web}/
│   │   ├── Requests/          # validasi
│   │   ├── Middleware/        # rate limit, webhook auth
│   │   └── Resources/
│   ├── Models/
│   ├── Policies/              # RBAC
│   ├── Jobs/
│   │   ├── Search/RunSearchPipeline.php
│   │   ├── Agents/{GenerateKeywords,FindJournals,ValidateMetadata,
│   │   │           ScoreRelevance,AnalyzeLiterature,FindGaps,
│   │   │           BuildCitation,CheckQuality}.php
│   │   └── Mendeley/SyncPaper.php
│   ├── Services/
│   │   ├── Sources/{Contracts,OpenAlex,Crossref,SemanticScholar,
│   │   │            ScienceDirect,Springer,Ieee}/
│   │   ├── Agents/            # 8 agent + QualityChecker
│   │   ├── Orchestration/{Contracts,MuseOrchestrator,LocalPipelineOrchestrator}/
│   │   ├── Llm/{Contracts,Providers}/
│   │   ├── Deduplication/
│   │   ├── Citations/{RisWriter,BibtexWriter}/
│   │   ├── Mendeley/{OAuthClient,SyncService}/
│   │   └── Chat/{Telegram,WhatsApp}/
│   └── Support/               # DOI normalizer, title normalizer, rate limiter
├── database/{migrations,seeders,factories}/
├── resources/js/{Pages,Components,Layouts}/   # Vue 3 + Inertia
├── routes/{web.php,api.php,channels.php}
├── tests/{Unit,Feature,Integration,Contract}/
├── docs/{REQUIREMENTS,ARCHITECTURE,ERD,API,UI-FLOW}/
└── .env.example
```

Controller tipis; logika di Service; integrasi eksternal di balik interface supaya bisa di-fake.

## 3.5 Roadmap implementasi

| Fase | Isi | Acceptance | Estimasi |
|---|---|---|---|
| **0** | Pasang PHP 8.3 + Composer + MySQL + Redis + Nginx + Supervisor; scaffold Laravel 12; `.env`; koneksi DB & queue | `php artisan about` hijau; job dummy jalan lewat Redis; `composer test` lulus | 0.5–1 hari |
| **1** | Auth (Sanctum/Breeze), RBAC, layout sidebar, dashboard kosong | Login/logout/register; user tak bisa akses data user lain | 1–2 hari |
| **2** | Proyek riset: CRUD, halaman detail, otorisasi | User hanya melihat proyeknya sendiri | 1 hari |
| **3** | **MVP pencarian**: adapter OpenAlex + Crossref + Semantic Scholar, dedup DOI/title, filter, daftar hasil, halaman detail | Query nyata mengembalikan paper valid & terdedup; filter bekerja; 429 tertangani dengan backoff | 3–5 hari |
| **4** | Metadata Validator: resolve DOI, cek silang judul/penulis/tahun, `metadata_confidence`, status verifikasi di UI | Paper bertanda verified/unverified/mismatch, tidak ada data karangan | 2–3 hari |
| **5** | Workspace + simpan paper + ekspor RIS/BibTeX | File RIS & BibTeX valid, bisa diimpor ke Zotero/Mendeley | 1–2 hari |
| **6** | Orkestrasi + analisis: 8 agent, `input_scope`, traceability, comparison, gap kandidat, quality checker | Setiap klaim punya rujukan paper + lokator; tidak ada klaim tanpa bukti | 4–6 hari |
| **7** | Status PDF + unduh legal + object storage | Tiga status PDF akurat; tidak ada unduhan ilegal | 1–2 hari |
| **8** | Mendeley OAuth (opsional): connect, refresh, push metadata, disconnect, fallback | Token terenkripsi, refresh berfungsi, fallback RIS aktif | 2–3 hari |
| **9** | Chatbot Telegram → WhatsApp; webhook idempotent, tautan ke workspace | Pesan TG nyata menghasilkan ringkasan + link | 2–3 hari (TG), +eksternal (WA) |
| **10** | Testing menyeluruh, keamanan, dokumentasi, persiapan deploy | Target coverage, audit keamanan terpenuhi | 3–4 hari |

Total **~21–32 hari kerja efektif**. Jangan lompat fase. Hermes hanya lanjut setelah fase sebelumnya bisa dijalankan dan diuji.

## 3.6 Risiko

| # | Risiko | Dampak | Mitigasi |
|---|---|---|---|
| R1 | **RAM ~1,1 GB tersisa** | MySQL/Redis/build bisa OOM | Tune MySQL, build aset sekali, ukur ulang saat instalasi; kalau gagal, eskalasi ke Zulfikar |
| R2 | **OpenAlex & Semantic Scholar 429 dari IP ini** | Journal Finder pincang | `mailto` polite pool + API key + backoff; degradasi anggun ke Crossref |
| R3 | **WhatsApp butuh Meta verification** | Fitur WA tertunda/mungkin ditolak | Bangun adapter + webhook dulu, aktifkan setelah approval; Telegram jadi jalur utama |
| R4 | ScienceDirect/Springer/IEEE tanpa kunci | Adapter tak bisa diverifikasi | Implementasi kontrak + status "access restricted"; jangan klaim berfungsi |
| R5 | **Halusinasi LLM pada metadata/sitasi** | Melanggar prinsip inti | Paper hanya dari API resmi; LLM tidak boleh membuat metadata; validator + quality checker sebagai gate |
| R6 | Rate limit & ToS provider | Layanan mati/blokir | Throttle per-provider, cache, User-Agent sopan, tanpa scraping |
| R7 | Prompt injection dari isi paper/abstrak | Output menyimpang | Pisahkan instruksi vs konten, batasi tool akses, validasi output skema |
| R8 | Token OAuth Mendeley bocor | Akun user disalahgunakan | Enkripsi at-rest, tidak pernah di log, refresh rotation, disconnect |
| R9 | Webhook dipalsukan | Data injection | Secret token + signature verification + idempotency `webhook_events` |
| R10 | Queue worker mati tanpa disadari | Job menumpuk, UI macet | Supervisor + health check + `failed_jobs` monitoring |
| R11 | Tanpa cron | Scheduler Laravel mati | Pasang cron atau jalankan `schedule:work` via Supervisor |
| R12 | Scope creep | Proyek tak pernah selesai | Roadmap bergerbang; fitur di luar daftar ditolak sampai fase 10 |
| R13 | Tidak ada Docker | Environment tidak reproducible | Dokumentasi setup + `docs/SETUP.md`; Docker opsional nanti |
| R14 | Legalitas PDF | Risiko hukum | Hanya tautan ke sumber resmi, tanpa mirror |

## 3.7 Dependensi eksternal

| Dependensi | Untuk | Status | Dari siapa |
|---|---|---|---|
| PHP 8.3 + ekstensi, Composer, MySQL 8, Redis 7, Nginx, Supervisor, cron | Fondasi | Tersedia di repo, **belum terpasang** | Hermes (butuh izin install) |
| `mailto` / API key OpenAlex | Hindari 429 | **Belum ada** | Zulfikar (gratis, cukup email) |
| API key Semantic Scholar | Rate limit lebih tinggi | **Belum ada** | Zulfikar (opsional) |
| `mailto` Crossref | Polite pool | Belum ada | Zulfikar |
| Kunci ScienceDirect / Springer / IEEE | Akses resmi | **Belum ada, kemungkinan tidak tersedia** | Institusi Zulfikar |
| API key LLM provider | 8 agent analisis | **Belum ada** | Zulfikar (ada biaya) |
| Muse API | Orchestrator utama | **Tidak tersedia/terdokumentasi** | — (pakai adapter + fallback) |
| Mendeley client ID + secret | OAuth | **Belum ada** | Zulfikar (registrasi app) |
| Telegram bot token | Chatbot | Belum ada | Zulfikar via BotFather (5 menit) |
| WhatsApp Cloud API + nomor + verifikasi bisnis | Chatbot | **Belum ada, proses lama** | Zulfikar + Meta |
| Domain + HTTPS publik | Webhook | **Belum ada** | Zulfikar (atau tunnel sementara) |
| Object storage | PDF | Belum ada | Bisa lokal dulu, S3-compatible nanti |

---

# Yang Hermes butuhkan sebelum mulai

**Persetujuan atas hal-hal ini:**

1. **Izin instal paket sistem** (`apt-get update` + PHP 8.3, Composer, MySQL, Redis, Nginx, Supervisor, cron). Ini mengubah VM, jadi tidak dilakukan tanpa izin. Estimasi unduhan ~400–700 MB.
2. **Konfirmasi pilihan frontend**: Vue 3 + Inertia (rekomendasi Hermes) atau Livewire (lebih cepat dibangun).
3. **Keputusan scope**: MVP dulu (fase 0–5: auth, proyek, pencarian, validasi metadata, ekspor) lalu berhenti untuk review — atau langsung sampai analisis AI (fase 6)?
4. **Klarifikasi**: apakah produk ini single-user atau multi-user publik? Ini menentukan apakah perlu RBAC penuh + kuota dari awal.
5. **Kredensial yang bisa disiapkan sekarang**: email untuk `mailto` OpenAlex/Crossref, Telegram bot token, dan API key LLM. Tanpa tiga ini, fase 3 dan 6 akan berhenti di tengah.

Hermes belum mengubah file apa pun dan tidak akan mulai coding sampai Zulfikar memberi lampu hijau. Kalau setuju, langkah pertama adalah fase 0 (instalasi + scaffold) dengan laporan hasil verifikasi nyata sebelum lanjut ke fase 1.
