<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = sanitizeText($_GET['action'] ?? '', 40);

$ip_address = getClientIp();
$user_agent = getClientUserAgent();

ensureSecurityTables($db);

function logActivity(mysqli $db, string $username, string $act, string $details, string $ip, string $ua): void {
    $safeUser = sanitizeText($username, 255);
    $safeAct  = strtoupper(sanitizeText($act, 50));
    $safeDet  = sanitizeText($details, 2000, true);
    execute(
        $db,
        "INSERT INTO activity_logs (username, action, details, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
        [$safeUser, $safeAct, $safeDet, $ip, $ua],
        'sssss'
    );
}

function pruneSessions(mysqli $db): void {
    $ttl = (int)ADMIN_SESSION_TTL_MINUTES;
    execute(
        $db,
        "DELETE FROM active_sessions WHERE last_active_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)",
        [$ttl],
        'i'
    );
}

if ($method === 'GET') {
    if ($action === 'verify') {
        $admin = requireAdminAuth($db);
        sendJSON([
            'authenticated' => true,
            'username'      => $admin['username'],
        ]);
    }

    if ($action === 'backup') {
        $admin = requireAdminAuth($db);
        logActivity($db, $admin['username'], 'BACKUP', 'Mengunduh cadangan database (.sql)', $ip_address, $user_agent);
        backupDatabase($db);
    }

    if ($action === 'logs') {
        requireAdminAuth($db);
        $logs = fetchAll($db, "SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT 500");
        sendJSON($logs);
    }

    if ($action === 'active_users') {
        requireAdminAuth($db);
        pruneSessions($db);
        $users = fetchAll(
            $db,
            "SELECT username, ip_address, user_agent, last_active_at FROM active_sessions WHERE last_active_at >= DATE_SUB(NOW(), INTERVAL 3 MINUTE) ORDER BY last_active_at DESC"
        );
        sendJSON($users);
    }

    sendJSON(['error' => 'Action not found or invalid method'], 400);
}

if ($method === 'POST') {
    $body = getBody(16384);

    if ($action === 'login') {
        // Proteksi brute-force: maks 5 percobaan gagal per 15 menit per IP
        checkRateLimit($db, 'admin_login_fail', 5, 900, false);

        $emailInput = strtolower(sanitizeText($body['username'] ?? ($body['email'] ?? ''), 255));
        $password   = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($emailInput === '' || $password === '') {
            sendJSON(['error' => 'Harap masukkan email dan kata sandi Anda.'], 422);
        }

        $expectedEmail = strtolower(trim(ADMIN_EMAIL));
        $emailMatch    = hash_equals($expectedEmail, $emailInput);
        $passwordMatch = verifyAdminPassword($password, ADMIN_PASSWORD_HASH);

        if (!$emailMatch || !$passwordMatch) {
            recordRateLimitHit($db, 'admin_login_fail', 900);
            logActivity($db, $emailInput !== '' ? $emailInput : 'Unknown', 'LOGIN_FAILED', 'Percobaan login admin gagal', $ip_address, $user_agent);
            // Delay kecil untuk memperlambat brute-force
            usleep(350000);
            sendJSON(['error' => 'E-mail atau kata sandi salah.'], 401);
        }

        clearRateLimit($db, 'admin_login_fail');
        pruneSessions($db);

        // Buat token sesi 256-bit acak & simpan hanya hash SHA-256 di DB
        $token     = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        execute(
            $db,
            "INSERT INTO active_sessions (username, session_id, ip_address, user_agent, last_active_at) VALUES (?, ?, ?, ?, NOW())",
            [ADMIN_EMAIL, $tokenHash, $ip_address, $user_agent],
            'ssss'
        );

        setAdminAuthCookie($token, (int)ADMIN_SESSION_TTL_MINUTES * 60);
        logActivity($db, ADMIN_EMAIL, 'LOGIN', 'Melakukan login ke Panel Admin', $ip_address, $user_agent);

        sendJSON([
            'status'     => 'success',
            'session_id' => $token,
            'username'   => ADMIN_EMAIL,
        ]);
    }

    if ($action === 'logout') {
        $admin = getAuthenticatedAdmin($db);
        if ($admin) {
            execute($db, "DELETE FROM active_sessions WHERE session_id = ?", [$admin['token_hash']], 's');
            logActivity($db, $admin['username'], 'LOGOUT', 'Melakukan logout dari Panel Admin', $ip_address, $user_agent);
        }
        setAdminAuthCookie('', 0);
        sendJSON(['status' => 'success']);
    }

    if ($action === 'heartbeat') {
        $admin = requireAdminAuth($db);
        sendJSON(['status' => 'success', 'username' => $admin['username']]);
    }

    if ($action === 'log') {
        $admin   = requireAdminAuth($db);
        $act     = sanitizeText($body['action'] ?? 'ACTIVITY', 50);
        $details = sanitizeText($body['details'] ?? '', 2000, true);

        $allowedActions = ['ADD', 'UPDATE', 'DELETE', 'ACTIVITY', 'BACKUP'];
        if (!in_array(strtoupper($act), $allowedActions, true)) {
            $act = 'ACTIVITY';
        }

        logActivity($db, $admin['username'], $act, $details, $ip_address, $user_agent);
        sendJSON(['status' => 'success']);
    }

    sendJSON(['error' => 'Action not found or invalid method'], 400);
}

sendJSON(['error' => 'Method not allowed'], 405);

function backupDatabase(mysqli $db): void {
    $tables = [];
    $result = $db->query("SHOW TABLES");
    if (!$result) {
        error_log('[ABBATA BACKUP] SHOW TABLES failed: ' . $db->error);
        sendJSON(['error' => 'Gagal membuat cadangan database'], 500);
    }
    while ($row = $result->fetch_row()) {
        $tables[] = $row[0];
    }

    $ephemeralTables = ['active_sessions', 'rate_limits'];

    $sqlDump  = "-- ABBATA WISATA DATABASE BACKUP\n";
    $sqlDump .= "-- Generated: " . date('Y-m-d H:i:s') . " WIB\n\n";
    $sqlDump .= "SET NAMES utf8mb4;\n";
    $sqlDump .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

    foreach ($tables as $table) {
        $safeTable = str_replace('`', '``', $table);
        $sqlDump .= "DROP TABLE IF EXISTS `$safeTable`;\n";

        $res = $db->query("SHOW CREATE TABLE `$safeTable`");
        if (!$res) continue;
        $row = $res->fetch_row();
        $sqlDump .= $row[1] . ";\n\n";

        // Jangan ekspor baris sesi aktif atau rate limit ke file backup
        if (in_array($table, $ephemeralTables, true)) {
            continue;
        }

        $res = $db->query("SELECT * FROM `$safeTable`");
        if (!$res) continue;
        $numFields = $res->field_count;

        while ($row = $res->fetch_row()) {
            $sqlDump .= "INSERT INTO `$safeTable` VALUES(";
            for ($j = 0; $j < $numFields; $j++) {
                if (isset($row[$j])) {
                    $val = $db->real_escape_string($row[$j]);
                    $sqlDump .= "'" . $val . "'";
                } else {
                    $sqlDump .= "NULL";
                }
                if ($j < ($numFields - 1)) {
                    $sqlDump .= ",";
                }
            }
            $sqlDump .= ");\n";
        }
        $sqlDump .= "\n\n";
    }

    $sqlDump .= "SET FOREIGN_KEY_CHECKS = 1;\n";

    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="backup_db_' . date('Ymd_His') . '.sql"');
    header('Content-Length: ' . strlen($sqlDump));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    echo $sqlDump;
    exit();
}
