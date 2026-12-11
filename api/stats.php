<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($method) {

    case 'GET':
        requireAdminAuth($db);
        $rows = fetchAll($db, "SELECT * FROM visitor_stats ORDER BY tanggal ASC LIMIT 2000");
        foreach ($rows as &$r) {
            $r['views']            = (int)$r['views'];
            $r['pengunjungUtama']  = (int)$r['pengunjung_utama'];
            $r['bookingDirect']    = (int)$r['booking_direct'];
            $r['kontakFormSubmit'] = (int)$r['kontak_form_submit'];
        }
        unset($r);
        sendJSON($rows);
        break;

    case 'POST':
        checkRateLimit($db, 'stats_increment', 120, 60);
        $d    = getBody(4096);
        $type = sanitizeText($d['type'] ?? '', 30);

        $allowed = ['views', 'bookingDirect', 'kontakFormSubmit'];
        if (!in_array($type, $allowed, true)) {
            sendJSON(['error' => 'Tipe tidak valid'], 422);
        }

        $today = date('Y-m-d');

        // Cek pengunjung unik hari ini dengan cookie berflag aman (HttpOnly, Secure, SameSite)
        $isUnique = false;
        if ($type === 'views') {
            if (!isset($_COOKIE['abbata_visited_today'])) {
                $isUnique = true;
                $expiry = strtotime('tomorrow 00:00:00');
                setcookie('abbata_visited_today', '1', [
                    'expires'  => $expiry,
                    'path'     => '/',
                    'secure'   => isHttpsRequest(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }

        // Atomic UPSERT mencegah race condition duplicate key pada traffic tinggi
        $v = $type === 'views'            ? 1 : 0;
        $u = $isUnique                    ? 1 : 0;
        $b = $type === 'bookingDirect'    ? 1 : 0;
        $k = $type === 'kontakFormSubmit' ? 1 : 0;

        execute(
            $db,
            "INSERT INTO visitor_stats (tanggal,views,pengunjung_utama,booking_direct,kontak_form_submit)
             VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               views = views + VALUES(views),
               pengunjung_utama = pengunjung_utama + VALUES(pengunjung_utama),
               booking_direct = booking_direct + VALUES(booking_direct),
               kontak_form_submit = kontak_form_submit + VALUES(kontak_form_submit)",
            [$today, $v, $u, $b, $k],
            'siiii'
        );

        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
