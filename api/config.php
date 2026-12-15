<?php
/**
 * Konfigurasi koneksi database MySQL (MySQLi) & Security Helpers
 * Rumahweb Shared Hosting — Hardened (OWASP / ZAP)
 */

// Matikan output error mentah ke browser (cegah information disclosure)
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('Asia/Jakarta');

if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
}

// Opsional: muat kredensial privat di luar public_html jika tersedia (aman terhadap open_basedir)
$privateSecretsFile = dirname(__DIR__, 2) . '/abbata_secrets.php';
if (@is_readable($privateSecretsFile)) {
    require_once $privateSecretsFile;
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('ABBATA_DB_HOST') ?: 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', getenv('ABBATA_DB_NAME') ?: 'abbz9241_abbatadbadminabbata');
if (!defined('DB_USER')) define('DB_USER', getenv('ABBATA_DB_USER') ?: 'abbz9241_adminabbata123');
if (!defined('DB_PASS')) define('DB_PASS', getenv('ABBATA_DB_PASS') ?: 'abbata.com');

// Kredensial Admin (server-side only, hashed PBKDF2-SHA256 / password_hash)
if (!defined('ADMIN_EMAIL')) {
    define('ADMIN_EMAIL', getenv('ABBATA_ADMIN_EMAIL') ?: 'abbatasosmed@gmail.com');
}
if (!defined('ADMIN_PASSWORD_HASH')) {
    define(
        'ADMIN_PASSWORD_HASH',
        getenv('ABBATA_ADMIN_PASSWORD_HASH') ?: 'pbkdf2_sha256$100000$bfdbc261cc251931ceef7ab4b2de510a$67f62bf89629a5def72f534871e7c3520456436fef66671f94fec666f3123660'
    );
}
if (!defined('ADMIN_SESSION_TTL_MINUTES')) {
    define('ADMIN_SESSION_TTL_MINUTES', 120);
}

// Helper deteksi HTTPS
function isHttpsRequest(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443) {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

// HTTP Security Headers untuk seluruh endpoint API
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=()');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
if (isHttpsRequest()) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// CORS ketat — HANYA origin terdaftar atau same-host (tanpa fallback wildcard *)
$allowed_origins = [
    'https://pariwisata.abbata.com',
    'https://abbata.com',
    'https://www.abbata.com',
    'http://localhost:3000',
    'http://localhost:5173',
    'http://localhost:4173',
];
$host = $_SERVER['HTTP_HOST'] ?? '';
$sameOriginHttps = $host !== '' ? ('https://' . $host) : '';
$sameOriginHttp  = $host !== '' ? ('http://' . $host) : '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (
    $origin !== '' &&
    (in_array($origin, $allowed_origins, true) || $origin === $sameOriginHttps || $origin === $sameOriginHttp)
) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Admin-Token');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit();
}

// Koneksi MySQLi
function getDB(): mysqli {
    static $db = null;
    if ($db === null) {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($db->connect_error) {
            error_log('[ABBATA DB] Connection failed: ' . $db->connect_error);
            sendJSON(['error' => 'Koneksi database gagal. Silakan coba beberapa saat lagi.'], 500);
        }
        $db->set_charset('utf8mb4');
    }
    return $db;
}

function sendJSON($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

function getBody(int $maxBytes = 15728640): array {
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > $maxBytes) {
        sendJSON(['error' => 'Payload terlalu besar'], 413);
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    if (strlen($raw) > $maxBytes) {
        sendJSON(['error' => 'Payload terlalu besar'], 413);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    return $decoded;
}

function fetchAll(mysqli $db, string $sql, array $params = [], string $types = ''): array {
    if (empty($params)) {
        $result = $db->query($sql);
        if (!$result) {
            error_log('[ABBATA DB] Query error: ' . $db->error);
            sendJSON(['error' => 'Terjadi kesalahan saat memuat data'], 500);
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        error_log('[ABBATA DB] Prepare error: ' . $db->error);
        sendJSON(['error' => 'Terjadi kesalahan saat memproses permintaan'], 500);
    }
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        error_log('[ABBATA DB] Execute error: ' . $stmt->error);
        $stmt->close();
        sendJSON(['error' => 'Terjadi kesalahan saat memproses permintaan'], 500);
    }
    $result = $stmt->get_result();
    $rows = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();
    return $rows;
}

function fetchOne(mysqli $db, string $sql, array $params = [], string $types = ''): ?array {
    $rows = fetchAll($db, $sql, $params, $types);
    return $rows[0] ?? null;
}

function execute(mysqli $db, string $sql, array $params = [], string $types = ''): bool {
    if (empty($params)) {
        $result = $db->query($sql);
        if (!$result) {
            error_log('[ABBATA DB] Exec query error: ' . $db->error);
            sendJSON(['error' => 'Terjadi kesalahan saat menyimpan data'], 500);
        }
        return true;
    }
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        error_log('[ABBATA DB] Exec prepare error: ' . $db->error);
        sendJSON(['error' => 'Terjadi kesalahan saat menyimpan data'], 500);
    }
    $stmt->bind_param($types, ...$params);
    $ok = $stmt->execute();
    if (!$ok) {
        error_log('[ABBATA DB] Exec error: ' . $stmt->error);
        $stmt->close();
        sendJSON(['error' => 'Terjadi kesalahan saat menyimpan data'], 500);
    }
    $stmt->close();
    return true;
}

// ── Security & Validation Helpers ────────────────────────────────────────────

function getClientIp(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return substr($ip, 0, 50);
}

function getClientUserAgent(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
    $ua = preg_replace('/[\x00-\x1F\x7F]/', '', $ua);
    return substr($ua, 0, 500);
}

function generateSecureId(string $prefix): string {
    return $prefix . '-' . time() . '-' . bin2hex(random_bytes(4));
}

function sanitizeText($value, int $maxLen = 255, bool $allowNewlines = false): string {
    $str = is_scalar($value) ? (string)$value : '';
    $str = str_replace("\0", '', $str);
    if ($allowNewlines) {
        $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str);
    } else {
        $str = preg_replace('/[\x00-\x1F\x7F]/', ' ', $str);
    }
    $str = trim($str);
    if (function_exists('mb_substr')) {
        return mb_substr($str, 0, $maxLen, 'UTF-8');
    }
    return substr($str, 0, $maxLen);
}

function isValidMediaUrl(string $url, bool $allowDataImage = true): bool {
    $url = trim($url);
    if ($url === '') {
        return true;
    }
    // Data URI khusus gambar raster (prefix check agar tidak kena PCRE backtrack limit pada base64 besar)
    if ($allowDataImage && preg_match('#^data:image/(jpeg|jpg|png|webp|gif);base64,#i', $url)) {
        return strpos($url, '<') === false && strpos($url, '>') === false;
    }
    // Tolak karakter kontrol atau traversal
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return false;
    }
    // Path lokal aman (/image/..., /api/uploads/...)
    if ($url[0] === '/' && strpos($url, '//') !== 0 && strpos($url, '..') === false) {
        return true;
    }
    // URL HTTP/HTTPS valid
    if (preg_match('#^https?://#i', $url)) {
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
    return false;
}

function isValidHttpUrl(string $url): bool {
    $url = trim($url);
    if ($url === '' || $url === '#') {
        return true;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return false;
    }
    if ($url[0] === '#' || ($url[0] === '/' && strpos($url, '//') !== 0 && strpos($url, '..') === false)) {
        return true;
    }
    if (preg_match('#^https?://#i', $url)) {
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
    return false;
}

function ensureSecurityTables(mysqli $db): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;
    $db->query(
        "CREATE TABLE IF NOT EXISTS `activity_logs` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `username` VARCHAR(255) NOT NULL,
          `action` VARCHAR(50) NOT NULL,
          `details` TEXT NOT NULL,
          `ip_address` VARCHAR(50) NOT NULL,
          `user_agent` TEXT NOT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->query(
        "CREATE TABLE IF NOT EXISTS `active_sessions` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `username` VARCHAR(255) NOT NULL,
          `session_id` VARCHAR(255) NOT NULL,
          `ip_address` VARCHAR(50) NOT NULL,
          `user_agent` TEXT NOT NULL,
          `last_active_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          UNIQUE KEY `session_id` (`session_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->query(
        "CREATE TABLE IF NOT EXISTS `rate_limits` (
          `rate_key` VARCHAR(128) NOT NULL,
          `hits` INT NOT NULL DEFAULT 1,
          `window_start` INT NOT NULL,
          PRIMARY KEY (`rate_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function checkRateLimit(mysqli $db, string $scope, int $maxRequests, int $windowSeconds, bool $consume = true): void {
    ensureSecurityTables($db);
    $ip = getClientIp();
    $key = hash('sha256', $scope . '|' . $ip);
    $now = time();

    // Bersihkan record lama secara berkala
    if (mt_rand(1, 50) === 1) {
        $expireBefore = $now - 86400;
        $stmtClean = $db->prepare('DELETE FROM rate_limits WHERE window_start < ?');
        if ($stmtClean) {
            $stmtClean->bind_param('i', $expireBefore);
            $stmtClean->execute();
            $stmtClean->close();
        }
    }

    $row = fetchOne($db, 'SELECT hits, window_start FROM rate_limits WHERE rate_key = ?', [$key], 's');
    if ($row) {
        $elapsed = $now - (int)$row['window_start'];
        if ($elapsed < $windowSeconds) {
            if ((int)$row['hits'] >= $maxRequests) {
                $retryAfter = max(1, $windowSeconds - $elapsed);
                header('Retry-After: ' . $retryAfter);
                sendJSON([
                    'error' => 'Terlalu banyak permintaan. Silakan coba lagi beberapa saat lagi.'
                ], 429);
            }
            if ($consume) {
                execute($db, 'UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = ?', [$key], 's');
            }
            return;
        }
        if ($consume) {
            execute($db, 'UPDATE rate_limits SET hits = 1, window_start = ? WHERE rate_key = ?', [$now, $key], 'is');
        }
        return;
    }

    if ($consume) {
        execute(
            $db,
            'INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = 1, window_start = VALUES(window_start)',
            [$key, $now],
            'si'
        );
    }
}

function recordRateLimitHit(mysqli $db, string $scope, int $windowSeconds): void {
    ensureSecurityTables($db);
    $ip = getClientIp();
    $key = hash('sha256', $scope . '|' . $ip);
    $now = time();
    $row = fetchOne($db, 'SELECT hits, window_start FROM rate_limits WHERE rate_key = ?', [$key], 's');
    if ($row && ($now - (int)$row['window_start']) < $windowSeconds) {
        execute($db, 'UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = ?', [$key], 's');
    } else {
        execute(
            $db,
            'INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = 1, window_start = VALUES(window_start)',
            [$key, $now],
            'si'
        );
    }
}

function clearRateLimit(mysqli $db, string $scope): void {
    ensureSecurityTables($db);
    $key = hash('sha256', $scope . '|' . getClientIp());
    execute($db, 'DELETE FROM rate_limits WHERE rate_key = ?', [$key], 's');
}

function verifyAdminPassword(string $password, string $storedHash): bool {
    if (strpos($storedHash, 'pbkdf2_sha256$') === 0) {
        $parts = explode('$', $storedHash);
        if (count($parts) !== 4) {
            return false;
        }
        $iterations = (int)$parts[1];
        $salt = $parts[2];
        $expectedHash = $parts[3];
        if ($iterations < 10000 || $salt === '' || $expectedHash === '') {
            return false;
        }
        $computed = hash_pbkdf2('sha256', $password, $salt, $iterations, 0, false);
        return hash_equals($expectedHash, $computed);
    }
    return password_verify($password, $storedHash);
}

function setAdminAuthCookie(string $token, int $ttlSeconds): void {
    setcookie('abbata_admin_token', $token, [
        'expires'  => $ttlSeconds > 0 ? (time() + $ttlSeconds) : (time() - 3600),
        'path'     => '/api',
        'secure'   => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function getAuthToken(): string {
    $authHeader = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = (string)$_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authHeader = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string)$k) === 'authorization') {
                    $authHeader = (string)$v;
                    break;
                }
            }
        }
    }

    if ($authHeader !== '' && preg_match('/^Bearer\s+([A-Za-z0-9._\-]{32,128})$/i', trim($authHeader), $m)) {
        return $m[1];
    }

    if (!empty($_SERVER['HTTP_X_ADMIN_TOKEN'])) {
        $token = trim((string)$_SERVER['HTTP_X_ADMIN_TOKEN']);
        if (preg_match('/^[A-Za-z0-9._\-]{32,128}$/', $token)) {
            return $token;
        }
    }

    if (!empty($_COOKIE['abbata_admin_token'])) {
        $cookieToken = trim((string)$_COOKIE['abbata_admin_token']);
        if (preg_match('/^[A-Za-z0-9._\-]{32,128}$/', $cookieToken)) {
            return $cookieToken;
        }
    }

    return '';
}

function getAuthenticatedAdmin(mysqli $db): ?array {
    $token = getAuthToken();
    if ($token === '') {
        return null;
    }

    ensureSecurityTables($db);
    $tokenHash = hash('sha256', $token);
    $ttl = (int)ADMIN_SESSION_TTL_MINUTES;

    $session = fetchOne(
        $db,
        'SELECT id, username, session_id, ip_address, last_active_at FROM active_sessions WHERE session_id = ? AND last_active_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)',
        [$tokenHash, $ttl],
        'si'
    );
    if (!$session) {
        return null;
    }

    // Perbarui last_active_at
    execute(
        $db,
        'UPDATE active_sessions SET last_active_at = NOW(), ip_address = ?, user_agent = ? WHERE id = ?',
        [getClientIp(), getClientUserAgent(), (int)$session['id']],
        'ssi'
    );

    return [
        'id'         => (int)$session['id'],
        'username'   => $session['username'],
        'token_hash' => $tokenHash,
    ];
}

function requireAdminAuth(mysqli $db): array {
    $admin = getAuthenticatedAdmin($db);
    if (!$admin) {
        sendJSON(['error' => 'Akses ditolak. Silakan login sebagai admin terlebih dahulu.'], 401);
    }
    return $admin;
}
