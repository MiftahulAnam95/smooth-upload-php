<?php
// MySQL sync for parsed rows (local XAMPP defaults).
// Best effort by design: a database problem is reported and logged, but it never fails an upload.
declare(strict_types=1);

const DB_RESERVED_COLUMNS = ['id', 'load_id', 'row_no', 'created_at'];
const DB_CHUNK_BYTES = 512 * 1024;

function dbConfig(): array {
    static $config = null;
    if (is_array($config)) return $config;
    $config = [
        'enabled' => true,
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'smooth_upload',
        'username' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
        'table_prefix' => 'su_',
        'create_database' => true,
        'timeout' => 3,
        'column_limit' => 200,
    ];
    // Optional file: storage/config/db.php (copy from db.example.php). Never commit real credentials.
    $file = dirname(__DIR__) . '/storage/config/db.php';
    if (is_file($file)) {
        try { $custom = include $file; } catch (Throwable) { $custom = null; }
        if (is_array($custom)) {
            foreach (array_keys($config) as $key) {
                if (array_key_exists($key, $custom)) $config[$key] = $custom[$key];
            }
        }
    }
    // Environment variables override the file (useful for servers / CI).
    $env = static function (string $name): ?string {
        $value = getenv($name);
        return is_string($value) && $value !== '' ? $value : null;
    };
    foreach ([
        'host' => 'UPLOAD_DB_HOST',
        'database' => 'UPLOAD_DB_DATABASE',
        'username' => 'UPLOAD_DB_USERNAME',
        'password' => 'UPLOAD_DB_PASSWORD',
        'charset' => 'UPLOAD_DB_CHARSET',
        'table_prefix' => 'UPLOAD_DB_TABLE_PREFIX',
    ] as $key => $name) {
        $value = $env($name);
        if ($value !== null) $config[$key] = $value;
    }
    if (($value = $env('UPLOAD_DB_PORT')) !== null) $config['port'] = (int)$value;
    if (($value = $env('UPLOAD_DB_TIMEOUT')) !== null) $config['timeout'] = (int)$value;
    if (($value = $env('UPLOAD_DB_COLUMN_LIMIT')) !== null) $config['column_limit'] = (int)$value;
    if (($value = $env('UPLOAD_DB_ENABLED')) !== null) $config['enabled'] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
    if (($value = $env('UPLOAD_DB_CREATE_DATABASE')) !== null) $config['create_database'] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
    $config['enabled'] = (bool)$config['enabled'];
    $config['create_database'] = (bool)$config['create_database'];
    $config['host'] = is_string($config['host']) && $config['host'] !== '' ? $config['host'] : '127.0.0.1';
    $config['database'] = is_string($config['database']) && $config['database'] !== '' ? $config['database'] : 'smooth_upload';
    $config['username'] = is_string($config['username']) ? $config['username'] : 'root';
    $config['password'] = is_string($config['password']) ? $config['password'] : '';
    $config['charset'] = is_string($config['charset']) && in_array($config['charset'], ['utf8mb4', 'utf8mb3', 'utf8', 'latin1', 'ascii'], true) ? $config['charset'] : 'utf8mb4';
    $config['table_prefix'] = is_string($config['table_prefix']) && preg_match('/^[A-Za-z0-9_]{0,20}$/D', $config['table_prefix']) === 1 ? $config['table_prefix'] : 'su_';
    $config['port'] = max(1, min(65535, (int)$config['port']));
    $config['timeout'] = max(1, min(30, (int)$config['timeout']));
    $config['column_limit'] = max(1, min(900, (int)$config['column_limit']));
    return $config;
}

function dbLog(string $level, string $event, string $id, string $name, int $size, string $message): void {
    if (function_exists('appendLog')) appendLog($level, $event, $id, $name, $size, $message);
}

function dbQuote(string $identifier): string {
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function dbCollation(string $charset): string {
    return match ($charset) {
        'utf8mb4' => 'utf8mb4_unicode_ci',
        'utf8', 'utf8mb3' => 'utf8_general_ci',
        'latin1' => 'latin1_swedish_ci',
        default => 'ascii_general_ci',
    };
}

// Safe slug for table/column names: lower case ASCII, starts with a letter, no backticks.
function dbIdentifier(string $raw, int $max = 48): string {
    $name = function_exists('mb_strtolower') ? mb_strtolower(trim($raw), 'UTF-8') : strtolower(trim($raw));
    $name = preg_replace('/[^a-z0-9_]+/', '_', $name) ?? '';
    $name = trim($name, '_');
    if ($name === '') $name = 'sheet';
    if (preg_match('/^[0-9]/', $name) === 1) $name = 'c_' . $name;
    if (strlen($name) > $max) $name = substr($name, 0, $max);
    $name = rtrim($name, '_');
    return $name !== '' ? $name : 'sheet';
}

function dbLoadsTable(array $cfg): string { return $cfg['table_prefix'] . 'loads'; }
function dbDataTable(array $cfg, string $sheet): string { return $cfg['table_prefix'] . 'data_' . dbIdentifier($sheet, 40); }

function dbSafeError(Throwable $e): string {
    $message = preg_replace('/\s+/', ' ', trim($e->getMessage())) ?? 'Kesalahan tidak diketahui';
    return substr($message, 0, 240);
}

// Connect with mysqli (bundled and enabled by default in XAMPP).
function dbConnect(array $cfg, bool $withDatabase = false): mysqli {
    if (!extension_loaded('mysqli')) {
        throw new RuntimeException('Ekstensi mysqli belum aktif di php.ini (extension=mysqli).');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = mysqli_init();
    $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, $cfg['timeout']);
    $mysqli->real_connect($cfg['host'], $cfg['username'], $cfg['password'], $withDatabase ? $cfg['database'] : '', $cfg['port']);
    $mysqli->set_charset($cfg['charset']);
    return $mysqli;
}

function dbQuery(mysqli $db, string $sql): mysqli_result|bool {
    return $db->query($sql);
}

function dbFetchAll(mysqli_result $result): array {
    $rows = [];
    while (($row = $result->fetch_assoc()) !== null) $rows[] = $row;
    $result->free();
    return $rows;
}

function dbTableExists(mysqli $db, string $database, string $table): bool {
    $sql = 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . dbSqlValue($db, $database)
        . ' AND TABLE_NAME = ' . dbSqlValue($db, $table) . ' LIMIT 1';
    $result = dbQuery($db, $sql);
    $exists = $result instanceof mysqli_result && $result->num_rows > 0;
    if ($result instanceof mysqli_result) $result->free();
    return $exists;
}

function dbTableColumns(mysqli $db, string $database, string $table): array {
    $sql = 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ' . dbSqlValue($db, $database)
        . ' AND TABLE_NAME = ' . dbSqlValue($db, $table);
    $columns = [];
    foreach (dbFetchAll(dbQuery($db, $sql)) as $row) $columns[strtolower((string)$row['COLUMN_NAME'])] = true;
    return $columns;
}

// Connections without a database name so a first run can create the schema itself.
function dbEnsureBase(mysqli $db, array $cfg): void {
    if ($cfg['create_database']) {
        dbQuery($db, 'CREATE DATABASE IF NOT EXISTS ' . dbQuote($cfg['database'])
            . ' CHARACTER SET ' . $cfg['charset'] . ' COLLATE ' . dbCollation($cfg['charset']));
    }
    if (!$db->select_db($cfg['database'])) {
        throw new RuntimeException('Database ' . $cfg['database'] . ' tidak dapat dipilih.');
    }
    dbQuery($db, 'CREATE TABLE IF NOT EXISTS ' . dbQuote(dbLoadsTable($cfg)) . ' (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `upload_id` CHAR(32) NOT NULL,
        `attempt` CHAR(16) NOT NULL,
        `file_name` VARCHAR(255) NOT NULL,
        `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
        `ext` VARCHAR(16) NOT NULL,
        `status` VARCHAR(16) NOT NULL,
        `total` INT UNSIGNED NOT NULL DEFAULT 0,
        `success` INT UNSIGNED NOT NULL DEFAULT 0,
        `failed` INT UNSIGNED NOT NULL DEFAULT 0,
        `complete` TINYINT(1) NOT NULL DEFAULT 0,
        `reason` VARCHAR(255) NOT NULL DEFAULT \'\',
        `tables` TEXT NULL,
        `created_at` DATETIME NOT NULL,
        `synced_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_upload_attempt` (`upload_id`, `attempt`)
    ) ENGINE=InnoDB DEFAULT CHARSET=' . $cfg['charset'] . ' COLLATE=' . dbCollation($cfg['charset']));
}

function dbEnsureDataTable(mysqli $db, array $cfg, string $table, array $columns): void {
    $existing = dbTableColumns($db, $cfg['database'], $table);
    if (!$existing) {
        $defs = [
            '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
            '`load_id` BIGINT UNSIGNED NOT NULL',
            '`row_no` INT UNSIGNED NOT NULL',
        ];
        foreach ($columns as $column) $defs[] = dbQuote($column) . ' LONGTEXT NULL';
        $defs[] = '`created_at` DATETIME NOT NULL';
        $defs[] = 'PRIMARY KEY (`id`)';
        $defs[] = 'KEY `idx_load` (`load_id`)';
        dbQuery($db, 'CREATE TABLE IF NOT EXISTS ' . dbQuote($table) . ' (' . implode(', ', $defs) . ')'
            . ' ENGINE=InnoDB DEFAULT CHARSET=' . $cfg['charset'] . ' COLLATE=' . dbCollation($cfg['charset']));
        return;
    }
    $missing = array_values(array_diff($columns, array_keys($existing)));
    if ($missing) {
        $adds = array_map(static fn(string $column): string => 'ADD COLUMN ' . dbQuote($column) . ' LONGTEXT NULL', $missing);
        dbQuery($db, 'ALTER TABLE ' . dbQuote($table) . ' ' . implode(', ', $adds));
    }
}

// Map original headers to safe, unique column names (position based).
function dbColumnMap(array $headers, array $cfg): array {
    $used = array_fill_keys(DB_RESERVED_COLUMNS, true);
    $map = [];
    $columns = [];
    foreach (array_values($headers) as $index => $header) {
        if (count($columns) >= $cfg['column_limit']) break;
        $label = trim((string)$header);
        if ($label === '') $label = 'col_' . ($index + 1);
        $name = dbIdentifier($label, 56);
        if (isset($used[$name])) $name = 'c_' . $name;
        $base = $name;
        $suffix = 2;
        while (isset($used[$name])) {
            $name = substr($base, 0, 52) . '_' . $suffix;
            $suffix++;
        }
        $used[$name] = true;
        $map[$index] = $name;
        $columns[] = $name;
    }
    return ['map' => $map, 'columns' => $columns];
}

function dbUtf8(string $value): string {
    if (preg_match('//u', $value) === 1) return $value;
    if (function_exists('mb_convert_encoding')) return mb_convert_encoding($value, 'UTF-8', 'UTF-8');
    return (string)preg_replace('/[\x80-\xFF]/', '?', $value);
}

function dbValue(mixed $value): ?string {
    if ($value === null) return null;
    if (is_bool($value)) return $value ? '1' : '0';
    if (is_int($value) || is_float($value)) return (string)$value;
    if (is_string($value)) return dbUtf8($value);
    $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    return $json === false ? null : $json;
}

// Escaped SQL literal (text protocol); keeps values and charset handling in one place.
function dbSqlValue(mysqli $db, ?string $value): string {
    return $value === null ? 'NULL' : "'" . $db->real_escape_string($value) . "'";
}

// Collect sheet names, headers and row counts from the parse result (or by scanning success.jsonl).
function dbSheets(string $dir, ?array $meta, array $cfg): array {
    $sheets = [];
    if (is_array($meta)) {
        foreach ($meta as $title => $headers) {
            $title = (string)$title;
            if (!is_array($headers) || !$headers) continue;
            $mapping = dbColumnMap($headers, $cfg);
            $sheets[$title] = ['title' => $title, 'table' => dbDataTable($cfg, $title), 'map' => $mapping['map'], 'columns' => $mapping['columns'], 'rows' => 0];
        }
    }
    $file = $dir . '/success.jsonl';
    $handle = is_file($file) ? fopen($file, 'rb') : null;
    if (!$handle) throw new RuntimeException('Detail hasil parsing tidak dapat dibaca untuk sinkronisasi MySQL.');
    try {
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);
            if (!is_array($row)) continue;
            $title = (string)($row['sheet'] ?? 'sheet');
            if (!isset($sheets[$title])) {
                $headers = is_array($row['headers'] ?? null) ? $row['headers'] : [];
                $mapping = dbColumnMap($headers, $cfg);
                $sheets[$title] = ['title' => $title, 'table' => dbDataTable($cfg, $title), 'map' => $mapping['map'], 'columns' => $mapping['columns'], 'rows' => 0];
            }
            $sheets[$title]['rows']++;
        }
    } finally {
        fclose($handle);
    }
    return array_values($sheets);
}

final class DbDataWriter {
    private array $tuples = [];
    private int $bytes = 0;
    public int $rows = 0;
    public function __construct(private mysqli $db, private array $sheet, private int $loadId) {}
    public function push(array $values, int $rowNo): void {
        $cells = [];
        foreach ($this->sheet['columns'] as $index => $column) $cells[] = dbSqlValue($this->db, dbValue($values[$index] ?? null));
        $cells[] = (string)$this->loadId;
        $cells[] = (string)$rowNo;
        $cells[] = "'" . date('Y-m-d H:i:s') . "'";
        $tuple = '(' . implode(',', $cells) . ')';
        $this->tuples[] = $tuple;
        $this->bytes += strlen($tuple);
        if (count($this->tuples) >= 500 || $this->bytes >= DB_CHUNK_BYTES) $this->flush();
    }
    public function flush(): void {
        if (!$this->tuples) return;
        $columns = array_merge($this->sheet['columns'], ['load_id', 'row_no', 'created_at']);
        $sql = 'INSERT INTO ' . dbQuote($this->sheet['table']) . ' (' . implode(',', array_map('dbQuote', $columns)) . ') VALUES '
            . implode(',', $this->tuples);
        dbQuery($this->db, $sql);
        $this->rows += count($this->tuples);
        $this->tuples = [];
        $this->bytes = 0;
    }
}

function dbUpsertLoad(mysqli $db, array $cfg, array $meta, array $tables): int {
    $values = [
        dbSqlValue($db, (string)$meta['upload_id']),
        dbSqlValue($db, (string)$meta['attempt']),
        dbSqlValue($db, substr((string)$meta['file'], 0, 255)),
        (string)(int)$meta['size'],
        dbSqlValue($db, substr((string)$meta['ext'], 0, 16)),
        dbSqlValue($db, substr((string)$meta['status'], 0, 16)),
        (string)(int)$meta['total'],
        (string)(int)$meta['success'],
        (string)(int)$meta['failed'],
        !empty($meta['complete']) ? '1' : '0',
        dbSqlValue($db, substr(dbUtf8((string)($meta['reason'] ?? '')), 0, 255)),
        dbSqlValue($db, json_encode(array_column($tables, 'table'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]'),
    ];
    $sql = 'INSERT INTO ' . dbQuote(dbLoadsTable($cfg))
        . ' (`upload_id`,`attempt`,`file_name`,`file_size`,`ext`,`status`,`total`,`success`,`failed`,`complete`,`reason`,`tables`,`created_at`,`synced_at`)'
        . ' VALUES (' . implode(',', $values) . ',NOW(),NOW())'
        . ' ON DUPLICATE KEY UPDATE `id`=LAST_INSERT_ID(`id`), `file_name`=VALUES(`file_name`), `file_size`=VALUES(`file_size`),'
        . ' `ext`=VALUES(`ext`), `status`=VALUES(`status`), `total`=VALUES(`total`), `success`=VALUES(`success`),'
        . ' `failed`=VALUES(`failed`), `complete`=VALUES(`complete`), `reason`=VALUES(`reason`),'
        . ' `tables`=VALUES(`tables`), `synced_at`=NOW()';
    dbQuery($db, $sql);
    return (int)$db->insert_id;
}

/**
 * Sync one parse attempt to MySQL. Idempotent: rows of the same load_id are replaced.
 * @return array{ok:bool|null, rows:int, tables:array, message:string, load_id?:int, skipped?:bool}
 */
function dbSync(string $dir, array $meta, bool $force = false): array {
    $cfg = dbConfig();
    if (!$cfg['enabled']) {
        return ['ok' => null, 'skipped' => true, 'rows' => 0, 'tables' => [], 'message' => 'Sinkronisasi MySQL dimatikan pada konfigurasi.'];
    }
    if (empty($meta['complete'])) {
        return ['ok' => null, 'skipped' => true, 'rows' => 0, 'tables' => [], 'message' => 'Parsing belum tuntas; sinkronisasi MySQL dilewati.'];
    }
    $id = (string)($meta['upload_id'] ?? '');
    $name = (string)($meta['file'] ?? '');
    $size = (int)($meta['size'] ?? 0);
    // Throttle repeated failures (e.g. MySQL not running) so a retried upload stays fast. A manual sync forces a retry.
    if (!$force && is_file($dir . '/db-fail.json')) {
        $stamp = (int)(json_decode((string)@file_get_contents($dir . '/db-fail.json'), true)['synced_at'] ?? 0);
        if ($stamp > 0 && time() - $stamp < 60) {
            return ['ok' => null, 'skipped' => true, 'rows' => 0, 'tables' => [], 'message' => 'Sinkronisasi MySQL baru dicoba kurang dari 1 menit lalu; dilewati.'];
        }
    }
    $started = microtime(true);
    $db = null;
    try {
        $sheets = dbSheets($dir, $meta['sheets'] ?? null, $cfg);
        $db = dbConnect($cfg);
        dbEnsureBase($db, $cfg);
        foreach ($sheets as $sheet) dbEnsureDataTable($db, $cfg, $sheet['table'], $sheet['columns']);

        $db->begin_transaction();
        $loadId = dbUpsertLoad($db, $cfg, $meta, $sheets);
        $deleted = 0;
        foreach ($sheets as $sheet) {
            dbQuery($db, 'DELETE FROM ' . dbQuote($sheet['table']) . ' WHERE `load_id`=' . (int)$loadId);
            $deleted += $db->affected_rows;
        }

        $writers = [];
        foreach ($sheets as $sheet) $writers[$sheet['title']] = new DbDataWriter($db, $sheet, $loadId);
        $handle = fopen($dir . '/success.jsonl', 'rb');
        if (!$handle) throw new RuntimeException('Detail hasil parsing tidak dapat dibaca.');
        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row)) continue;
                $title = (string)($row['sheet'] ?? 'sheet');
                if (!isset($writers[$title])) continue;
                $writers[$title]->push(is_array($row['values'] ?? null) ? $row['values'] : [], (int)($row['row'] ?? 0));
            }
            if (!feof($handle)) throw new RuntimeException('Detail hasil parsing berhenti sebelum EOF.');
        } finally {
            fclose($handle);
        }
        $inserted = 0;
        foreach ($writers as $writer) {
            $writer->flush();
            $inserted += $writer->rows;
        }
        $db->commit();

        $tables = array_values(array_map(static fn(array $sheet): string => $sheet['table'], $sheets));
        $message = $inserted === 0
            ? 'Tidak ada row sukses untuk disimpan ke MySQL.'
            : sprintf('%s row tersimpan ke MySQL (%d tabel: %s).', number_format($inserted, 0, ',', '.'), count($tables), implode(', ', $tables));
        if ($deleted > 0) $message .= ' Data sebelumnya untuk upload ini diganti.';
        dbLog('INFO', 'DB_SYNC_SUMMARY', $id, $name, $size, 'STATUS=OK | LOAD_ID=' . $loadId . ' | ROWS=' . $inserted . ' | TABLES=' . count($tables) . ' | DELETED=' . $deleted);
        @unlink($dir . '/db-fail.json');
        return ['ok' => true, 'rows' => $inserted, 'tables' => $tables, 'load_id' => $loadId, 'replaced' => $deleted, 'message' => $message, 'duration_ms' => (int)round((microtime(true) - $started) * 1000)];
    } catch (Throwable $e) {
        if ($db instanceof mysqli) {
            try { $db->rollback(); } catch (Throwable) {}
        }
        $message = 'MySQL: ' . dbSafeError($e);
        dbLog('ERROR', 'DB_SYNC_FAILED', $id, $name, $size, $message);
        @file_put_contents($dir . '/db-fail.json', json_encode(['synced_at' => time(), 'message' => $message]));
        return ['ok' => false, 'rows' => 0, 'tables' => [], 'message' => $message, 'duration_ms' => (int)round((microtime(true) - $started) * 1000)];
    } finally {
        if ($db instanceof mysqli) $db->close();
    }
}

// Read-only status for the dashboard. Never exposes the password.
function dbStatus(): array {
    $cfg = dbConfig();
    $status = [
        'enabled' => $cfg['enabled'],
        'ready' => false,
        'connected' => false,
        'host' => $cfg['host'],
        'port' => $cfg['port'],
        'database' => $cfg['database'],
        'username' => $cfg['username'],
        'prefix' => $cfg['table_prefix'],
        'config_file' => is_file(dirname(__DIR__) . '/storage/config/db.php'),
        'loads' => 0,
        'rows' => 0,
        'tables' => 0,
        'message' => '',
        'hint' => '',
    ];
    if (!$cfg['enabled']) {
        $status['message'] = 'Sinkronisasi MySQL dimatikan.';
        $status['hint'] = 'Set enabled = true pada storage/config/db.php, lalu muat ulang halaman.';
        return $status;
    }
    if (!extension_loaded('mysqli')) {
        $status['message'] = 'Ekstensi mysqli belum aktif.';
        $status['hint'] = 'Aktifkan extension=mysqli pada php.ini XAMPP lalu restart Apache.';
        return $status;
    }
    try {
        $db = dbConnect($cfg);
        $status['connected'] = true;
        $loads = dbLoadsTable($cfg);
        if (!dbTableExists($db, $cfg['database'], $loads)) {
            $status['message'] = 'MySQL tersambung, tetapi tabel belum dibuat.';
            $status['hint'] = 'Tabel dibuat otomatis saat upload pertama, atau jalankan: php setup-db.php';
            return $status;
        }
        $row = dbFetchAll(dbQuery($db, 'SELECT COUNT(*) AS loads, COALESCE(SUM(`success`),0) AS rows FROM ' . dbQuote($loads)))[0] ?? [];
        $status['loads'] = (int)($row['loads'] ?? 0);
        $status['rows'] = (int)($row['rows'] ?? 0);
        $tables = dbFetchAll(dbQuery($db, 'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = '
            . dbSqlValue($db, $cfg['database']) . ' AND TABLE_NAME LIKE ' . dbSqlValue($db, $cfg['table_prefix'] . 'data\_%')));
        $status['tables'] = (int)($tables[0]['c'] ?? 0);
        $status['ready'] = true;
        $status['message'] = sprintf('MySQL siap: %s@%s:%d/%s.', $cfg['username'], $cfg['host'], $cfg['port'], $cfg['database']);
        $db->close();
        return $status;
    } catch (Throwable $e) {
        $status['message'] = 'MySQL belum tersambung: ' . dbSafeError($e);
        $status['hint'] = 'Nyalakan MySQL dari XAMPP lalu cek host/port/user/password pada storage/config/db.php.';
        return $status;
    }
}
