# V7 — Simpan hasil parsing ke MySQL (XAMPP)

Setiap kali parsing XLSX/CSV selesai, row **sukses** disinkronkan ke database MySQL lokal. Default-nya memakai MySQL XAMPP (`127.0.0.1:3306`, user `root` tanpa password, database `smooth_upload`). Sinkronisasi bersifat *best effort*: kalau MySQL mati, upload dan parsing tetap berjalan, statusnya ditampilkan di dashboard dan dicatat di log (`DB_SYNC_FAILED`).

## 1. Persiapan di XAMPP
1. Buka XAMPP Control Panel, **Start** Apache dan **MySQL**.
2. Pastikan ekstensi `mysqli` aktif di `php.ini` (default XAMPP sudah aktif). Jika memakai server bawaan PHP: `php -m | findstr mysqli`.
3. (Opsional) Salin `db.example.php` menjadi `storage/config/db.php` lalu sesuaikan host/port/user/password/database. File ini di-ignore Git agar kredensial tidak ikut ter-commit.
4. Uji koneksi dan siapkan tabel: `php setup-db.php` (XAMPP Windows: `C:\xampp\php\php.exe setup-db.php`). Skrip ini menyambung ke server tanpa database dulu, menjalankan `CREATE DATABASE IF NOT EXISTS` (bila `create_database = true`), baru memilih database dan membuat tabel. Jadi database yang belum ada tetap bisa disiapkan dari sini.

## 2. Skema yang dibuat otomatis
- `su_loads` — satu baris per upload/attempt: upload ID, attempt, nama file, ukuran, status parsing, jumlah row, dan daftar tabel data.
- `su_data_<worksheet>` — satu tabel per worksheet. Header asli XLSX/CSV menjadi nama kolom (di-slug: huruf kecil, spasi/simbol menjadi `_`, duplikat diberi akhiran `_2`, kolom kosong menjadi `col_N`), plus kolom `id`, `load_id`, `row_no`, `created_at`. Semua nilai disimpan sebagai teks (`LONGTEXT`) agar isi asli tidak berubah.

Contoh query verifikasi:
```sql
SELECT * FROM smooth_upload.su_loads ORDER BY id DESC LIMIT 5;
SELECT * FROM smooth_upload.su_data_orders ORDER BY id DESC LIMIT 20; -- sesuai nama worksheet
```
Sinkronisasi idempoten: mengulang upload/sinkron dengan `upload_id` + `attempt` yang sama akan mengganti row lama, bukan menduplikasi.

## 3. Di dashboard
- Badge **MySQL** di atas area upload menampilkan status koneksi, jumlah row, upload, dan tabel.
- Kolom *Keterangan* pada antrean menampilkan hasil sinkronisasi per file (`MySQL: 7.424 row tersimpan ke su_data_orders`).
- Tombol **Sinkron ulang ke MySQL** mengirim ulang hasil parsing file pada sesi halaman (berguna setelah MySQL baru dinyalakan atau koneksi sebelumnya gagal).

## 4. Konfigurasi lewat environment (opsional)
`UPLOAD_DB_ENABLED`, `UPLOAD_DB_HOST`, `UPLOAD_DB_PORT`, `UPLOAD_DB_DATABASE`, `UPLOAD_DB_USERNAME`, `UPLOAD_DB_PASSWORD`, `UPLOAD_DB_CHARSET`, `UPLOAD_DB_TABLE_PREFIX`, `UPLOAD_DB_CREATE_DATABASE`, `UPLOAD_DB_TIMEOUT`, `UPLOAD_DB_READ_TIMEOUT`, `UPLOAD_DB_COLUMN_LIMIT`, `UPLOAD_DB_COLUMN_TYPES`, `UPLOAD_DB_DROP_STALE`, `UPLOAD_DB_STATUS_CACHE`, `UPLOAD_DB_SYNC_TOKEN`. Environment menimpa `storage/config/db.php`.

## 5. Catatan
- Endpoint baru: `GET api.php?action=db-status`, `POST api.php?action=db-sync` (`{id, attempt}`). Endpoint lama tidak berubah.
- Row gagal validasi tidak masuk tabel data; detailnya tetap di `storage/results/.../failed.jsonl` dan tampilan Gagal.
- Batas kolom per tabel data default 200 (`column_limit`); kolom selebihnya diabaikan. Query insert dibatasi ±512 KB per statement agar aman untuk `max_allowed_packet` default.
- Angka dan tanggal disimpan sebagai teks asli dari file agar tidak ada perubahan format. Bila ingin kolom bertipe, set `'column_types' => 'auto'`: tipe dipilih dari **seluruh isi file** (bukan sampel) dan hanya dipakai bila semua nilai bisa dikonversi tanpa berubah arti — `BIGINT`, `DECIMAL(20,4)`, `DATETIME`, sisanya tetap `LONGTEXT`. Notasi angka yang campuran (mis. `14.000` dan `14.5` dalam satu kolom) sengaja dibiarkan teks.
- Bila header file berubah, kolom lama yang tidak ada lagi di file dihapus saat sinkronisasi (`drop_stale_columns`, default `true`) supaya tabel selalu mengikuti struktur file terakhir. Set `false` jika data historis kolom lama masih ingin disimpan.
- Status MySQL di dashboard di-cache `status_cache` detik (default 10) agar polling tidak membuka koneksi baru terus-menerus; dashboard memuat status tiap 20 detik dan saat tab kembali aktif.
- Pengamanan endpoint DB: bila `sync_token` diisi (atau `UPLOAD_DB_SYNC_TOKEN`), `db-sync` dan `db-status` hanya mau melayani permintaan yang membawa token itu (`?token=...` atau header `X-Upload-Token`). Tanpa token, `POST db-sync` tetap menolak form lintas situs (content-type form/plain) dan origin yang bukan host aplikasi. Ini pelindung dasar, bukan pengganti login.
- Sebelum production, tetap wajib menambahkan autentikasi/otorisasi penuh, HTTPS, dan user MySQL khusus aplikasi (jangan `root` tanpa password).

---

# V5 — PhpSpreadsheet setup

**PHP 8.2+ dan Composer diperlukan untuk XLSX.** Paket ini memuat konfigurasi dan installer, bukan folder vendor; download dependency memerlukan koneksi internet saat instalasi. Tidak ada database atau Python.

## Windows / XAMPP
1. Pastikan PHP 8.2+ dan Composer terpasang (https://getcomposer.org/download/).
2. Buka PHP configuration yang benar (`php --ini`); aktifkan ekstensi `gd`, `mbstring`, `zip` dan ekstensi XML jika belum aktif. Jangan gunakan --ignore-platform-reqs.
3. Jalankan `install-windows.bat` dari root proyek. Jika berhasil, folder `vendor` dan `composer.lock` dibuat Composer.
4. Jalankan `start-windows.bat` dan buka http://127.0.0.1:8000. Alternatif: gunakan server lama dengan document root `public/` dan restart setelah mengubah php.ini.

## macOS/Linux atau terminal manual
Jalankan `composer install --no-dev --prefer-dist` dari root proyek, lalu `php check-excel.php`. Atau `sh install.sh`. Jika menggunakan Apache/PHP-FPM, pastikan versi dan ekstensi PHP web server juga cocok. Dashboard menampilkan status runtime web server.

`composer.json` memakai PhpSpreadsheet ^5.12; Composer memilih versi kompatibel dan aman sesuai resolver. Setelah instalasi, simpan composer.lock dan gunakan composer install untuk deployment. Cek dengan `composer check-platform-reqs --no-dev` dan `composer audit`.

Tidak bisa mengunduh dependency di lingkungan pembuatan paket ini. XLSX belum diuji end-to-end. Semua fitur tabel, progress, TXT log, dan CSV dari V4 tetap dipertahankan. Catatan V3/V4 di bawah bersifat historis; gunakan instruksi V5 untuk instalasi.

---

# Smooth File Upload Center
HTML + CSS + JavaScript (XMLHttpRequest) + Bootstrap 5.3.3 + PHP 8.1+; tanpa database. File disimpan, kemudian data XLSX/CSV dibaca dan divalidasi tanpa database.

## Menjalankan di Windows/macOS/Linux
1. Ekstrak ZIP. Pastikan PHP 8.1+ tersedia (`php -v`). Jika menggunakan XAMPP di Windows, jalankan dengan `C:\xampp\php\php.exe` sebagai pengganti `php`.
2. Buka terminal pada folder `smooth-upload-php` (folder yang berisi `public` dan `storage`).
3. Jalankan:

```sh
php -d upload_max_filesize=100M -d post_max_size=110M -d max_execution_time=600 -S 127.0.0.1:8000 -t public
```

4. Buka http://127.0.0.1:8000 di browser. Jangan membuka index.html langsung dari file explorer.
5. Pilih file lalu klik Mulai upload. Log otomatis diperbarui setiap 5 detik dan setelah tiap upload. Download .txt untuk log penuh.

## Struktur
- public/index.html: dashboard Bootstrap
- public/style.css: styling
- public/app.js: antrean, progress transfer, retry dan log viewer
- public/api.php: backend upload, validasi dan log
- storage/uploads/: file tersimpan dengan ID acak dan ekstensi asli; nama asli dicatat pada log. File .lock kecil digunakan untuk mengunci retry.
- storage/logs/upload_log.txt: log dibuat otomatis saat aktivitas pertama.

Antrean mengirim satu file setiap kali sehingga tidak membanjiri server. Progress adalah transfer HTTP, bukan pemrosesan isi file; status Berhasil hanya diberikan sesudah server mengonfirmasi penyimpanan dan pencatatan log. Retry dalam sesi yang sama menggunakan ID stabil untuk mencegah salinan ganda ketika respons terputus. Antrean UI hilang ketika halaman direfresh, namun file dan log server tetap ada. File yang gagal validasi di browser dicatat sebagai CLIENT_REJECTED jika server dapat dihubungi. Gangguan jaringan sebelum request sampai ke server tidak dapat dijamin tercatat di log server. Batas 100 MiB (ditampilkan 100 MB) per file. Ekstensi diizinkan di app.js, index.html dan api.php; sinkronkan jika diubah. File kosong diizinkan.

## Sebelum production
Server bawaan PHP hanya untuk pengembangan lokal. Jangan mengekspos API tanpa autentikasi dan otorisasi (termasuk log/download), CSRF protection, HTTPS, rate limit/quota, validasi tipe/konten dan malware scanning sesuai kebutuhan, permission storage, monitoring disk, retensi/rotasi log, dan konfigurasi web server yang tepat. Validasi saat ini hanya ekstensi/ukuran/status upload, bukan jaminan file aman. Document root wajib public/, bukan folder proyek. Bootstrap CSS diambil dari CDN; koneksi internet diperlukan untuk tampilan Bootstrap, atau host CSS secara lokal. Log merupakan catatan operasional, bukan audit trail immutable. Penggunaan banyak pengguna memerlukan pemisahan akses dan identitas pengguna.

## V3 — PHP-only parsing
- PHP 8.1+; untuk XLSX install Composer dan jalankan `composer require phpoffice/phpspreadsheet` dari root proyek. Composer memilih versi yang kompatibel dengan PHP dan ekstensi yang aktif. Gunakan PHP yang masih didukung dan perbarui dependency secara berkala. Vendor tidak disertakan. CSV tidak membutuhkan Composer.
- Jalankan server seperti di atas, dengan tambahan `-d memory_limit=512M` sebelum `-S`. Batas 500.000 posisi cell workbook dan 128 MiB ZIP terdekompresi untuk XLSX; batas 250.000 row data per sheet dan 1.024 kolom. Ini batas awal, bukan jaminan terhadap memory exhaustion atau timeout. Untuk file lebar/besar, gunakan streaming atau worker terpisah.
- Baris pertama adalah header. CSV menggunakan UTF-8, BOM opsional; delimiter koma, titik koma atau tab dipilih dari jumlah kolom pada record pertama. Nomor row CSV adalah record logis. `fgetcsv` toleran terhadap sebagian sintaks quoting rusak; validasi tidak menjamin seluruh CSV sesuai RFC. XLSX membaca semua worksheet termasuk hidden, tanpa evaluasi rumus. Row kosong antara header dan data terakhir dicatat gagal, tetapi trailing blank di luar data tidak dihitung.
- Validasi struktural: header tidak kosong/duplikat, row kosong, jumlah kolom, error cell Excel/UTF-8 CSV. Cell Excel kosong sebagian boleh. Business rule dan mandatory field belum ditentukan. XLS lama dan format lain hanya disimpan (SKIPPED).
- Setiap row masuk log TXT dengan ID upload, attempt, sheet, row, status dan alasan. Isi data tidak dicatat. Ringkasan JSON disimpan di storage/uploads; retry ID sama tidak mengulang parsing yang selesai. Parsing tidak tuntas diberi COMPLETE=NO dan dapat diulang dengan attempt baru.
- Progress bar adalah transfer HTTP; dashboard menampilkan jumlah row setelah parsing selesai. Log viewer menampilkan 200 baris terakhir; download TXT berisi semuanya. PHP built-in server single-worker bisa menunda refresh log selama parsing. Untuk production gunakan worker/background queue yang sesuai dengan arsitektur server, serta pengamanan yang disebutkan sebelumnya.
- Uji lokal: CSV 7.500 row via HTTP; XLSX membutuhkan Composer dan ekstensi PHP yang belum tersedia di lingkungan pengujian ini. Jangan anggap XLSX sudah diuji end-to-end.

## V4 — Semua data hasil parsing dan live progress
- Dashboard menampilkan tab Berhasil (default) dan Gagal. Semua record hasil parsing dalam sesi halaman ini tersedia, lengkap dengan nama file, worksheet, row, status, kolom asli, dan alasan gagal. Filter file default Semua file. Data dari worksheet/format header berbeda dikelompokkan dalam tabel masing-masing. Tidak ada pagination manual: aplikasi mengambil 250 row per request dan menambahkan semuanya bertahap ke tabel scrollable. Untuk ribuan kolom/row yang sangat besar, DOM dapat berat; gunakan virtual scrolling jika dibutuhkan. Refresh halaman menghapus daftar sesi UI, bukan file/log/JSONL pada server; belum ada riwayat upload lintas sesi.
- Detail disimpan di storage/results/<upload-id>/<attempt-id>/success.jsonl dan failed.jsonl, summary.json. Tidak ada database. Semua nilai sel mentah yang dibaca parser ditampilkan sebagai teks, bukan HTML; formula XLSX tidak dihitung ulang. Hasil berisi data asli sehingga wajib dilindungi dengan autentikasi dan otorisasi sebelum production.
- Transfer menggunakan XHR upload progress. PHP mengirim event NDJSON setelah file tersimpan, saat menghitung row, setiap 50 row diproses, dan saat selesai. CSS mengatur transisi progress bar; saat total belum diketahui, bar pembacaan bersifat indeterminate. Progress parsing berlaku untuk file aktif; counter row di bagian atas mencakup antrean. Tabel dimuat setelah hasil file tersedia. Server/proxy dapat membuffer NDJSON, sehingga konfigurasi buffering/compression perlu disesuaikan untuk progress real-time. Tidak ada background queue atau checkpoint.
- Jalankan `composer require phpoffice/phpspreadsheet` dari root proyek untuk dukungan XLSX (vendor tidak disertakan). CSV langsung bisa diproses. Batas validasi V3 tetap berlaku. XLS bukan XLSX dan masih hanya disimpan.
- Pengujian V4: syntax PHP dan JS valid, upload CSV 7.500 row melalui HTTP berhasil, 153 event progress dikirim (termasuk pembacaan, total dan final), API mengembalikan 7.497 row sukses dan 3 gagal tanpa row duplikat. Browser lokal tidak dapat dibuka karena pembatasan lingkungan pengujian; XLSX end-to-end dan load test production belum dilakukan.
