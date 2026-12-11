<?php
/**
 * Database Migration Script (Khusus Admin Terautentikasi)
 */
require_once __DIR__ . '/config.php';

$db = getDB();
requireAdminAuth($db);

$queries = [
    "ALTER TABLE buses MODIFY COLUMN foto LONGTEXT NOT NULL",
    "ALTER TABLE blogs MODIFY COLUMN foto LONGTEXT NOT NULL",
    "ALTER TABLE banners MODIFY COLUMN foto LONGTEXT NOT NULL",
    "ALTER TABLE buses MODIFY COLUMN kategori ENUM('City Car','Mini Bus','Medium Bus','Big Bus','Luxury') NOT NULL",
    "CREATE TABLE IF NOT EXISTS `activity_logs` (
      `id` INT AUTO_INCREMENT PRIMARY KEY,
      `username` VARCHAR(255) NOT NULL,
      `action` VARCHAR(50) NOT NULL,
      `details` TEXT NOT NULL,
      `ip_address` VARCHAR(50) NOT NULL,
      `user_agent` TEXT NOT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `active_sessions` (
      `id` INT AUTO_INCREMENT PRIMARY KEY,
      `username` VARCHAR(255) NOT NULL,
      `session_id` VARCHAR(255) NOT NULL,
      `ip_address` VARCHAR(50) NOT NULL,
      `user_agent` TEXT NOT NULL,
      `last_active_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY `session_id` (`session_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `rate_limits` (
      `rate_key` VARCHAR(128) NOT NULL,
      `hits` INT NOT NULL DEFAULT 1,
      `window_start` INT NOT NULL,
      PRIMARY KEY (`rate_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
];

$results = [];
foreach ($queries as $idx => $q) {
    $ok = $db->query($q);
    if (!$ok) {
        error_log('[ABBATA MIGRATE] Query #' . $idx . ' failed: ' . $db->error);
    }
    $results['step_' . ($idx + 1)] = $ok ? 'SUKSES' : 'GAGAL';
}

$galeriCols = [
    ['buses', 'galeri', 'LONGTEXT DEFAULT NULL'],
    ['blogs', 'galeri', 'LONGTEXT DEFAULT NULL']
];

foreach ($galeriCols as $item) {
    list($table, $col, $def) = $item;
    $res = $db->query("SHOW COLUMNS FROM `$table` LIKE '$col'");
    if ($res && $res->num_rows == 0) {
        $ok = $db->query("ALTER TABLE `$table` ADD COLUMN `$col` $def");
        if (!$ok) {
            error_log("[ABBATA MIGRATE] ALTER $table.$col failed: " . $db->error);
        }
        $results["col_{$table}_{$col}"] = $ok ? 'SUKSES' : 'GAGAL';
    } else {
        $results["col_{$table}_{$col}"] = 'KOLOM SUDAH ADA';
    }
}

$migratedStatsCount = 0;
$mergedStatsCount   = 0;
try {
    $rows = fetchAll($db, "SELECT * FROM visitor_stats");
    foreach ($rows as $r) {
        $t = $r['tanggal'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
            $parts = preg_split('/\s+/', trim($t));
            if (count($parts) >= 2) {
                $day      = str_pad($parts[0], 2, '0', STR_PAD_LEFT);
                $monthStr = strtolower($parts[1]);

                $monthMap = [
                    'jan' => '01', 'feb' => '02', 'mar' => '03', 'apr' => '04',
                    'mei' => '05', 'may' => '05', 'jun' => '06', 'jul' => '07',
                    'agt' => '08', 'aug' => '08', 'sep' => '09', 'okt' => '10',
                    'oct' => '10', 'nov' => '11', 'des' => '12', 'dec' => '12',
                    'januari' => '01', 'februari' => '02', 'maret' => '03', 'april' => '04',
                    'juni' => '06', 'juli' => '07', 'agustus' => '08', 'september' => '09',
                    'oktober' => '10', 'november' => '11', 'desember' => '12'
                ];

                $month   = isset($monthMap[$monthStr]) ? $monthMap[$monthStr] : '05';
                $year    = isset($parts[2]) && preg_match('/^\d{4}$/', $parts[2]) ? $parts[2] : '2026';
                $newDate = "$year-$month-$day";

                $exists = fetchOne($db, "SELECT id FROM visitor_stats WHERE tanggal=?", [$newDate], 's');
                if ($exists) {
                    execute(
                        $db,
                        "UPDATE visitor_stats SET views = views + ?, pengunjung_utama = pengunjung_utama + ?, booking_direct = booking_direct + ?, kontak_form_submit = kontak_form_submit + ? WHERE id = ?",
                        [(int)$r['views'], (int)$r['pengunjung_utama'], (int)$r['booking_direct'], (int)$r['kontak_form_submit'], (int)$exists['id']],
                        'iiiii'
                    );
                    execute($db, "DELETE FROM visitor_stats WHERE id = ?", [(int)$r['id']], 'i');
                    $mergedStatsCount++;
                } else {
                    execute($db, "UPDATE visitor_stats SET tanggal = ? WHERE id = ?", [$newDate, (int)$r['id']], 'si');
                    $migratedStatsCount++;
                }
            }
        }
    }
    $results['stats_migration'] = "SUKSES (migrasi: $migratedStatsCount, gabung: $mergedStatsCount)";
} catch (Exception $e) {
    error_log('[ABBATA MIGRATE] Stats migration error: ' . $e->getMessage());
    $results['stats_migration'] = 'GAGAL';
}

sendJSON([
    'status' => 'Selesai',
    'hasil'  => $results,
]);
