# AI Research Assistant — Keputusan MVP (dari Zulfikar, 2 Des 2026 ~18:14 WIB)

Baca bersama SPEC.md. Keputusan ini mengikat dan menggantikan pertanyaan Hermes yang masih gantung.

## 1. Instalasi
Saya izinkan instalasi PHP 8.3, MySQL, Redis, dan Nginx secara bertahap. Sebelum instalasi, cek kapasitas disk, RAM, swap, dan kondisi VM. Buat backup konfigurasi penting. Jangan mengubah firewall, membuka port publik, atau menghapus konfigurasi yang sudah ada tanpa konfirmasi saya.

## 2. Frontend
Gunakan Vue 3 + Inertia.

## 3. Scope
MVP fase 0–5 terlebih dahulu. Fokus pada autentikasi, proyek penelitian, pencarian jurnal, validasi metadata, penyimpanan jurnal, dan ekspor RIS/BibTeX. Jangan implementasikan seluruh agent analisis AI dahulu.

## 4. Pengguna
Single-user untuk eksperimen pribadi. Namun, desain database dan arsitektur tetap memungkinkan pengembangan multi-user di masa depan.

## 5. Kredensial
Untuk sekarang, siapkan konfigurasi environment dan dokumentasi kebutuhan kredensial. Jangan meminta atau menanamkan token rahasia ke dalam source code. Kredensial LLM dan Telegram akan diberikan melalui penyimpanan rahasia yang aman ketika modulnya mulai dikerjakan.

## Catatan tambahan
- Prioritaskan efisiensi RAM karena VM hanya memiliki sekitar 1,1 GB RAM tersedia.
- Gunakan Laravel Queue untuk pekerjaan yang membutuhkan waktu lama.
- Terapkan retry, rate limiting, caching, dan pencatatan error untuk API akademik.
- Jangan mengarang metadata jurnal.
- Jika API terkena 429, lakukan penanganan rate limit dan evaluasi kebutuhan API key, bukan melakukan request berulang tanpa batas.
- Setiap fase harus bisa diuji sebelum melanjutkan ke fase berikutnya.
- Setelah audit dan instalasi selesai, laporkan hasil serta penggunaan resource VM.

## 6. Penggunaan umum — Fase 10 (keputusan user 3 Des 2026 ~12:14 WIB)

Aplikasi ini dipakai untuk UMUM, bukan single-user pribadi. Ini merevisi
keputusan (4) di atas: setiap pengguna mendaftar akun sendiri, menghubungkan
akun Mendeley-nya sendiri di dalam aplikasi (OAuth per pengguna, token
terenkripsi per pengguna di database), dan mendapat fitur download jurnal +
simpan ke Mendeley. Paper yang disimpan tersinkron otomatis ke Mendeley
milik pengguna itu (toggle auto-sync, default aktif). Bot Telegram tetap
owner-only untuk sekarang — pemakaian bot untuk umum butuh redesign terpisah
dan bukan bagian dari Fase 10.

## 7. Fase 10 — Public Mendeley + Journal Download (3 Des 2026)

- OAuth Mendeley di dalam aplikasi: `GET /mendeley/connect` →
  `GET /mendeley/callback`, redirect URI `APP_URL + /mendeley/callback`.
  Butuh app Mendeley KEDUA (client ID/secret baru) karena app pertama
  (client ID 28168) redirect URI-nya callback vault dan tidak boleh diubah.
  Env: `MENDELEY_CLIENT_ID`, `MENDELEY_CLIENT_SECRET` (di EthioDeploy).
- Jalur vault Fase 8 tetap jalan lokal (helper + kredensial vault).
  Pemilihan client per pengguna: OAuth bila koneksinya OAuth, vault bila
  tidak. Token OAuth di-refresh otomatis (proaktif saat kedaluwarsa +
  sekali saat 401); refresh gagal → status unavailable, pengguna
  menghubungkan ulang.
- Download jurnal: hanya PDF open access legal (provider lalu Unpaywall),
  di-stream sebagai attachment dari file temp, tidak pernah disimpan.
  Tombol "Download PDF" di kartu hasil pencarian, halaman detail artikel,
  dan halaman jurnal tersimpan.
- Auto-sync: paper baru yang disimpan langsung di-push ke Mendeley
  pemiliknya bila terhubung + toggle aktif; kegagalan dicatat di log,
  tidak pernah menggagalkan penyimpanan.
- Worker di hosting harus mendengarkan queue `mendeley` juga
  (`bin/start.sh` diperbarui) — sebelumnya queue ini tidak ada di daftar
  worker, jadi job Mendeley tidak akan jalan di deployment.

Mulai dari persiapan environment dan MVP. Jangan langsung membangun semua modul sekaligus.
