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
        'read_timeout' => 15,
        'column_limit' => 200,
        // 'text' = every data column LONGTEXT (default). 'auto' = pick
        // TEXT / DECIMAL / BIGINT / DOUBLE / DATETIME from header + sample values.
        'column_types' => 'text',
        // Seconds the dashboard caches a dbStatus() probe (avoids a connection per poll).
        'status_cache' => 10,
        // Drop data columns that disappeared from the sheet headers (structure follows the file).
        'drop_stale_columns' => true,
        // Shared secret for POST db-sync. Empty = only same-origin requests are accepted.
        'sync_token' => '',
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
    if (($value = $env('UPLOAD_DB_READ_TIMEOUT')) !== null) $config['read_timeout'] = (int)$value;
    if (($value = $env('UPLOAD_DB_COLUMN_TYPES')) !== null) $config['column_types'] = (string)$value;
    if (($value = $env('UPLOAD_DB_STATUS_CACHE')) !== null) $config['status_cache'] = (int)$value;
    if (($value = $env('UPLOAD_DB_DROP_STALE')) !== null) $config['drop_stale_columns'] = !in_array(strtolower($value), ['0', 'false', 'off', 'no'], true);
    if (($value = $env('UPLOAD_DB_SYNC_TOKEN')) !== null) $config['sync_token'] = $value;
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
    $config['read_timeout'] = max(1, min(300, (int)$config['read_timeout']));
    $config['column_limit'] = max(1, min(900, (int)$config['column_limit']));
    $config['column_types'] = in_array($config['column_types'], ['text', 'auto'], true) ? $config['column_types'] : 'text';
    $config['status_cache'] = max(0, min(120, (int)$config['status_cache']));
    $config['drop_stale_columns'] = (bool)$config['drop_stale_columns'];
    $config['sync_token'] = is_string($config['sync_token']) ? $config['sync_token'] : '';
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

/**
 * Guard for the two DB endpoints. When sync_token is set, the caller must present it
 * (?token= or X-Upload-Token). Without a token, a browser POST is accepted only when it
 * is same-origin and not a simple cross-site form post.
 * @return string Empty string when allowed, otherwise the reason to reject with 403.
 */
function dbRequestGuard(bool $write = false): string {
    $cfg = dbConfig();
    if ($cfg['sync_token'] !== '') {
        $sent = $_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? ($_GET['token'] ?? ($_POST['token'] ?? ''));
        if (!is_string($sent) || !hash_equals($cfg['sync_token'], $sent)) {
            return 'Token sinkronisasi tidak valid.';
        }
        return '';
    }
    if (!$write) return '';
    // A cross-site HTML form can only send those three content types (simple requests).
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (preg_match('#^application/(x-www-form-urlencoded|text/plain|multipart/form-data)#', $type) === 1) {
        return 'Permintaan lintas situs ditolak.';
    }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $originHost = (string)parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $hostName = preg_replace('/:\d+$/', '', $host);
        if ($originHost === '' || strcasecmp($originHost, $hostName) !== 0) return 'Asal permintaan tidak dikenal.';
        if ($originPort !== null && !str_contains($host, ':' . $originPort)) return 'Port asal permintaan berbeda.';
    }
    return '';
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
    // A stuck query must not hold the upload request open.
    if (defined('MYSQLI_OPT_READ_TIMEOUT')) $mysqli->options(MYSQLI_OPT_READ_TIMEOUT, $cfg['read_timeout']);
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

/**
 * Tables the sync manages for a given prefix. Used when the file has no successful rows
 * (or was deleted server-side) but old data tables still exist and must be aligned too.
 * @return string[]
 */
function dbExistingDataTables(mysqli $db, array $cfg): array {
    $sql = 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . dbSqlValue($db, $cfg['database'])
        . ' AND TABLE_NAME LIKE ' . dbSqlValue($db, $cfg['table_prefix'] . 'data\_%');
    $tables = [];
    foreach (dbFetchAll(dbQuery($db, $sql)) as $row) {
        // The underscore is escaped for LIKE, so strip it back off to get the real name.
        $name = str_replace('\_', '_', (string)$row['TABLE_NAME']);
        if ($name !== '' && stripos($name, $cfg['table_prefix'] . 'data_') === 0) $tables[] = $name;
    }
    return $tables;
}

// Columns owned by the sync itself; never dropped when the headers change.
function dbReservedColumns(): array {
    return ['id', 'load_id', 'row_no', 'created_at'];
}

/**
 * Create (or align) the data table for one sheet. Columns that are no longer part
 * of the file headers are dropped so a sheet keeps matching its current structure.
 * @return array{added:string[], dropped:string[]}
 */
function dbEnsureDataTable(mysqli $db, array $cfg, string $table, array $columns, array $types = []): array {
    $existing = dbTableColumns($db, $cfg['database'], $table);
    if (!$existing) {
        $defs = [
            '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
            '`load_id` BIGINT UNSIGNED NOT NULL',
            '`row_no` INT UNSIGNED NOT NULL',
        ];
        foreach ($columns as $column) $defs[] = dbQuote($column) . ' ' . dbColumnDefinition($types[$column] ?? 'text');
        $defs[] = '`created_at` DATETIME NOT NULL';
        $defs[] = 'PRIMARY KEY (`id`)';
        $defs[] = 'KEY `idx_load` (`load_id`)';
        dbQuery($db, 'CREATE TABLE IF NOT EXISTS ' . dbQuote($table) . ' (' . implode(', ', $defs) . ')'
            . ' ENGINE=InnoDB DEFAULT CHARSET=' . $cfg['charset'] . ' COLLATE=' . dbCollation($cfg['charset']));
        return ['added' => [], 'dropped' => []];
    }
    $missing = array_values(array_diff($columns, array_keys($existing)));
    if ($missing) {
        $adds = array_map(static fn(string $column): string => 'ADD COLUMN ' . dbQuote($column) . ' ' . dbColumnDefinition($types[$column] ?? 'text'), $missing);
        dbQuery($db, 'ALTER TABLE ' . dbQuote($table) . ' ' . implode(', ', $adds));
    }
    // Header change cleanup: keep the reserved columns plus whatever the file has now.
    $stale = array_values(array_diff(array_keys($existing), $columns, dbReservedColumns()));
    if ($stale && $cfg['drop_stale_columns']) {
        $drops = array_map(static fn(string $column): string => 'DROP COLUMN ' . dbQuote($column), $stale);
        dbQuery($db, 'ALTER TABLE ' . dbQuote($table) . ' ' . implode(', ', $drops));
        dbLog('INFO', 'DB_COLUMNS_DROPPED', (string)$cfg['database'], $table, 0, implode(', ', $stale));
    } elseif ($stale) {
        dbLog('INFO', 'DB_COLUMNS_STALE', (string)$cfg['database'], $table, 0, implode(', ', $stale));
    }
    return ['added' => $missing, 'dropped' => $stale && $cfg['drop_stale_columns'] ? $stale : []];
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

// ---- Optional typed columns (column_types = auto) ---------------------------------
// Values are classified from the whole file, never from a sample: a numeric/datetime
// column is only used when EVERY value converts losslessly. Otherwise it stays LONGTEXT.

// Which numeric notation a single cell uses. The column-level style is decided from these.
function dbNumberStyle(string $text): string {
    $text = trim($text);
    if (preg_match('/^-?\d+$/', $text) === 1) return 'int';
    if (preg_match('/^-?\d{1,3}(\.\d{3})+,(\d{1,2})$/', $text) === 1) return 'id';   // 1.234.567,89
    if (preg_match('/^-?\d{1,3}(,\d{3})+\.(\d{1,2})$/', $text) === 1) return 'en';   // 1,234,567.89
    if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $text) === 1) return 'dot3';            // 14.000
    if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $text) === 1) return 'comma3';            // 14,000
    if (preg_match('/^-?\d+,\d{1,2}$/', $text) === 1) return 'id';                     // 14,50
    if (preg_match('/^-?\d+\.\d+$/', $text) === 1) return 'plain';                    // 14.5
    return 'text';
}

// Convert a cell to a canonical number, using the notation decided for the whole column.
function dbNumeric(?string $text, string $style = 'plain'): ?string {
    $text = trim((string)$text);
    if ($text === '') return null;
    $styleOf = dbNumberStyle($text);
    if ($styleOf === 'text') return null;
    if (in_array($styleOf, ['dot3', 'comma3'], true)) {
        // 14.000 only means 14000 when the whole column is written that way (or as 1.234,56).
        $ok = $styleOf === 'dot3' ? in_array($style, ['dot3', 'id'], true) : in_array($style, ['comma3', 'en'], true);
        return $ok ? str_replace(['.', ','], '', $text) : null;
    }
    if ($styleOf === 'id') {
        if ($style !== 'id' && $style !== 'dot3') return null;
        return rtrim(rtrim(str_replace(['.', ','], ['', '.'], $text), '0'), '.') ?: '0';
    }
    if ($styleOf === 'en') {
        if ($style !== 'en') return null;
        return rtrim(rtrim(str_replace(',', '', $text), '0'), '.') ?: '0';
    }
    if ($styleOf === 'int') return $text;
    // plain decimal
    if (in_array($style, ['dot3', 'id'], true)) return null; // 14.000 in an id column is money, not 14.0
    if ($style === 'en' || $style === 'comma3') return null;
    return rtrim(rtrim($text, '0'), '.') ?: '0';
}

// ISO date/datetime only; ambiguous formats (01/10/2026) deliberately stay text.
function dbDateTime(?string $text): ?string {
    $text = trim((string)$text);
    if ($text === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m) === 1) {
        return sprintf('%04d-%02d-%02d 00:00:00', $m[1], $m[2], $m[3]);
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?$/', $text, $m) === 1) {
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
    }
    return null;
}

// Header hint used when the file has no usable values (empty column).
function dbColumnType(string $header): string {
    $name = function_exists('mb_strtolower') ? mb_strtolower($header, 'UTF-8') : strtolower($header);
    if (preg_match('/(harga|price|amount|nominal|biaya|cost|bayar|diskon|subtotal|total)/u', $name) === 1) return 'money';
    if (preg_match('/(jumlah|qty|quantity|stok|stock|kuantitas|count)/u', $name) === 1) return 'bigint';
    if (preg_match('/(tanggal|tgl|date|waktu|created|updated|selesai|dibuat)/u', $name) === 1) return 'date';
    return 'text';
}

// Decide the SQL type from per-column counters gathered while scanning the file.
// stats: ['n' => filled cells, 'int' => integers, 'num' => numeric, 'date' => iso datetimes]
function dbTypeFromStats(string $hint, array $stats): string {
    $n = (int)($stats['n'] ?? 0);
    if ($n === 0) return 'text';
    if ((int)$stats['date'] === $n) return 'date';
    if ((int)$stats['num'] !== $n) return 'text';
    if ((int)$stats['int'] === $n) return $hint === 'money' ? 'money' : 'bigint';
    return dbNumericStyle($stats) === 'text' ? 'text' : 'money';
}

// One notation per column. Mixing notations that read differently is ambiguous -> text.
function dbNumericStyle(array $stats): string {
    $styles = array_diff_key($stats['style'] ?? [], ['int' => true]);
    if (!$styles) return 'plain';
    $dot = isset($styles['dot3']);    // 14.000
    $comma = isset($styles['comma3']); // 14,000
    $id = isset($styles['id']);        // 1.234,56 / 14,50
    $en = isset($styles['en']);        // 1,234.56
    $plain = isset($styles['plain']);  // 14.5
    if ($id && $dot) return 'id';        // 1.234,56 + 14.000 = Indonesian money
    if ($id || ($dot && !$comma)) {
        if ($id && $plain) return 'text';
        if ($id && $en) return 'text';
        return 'id';
    }
    if ($comma && !$dot) {
        if ($comma && $plain) return 'text';   // 14,000 vs 14.5 -> ambiguous
        return 'en';
    }
    if ($en || $plain) {
        if ($en && ($dot || $comma)) return 'text';
        return 'plain';
    }
    return 'text';
}

function dbColumnDefinition(string $type): string {
    return match ($type) {
        'money' => 'DECIMAL(20,4) NULL',
        'bigint' => 'BIGINT NULL',
        'date' => 'DATETIME NULL',
        default => 'LONGTEXT NULL',
    };
}

// Value actually written for a typed column (text mode keeps the original string).
function dbTypedValue(?string $value, string $type, string $style = 'plain'): ?string {
    if ($value === null) return null;
    if ($type === 'money' || $type === 'bigint') return dbNumeric($value, $style);
    if ($type === 'date') return dbDateTime($value);
    return $value;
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
    $typed = $cfg['column_types'] === 'auto';
    if (is_array($meta)) {
        foreach ($meta as $title => $headers) {
            $title = (string)$title;
            if (!is_array($headers) || !$headers) continue;
            $mapping = dbColumnMap($headers, $cfg);
            $sheets[$title] = ['title' => $title, 'table' => dbDataTable($cfg, $title), 'map' => $mapping['map'],
                'columns' => $mapping['columns'], 'headers' => array_values($headers), 'rows' => 0,
                'stats' => $typed ? array_fill_keys($mapping['columns'], ['n' => 0, 'int' => 0, 'num' => 0, 'date' => 0, 'style' => []]) : []];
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
                $sheets[$title] = ['title' => $title, 'table' => dbDataTable($cfg, $title), 'map' => $mapping['map'],
                    'columns' => $mapping['columns'], 'headers' => array_values($headers), 'rows' => 0,
                    'stats' => $typed ? array_fill_keys($mapping['columns'], ['n' => 0, 'int' => 0, 'num' => 0, 'date' => 0, 'style' => []]) : []];
            }
            $sheets[$title]['rows']++;
            if (!$typed) continue;
            // One pass over the file decides the column types; nothing is sampled.
            $values = is_array($row['values'] ?? null) ? $row['values'] : [];
            foreach ($sheets[$title]['columns'] as $index => $column) {
                $cell = $values[$index] ?? null;
                if ($cell === null || trim((string)$cell) === '') continue;
                $text = (string)$cell;
                $bucket =& $sheets[$title]['stats'][$column];
                $bucket['n']++;
                $style = dbNumberStyle($text);
                if ($style !== 'text') {
                    $bucket['num']++;
                    if ($style === 'int') $bucket['int']++;
                    $bucket['style'][$style] = (int)($bucket['style'][$style] ?? 0) + 1;
                } elseif (dbDateTime($text) !== null) {
                    $bucket['date']++;
                }
                unset($bucket);
            }
        }
    } finally {
        fclose($handle);
    }
    foreach ($sheets as &$sheet) {
        $meta = dbSheetTypes($sheet, $cfg);
        $sheet['types'] = $meta['types'];
        $sheet['styles'] = $meta['styles'];
        unset($sheet['stats'], $sheet['headers']);
    }
    unset($sheet);
    return array_values($sheets);
}

// Final column type + numeric notation per data column, once the file has been scanned.
function dbSheetTypes(array $sheet, array $cfg): array {
    $meta = ['types' => [], 'styles' => []];
    if ($cfg['column_types'] !== 'auto') {
        foreach ($sheet['columns'] as $column) {
            $meta['types'][$column] = 'text';
            $meta['styles'][$column] = 'plain';
        }
        return $meta;
    }
    foreach ($sheet['columns'] as $index => $column) {
        $stats = $sheet['stats'][$column] ?? [];
        $hint = dbColumnType((string)($sheet['headers'][$index] ?? $column));
        $meta['types'][$column] = dbTypeFromStats($hint, $stats);
        $meta['styles'][$column] = dbNumericStyle($stats);
    }
    return $meta;
}

final class DbDataWriter {
    private array $tuples = [];
    private int $bytes = 0;
    public int $rows = 0;
    public function __construct(private mysqli $db, private array $sheet, private int $loadId) {}
    public function push(array $values, int $rowNo): void {
        $cells = [];
        foreach ($this->sheet['columns'] as $index => $column) {
            $value = dbValue($values[$index] ?? null);
            $type = $this->sheet['types'][$column] ?? 'text';
            $style = $this->sheet['styles'][$column] ?? 'plain';
            $cells[] = dbSqlValue($this->db, dbTypedValue($value, $type, $style));
        }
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
        foreach ($sheets as $sheet) {
            dbEnsureDataTable($db, $cfg, $sheet['table'], $sheet['columns'], $sheet['types'] ?? []);
        }
        // A sheet that no longer has any row still owns its table: align it with the current
        // headers (or clear the data columns) instead of leaving an outdated structure behind.
        $known = array_column($sheets, 'table');
        foreach (array_diff(dbExistingDataTables($db, $cfg), $known) as $orphan) {
            dbEnsureDataTable($db, $cfg, $orphan, [], []);
        }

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
        // Next dashboard poll should see the new state, not the cached probe.
        @unlink(dirname(__DIR__) . '/storage/db-status.json');
    }
}

// Read-only status for the dashboard. Never exposes the password.
// Cached for a few seconds so the dashboard poll does not open a connection every time.
function dbStatus(): array {
    $cfg = dbConfig();
    $cacheFile = dirname(__DIR__) . '/storage/db-status.json';
    if ($cfg['status_cache'] > 0 && is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached) && (int)($cached['cached_at'] ?? 0) + $cfg['status_cache'] > time()) {
            unset($cached['cached_at']);
            return $cached;
        }
    }
    $status = dbStatusProbe($cfg);
    if ($cfg['status_cache'] > 0) {
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents($cacheFile, json_encode($status + ['cached_at' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $status;
}

// Explain the most likely cause instead of always blaming a stopped MySQL server.
function dbStatusHint(Throwable $e, ?mysqli $db = null): string {
    $errno = (int)$e->getCode();
    if ($db instanceof mysqli && (int)$db->errno > 0) $errno = (int)$db->errno;
    if (in_array($errno, [1044, 1045], true)) {
        return 'Username/password atau hak akses database salah. Cek storage/config/db.php, lalu jalankan: php setup-db.php';
    }
    if ($errno === 1049) {
        return 'Database `' . dbConfig()['database'] . '` belum ada. Jalankan: php setup-db.php (atau buat database di phpMyAdmin).';
    }
    if ($errno === 1046) {
        return 'Database belum dipilih pada koneksi. Pastikan `database` pada storage/config/db.php benar, lalu muat ulang halaman.';
    }
    if ($errno === 1146) {
        return 'Tabel belum dibuat. Jalankan: php setup-db.php, atau biarkan upload pertama yang membuatnya.';
    }
    if (in_array($errno, [2002, 2003], true) || $errno === 0) {
        return 'MySQL tidak dapat dihubungi. Nyalakan MySQL dari XAMPP lalu cek host/port pada storage/config/db.php.';
    }
    if ($errno === 2006) {
        return 'Koneksi MySQL terputus. Coba muat ulang halaman atau periksa log MySQL.';
    }
    if (stripos((string)$e->getMessage(), 'SQL syntax') !== false) {
        return 'Server MySQL tersambung, tetapi query status ditolak. Kirim pesan ini beserta versi MySQL/MariaDB Anda.';
    }
    return 'Cek host/port/user/password pada storage/config/db.php, dan pastikan database sudah dibuat (php setup-db.php).';
}

function dbStatusProbe(array $cfg): array {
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
    $db = null;
    try {
        try {
            $db = dbConnect($cfg, true);
        } catch (mysqli_sql_exception $e) {
            // 1049 = unknown database: the server is up, only the schema is missing.
            if ((int)$e->getCode() !== 1049) throw $e;
            $status['connected'] = true;
            $status['message'] = 'MySQL tersambung, tetapi database `' . $cfg['database'] . '` belum ada.';
            $status['hint'] = 'Jalankan: php setup-db.php (atau buat database tersebut di phpMyAdmin).';
            return $status;
        }
        $status['connected'] = true;
        // Safety net: an explicit USE keeps the table reads below independent of connect flags.
        if (!@$db->select_db($cfg['database'])) {
            $status['message'] = 'MySQL tersambung, tetapi database `' . $cfg['database'] . '` tidak dapat dipilih.';
            $status['hint'] = 'Cek nama database dan hak akses user pada storage/config/db.php, lalu jalankan: php setup-db.php';
            return $status;
        }
        $loads = dbLoadsTable($cfg);
        if (!dbTableExists($db, $cfg['database'], $loads)) {
            $status['message'] = 'MySQL tersambung, tetapi tabel belum dibuat.';
            $status['hint'] = 'Tabel dibuat otomatis saat upload pertama, atau jalankan: php setup-db.php';
            return $status;
        }
        // Alias must avoid reserved words: ROWS is reserved since MariaDB 10.4 / MySQL 8.
        $row = dbFetchAll(dbQuery($db, 'SELECT COUNT(*) AS load_count, COALESCE(SUM(`success`),0) AS row_count FROM ' . dbQuote($loads)))[0] ?? [];
        $status['loads'] = (int)($row['load_count'] ?? 0);
        $status['rows'] = (int)($row['row_count'] ?? 0);
        $tables = dbFetchAll(dbQuery($db, 'SELECT COUNT(*) AS table_count FROM information_schema.TABLES WHERE TABLE_SCHEMA = '
            . dbSqlValue($db, $cfg['database']) . ' AND TABLE_NAME LIKE ' . dbSqlValue($db, $cfg['table_prefix'] . 'data\_%')));
        $status['tables'] = (int)($tables[0]['table_count'] ?? 0);
        $status['ready'] = true;
        $status['message'] = sprintf('MySQL siap: %s@%s:%d/%s.', $cfg['username'], $cfg['host'], $cfg['port'], $cfg['database']);
        $db->close();
        return $status;
    } catch (Throwable $e) {
        $status['message'] = 'MySQL belum tersambung: ' . dbSafeError($e);
        $status['hint'] = dbStatusHint($e, $db);
        return $status;
    }
}
