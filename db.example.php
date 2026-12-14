<?php
// Salin file ini menjadi storage/config/db.php lalu sesuaikan.
// Nilai default sudah cocok dengan MySQL XAMPP (root tanpa password di localhost).
return [
    // true = setiap hasil parsing yang tuntas disimpan ke MySQL.
    'enabled' => true,

    // Database MySQL/MariaDB. Pada XAMPP, host 127.0.0.1 dan port 3306 adalah default.
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'smooth_upload',
    'username' => 'root',
    'password' => '',

    // utf8mb4 aman untuk emoji dan teks unicode.
    'charset' => 'utf8mb4',

    // Semua tabel aplikasi memakai awalan ini: su_loads, su_data_<worksheet>.
    'table_prefix' => 'su_',

    // true = buat database otomatis jika belum ada (perlu izin CREATE).
    'create_database' => true,

    // Detik sebelum koneksi MySQL dianggap gagal. Upload tetap berjalan tanpa DB.
    'timeout' => 3,

    // Detik batas menunggu jawaban query, supaya query yang macet tidak menggantung upload.
    'read_timeout' => 15,

    // Kolom maksimum per tabel data (sisanya diabaikan).
    'column_limit' => 200,

    // 'text'  = semua kolom data LONGTEXT (nilai asli apa adanya, paling aman).
    // 'auto'  = pilih tipe kolom dari isi seluruh file: BIGINT, DECIMAL(20,4), DATETIME,
    //           atau tetap LONGTEXT bila isinya campuran/ambigu (mis. "14.000" dan "14.5").
    'column_types' => 'text',

    // true = kolom lama yang sudah tidak ada di header file ikut dihapus saat sinkronisasi,
    // supaya struktur tabel selalu mengikuti file yang terakhir diunggah.
    'drop_stale_columns' => true,

    // Detik cache status MySQL untuk dashboard (0 = selalu cek ulang tiap permintaan).
    'status_cache' => 10,

    // Token rahasia untuk endpoint POST api.php?action=db-sync (dan db-status).
    // Biarkan kosong bila aplikasi hanya dipakai di localhost; isi bila diakses lewat jaringan.
    // Contoh: 'sync_token' => 'ganti-dengan-kata-rahasia-panjang',
    'sync_token' => '',
];
