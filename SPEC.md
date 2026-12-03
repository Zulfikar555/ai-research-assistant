# AI Research Assistant — SPEC (dari user, 2 Des 2026)

Bertindaklah sebagai Senior Software Architect, Full-Stack Developer, AI Engineer, UI/UX Designer, dan Database Engineer.

Saya ingin membangun sebuah produk bernama AI Research Assistant: platform asisten riset akademik berbasis multi-agent AI untuk membantu mahasiswa mencari, memvalidasi, mengelompokkan, dan menganalisis jurnal ilmiah.

## TUJUAN PRODUK
Menyederhanakan proses studi literatur mahasiswa dari pencarian jurnal sampai pengelolaan referensi. Sistem harus dapat diakses melalui website, WhatsApp, dan Telegram dengan satu backend dan satu sistem agent.

## PRINSIP
- Hasil harus bersumber dari publikasi nyata dan dapat diverifikasi.
- Jangan pernah mengarang judul, DOI, penulis, tahun, abstrak, atau hasil penelitian.
- Bedakan metadata, abstrak, dan full text.
- PDF hanya boleh diunduh atau diunggah jika tersedia secara legal dan pengguna memiliki hak akses.
- Mendeley bersifat opsional.
- Jangan membuat fitur atau integrasi palsu yang sebenarnya belum berfungsi.

## MODUL WEBSITE
1. Landing page dan autentikasi pengguna.
2. Dashboard proyek penelitian.
3. Form pencarian jurnal berdasarkan topik, judul, dan kata kunci.
4. Filter tahun, penulis, DOI, jenis publikasi, dan sumber.
5. Daftar hasil pencarian jurnal.
6. Detail artikel: judul, penulis, abstrak, tahun, DOI, penerbit, sumber asli, dan ketersediaan PDF.
7. AI literature analysis.
8. Literature comparison.
9. Research gap candidate analysis.
10. Workspace untuk menyimpan jurnal per proyek.
11. Ekspor RIS dan BibTeX.
12. Pengaturan integrasi Mendeley.

## MULTI-AGENT ARCHITECTURE
Gunakan Muse sebagai main orchestrator jika tersedia melalui API yang terdokumentasi. Jika belum tersedia, buat interface adapter agar provider dapat diganti.

Agent yang direncanakan:
- Keyword Researcher: membuat variasi kata kunci Indonesia dan Inggris.
- Journal Finder: mencari publikasi dari sumber akademik.
- Metadata Validator: memverifikasi DOI, judul, penulis, tahun, dan penerbit.
- Relevance Analyst: menilai relevansi berdasarkan topik.
- Literature Analyst: menganalisis metode, sampel, hasil, dan keterbatasan berdasarkan teks yang tersedia.
- Research Gap Analyst: mengidentifikasi kandidat research gap berdasarkan perbandingan sumber, bukan mengarang gap.
- Citation Agent: menghasilkan RIS dan BibTeX.
- Quality Checker: memeriksa sumber, konsistensi metadata, dan dukungan bukti.

Setiap hasil analisis harus dapat ditelusuri ke sumbernya. Jika full text tidak tersedia, jangan mengklaim sudah menganalisis keseluruhan artikel.

## SUMBER AKADEMIK
Rancang adapter terpisah untuk:
- OpenAlex API
- Crossref API
- Semantic Scholar API
- ScienceDirect API jika akses resmi tersedia
- Springer Nature API jika akses resmi tersedia
- IEEE Xplore API jika akses resmi tersedia

Gunakan API resmi, patuhi rate limits dan ketentuan lisensi. Buat sistem deduplikasi menggunakan DOI dan normalized title. Jangan mengandalkan scraping Google Scholar.

## DOWNLOAD PDF
- Tampilkan status PDF tersedia, tidak tersedia, atau akses terbatas.
- Download hanya dari sumber yang legal.
- Jangan menganggap semua metadata mempunyai PDF.
- Jangan menyimpan salinan dokumen yang tidak diizinkan.

## MENDELEY OAUTH
Buat integrasi Mendeley opsional menggunakan OAuth 2.0 Authorization Code.
- Hubungkan akun melalui halaman pengaturan.
- Simpan token secara terenkripsi di backend.
- Implementasikan refresh token.
- Simpan metadata artikel ke library Mendeley jika API dan izin mengizinkan.
- Upload PDF secara opsional jika tersedia dan diizinkan.
- Sediakan disconnect.
- Jangan meminta password Mendeley pengguna.
- Buat fallback ekspor RIS/BibTeX apabila API tidak tersedia atau akses ditolak.
- Redirect URI (dikoreksi 3 Des 2026 — instruksi localhost awal salah): `https://agent.meta.ai/api/hatch/oauth/callback` — callback vault Muse; kredensial Mendeley (client ID/secret + token OAuth) disimpan di vault sebagai custom.mendeley, BUKAN di .env; Fase 8 memakai token via surrogate/relay (pola yang sama dengan relay LLM), tanpa secret di kode.

## CHATBOT
Sediakan integrasi WhatsApp dan Telegram.
Semua interface menggunakan backend dan orchestrator yang sama.
Pengguna bisa mengirim topik, mencari jurnal, meminta filter, meminta analisis, dan menerima ringkasan hasil.
Untuk hasil panjang, berikan tautan menuju workspace website.
Jangan mengirim PDF secara otomatis tanpa permintaan pengguna.

## ARSITEKTUR TEKNOLOGI
- Backend: Laravel.
- Frontend: Vue 3 atau Livewire, pilih satu dan jelaskan alasannya.
- Database: MySQL.
- Queue: Redis dan Laravel Queue.
- AI orchestration: Muse adapter dan provider adapter.
- File storage: object storage untuk file yang boleh disimpan.
- API: REST API.
- Authentication: Laravel Sanctum atau pendekatan yang sesuai.
- Webhook: WhatsApp dan Telegram.

## RANCANGAN DATABASE
Buat ERD dan migration untuk:
users, research_projects, search_queries, papers, paper_authors, paper_sources, saved_papers, paper_analyses, research_comparisons, export_histories, mendeley_connections, mendeley_sync_logs, dan tabel pendukung lain yang benar-benar diperlukan.

## UI/UX
Buat desain modern, profesional, bersih, dan mudah digunakan mahasiswa.
Gunakan sidebar dashboard, search bar utama, filter yang jelas, kartu hasil jurnal, status verifikasi metadata, status PDF, serta tombol Download PDF dan Simpan ke Mendeley.
Buat responsive untuk desktop dan mobile.
Jangan membuat tombol dekoratif yang tidak memiliki fungsi.

## KEAMANAN
- Validasi input.
- Rate limiting.
- CSRF protection.
- OAuth state validation.
- Enkripsi token.
- Role-based authorization jika dibutuhkan.
- Audit log.
- Proteksi webhook.
- Perlindungan data pribadi pengguna.

## PENGUJIAN
Buat unit test, feature test, integration test untuk API, test OAuth, test queue, dan test validasi metadata.
Tambahkan pengujian akurasi hasil pencarian dan evaluasi kualitas analisis AI.

## CARA PENGERJAAN
1. Audit environment dan repository yang sudah tersedia.
2. Jangan menghapus atau menimpa file yang ada tanpa alasan.
3. Buat dokumen requirement dan arsitektur.
4. Buat ERD, API specification, dan struktur folder.
5. Buat desain UI/UX dan user flow.
6. Implementasikan MVP pencarian jurnal dan metadata validation terlebih dahulu.
7. Lanjutkan ke multi-agent analysis.
8. Implementasikan PDF, RIS/BibTeX, dan Mendeley.
9. Integrasikan WhatsApp dan Telegram.
10. Lakukan pengujian, dokumentasi, dan deployment preparation.

PENTING: Jangan mencoba membangun semua fitur sekaligus. Kerjakan secara bertahap, setiap tahap harus bisa dijalankan dan diuji sebelum lanjut ke tahap berikutnya.

Mulai dengan melakukan audit repository, kemudian berikan:
- Analisis kebutuhan.
- Arsitektur sistem.
- ERD.
- Struktur folder.
- Roadmap implementasi.
- Daftar risiko dan dependensi eksternal.

Setelah itu tunggu persetujuan saya sebelum melakukan perubahan besar pada repository.
