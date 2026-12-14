<?php
// Cek koneksi MySQL dan siapkan tabel. Jalankan dari root proyek:
//   php setup-db.php
// Pada XAMPP Windows: C:\xampp\php\php.exe setup-db.php
declare(strict_types=1);
require __DIR__ . '/public/db_sync.php';

$stderr = defined('STDERR') ? STDERR : fopen('php://stderr', 'w');
$cfg = dbConfig();
echo 'Konfigurasi : ' . (is_file(__DIR__ . '/storage/config/db.php') ? 'storage/config/db.php' : 'default (db.example.php)') . PHP_EOL;
echo 'Target      : ' . $cfg['username'] . '@' . $cfg['host'] . ':' . $cfg['port'] . '/' . $cfg['database'] . PHP_EOL;
echo 'Charset     : ' . $cfg['charset'] . ' · prefix tabel: ' . $cfg['table_prefix'] . PHP_EOL;

if (!$cfg['enabled']) {
    fwrite($stderr, 'Sinkronisasi MySQL dimatikan (enabled = false).' . PHP_EOL);
    exit(1);
}
if (!extension_loaded('mysqli')) {
    fwrite($stderr, 'Ekstensi mysqli belum aktif. Aktifkan di php.ini XAMPP (extension=mysqli) lalu coba lagi.' . PHP_EOL);
    exit(1);
}

$db = null;
try {
    // 1) Connect to the server only, so a missing database can still be created below.
    $db = dbConnect($cfg);
    echo 'Koneksi     : OK (' . $db->server_info . ')' . PHP_EOL;
    // 2) Create the database when allowed and it does not exist yet.
    if ($cfg['create_database']) {
        dbQuery($db, 'CREATE DATABASE IF NOT EXISTS ' . dbQuote($cfg['database'])
            . ' CHARACTER SET ' . $cfg['charset'] . ' COLLATE ' . dbCollation($cfg['charset']));
    }
    // 3) Select it, then create/verify the tables.
    if (!$db->select_db($cfg['database'])) {
        fwrite($stderr, 'Gagal: database `' . $cfg['database'] . '` tidak dapat dipilih. Set create_database = true atau buat database tersebut di phpMyAdmin.' . PHP_EOL);
        exit(1);
    }
    echo 'Database    : `' . $cfg['database'] . '` dipilih' . PHP_EOL;
    dbEnsureBase($db, $cfg);
    $loads = dbLoadsTable($cfg);
    $count = (int)(dbFetchAll(dbQuery($db, 'SELECT COUNT(*) AS c FROM ' . dbQuote($loads)))[0]['c'] ?? 0);
    echo 'Status      : OK, tabel ' . $loads . ' siap (' . $count . ' upload tercatat).' . PHP_EOL;
    echo 'Tabel data  : dibuat otomatis saat upload pertama (su_data_<worksheet>).' . PHP_EOL;
    $db->close();
    exit(0);
} catch (Throwable $e) {
    fwrite($stderr, 'Gagal: ' . dbSafeError($e) . PHP_EOL);
    fwrite($stderr, 'Petunjuk: ' . dbStatusHint($e, $db) . PHP_EOL);
    exit(1);
}
