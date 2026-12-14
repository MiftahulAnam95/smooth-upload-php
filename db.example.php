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

    // Kolom maksimum per tabel data (sisanya diabaikan). Kolom disimpan sebagai teks/LONGTEXT.
    'column_limit' => 200,
];
