<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;
$all    = ($_GET['all'] ?? '0') === '1';

$allowedPosisi = ['Hero Promo', 'Sidebar Blog', 'Footer Banner'];
$allowedStatus = ['Aktif', 'Nonaktif'];

function sanitizeBannerPayload(array $d, array $allowedPosisi, array $allowedStatus): array {
    $judul = sanitizeText($d['judul'] ?? '', 255);
    if ($judul === '') {
        sendJSON(['error' => 'Judul banner wajib diisi'], 422);
    }

    $deskripsi = sanitizeText($d['deskripsi'] ?? '', 2000, true);
    $posisi = sanitizeText($d['posisi'] ?? 'Hero Promo', 50);
    if (!in_array($posisi, $allowedPosisi, true)) {
        $posisi = 'Hero Promo';
    }
    $status = sanitizeText($d['status'] ?? 'Aktif', 20);
    if (!in_array($status, $allowedStatus, true)) {
        $status = 'Aktif';
    }

    $foto = trim((string)($d['foto'] ?? ''));
    if (!isValidMediaUrl($foto)) {
        sendJSON(['error' => 'Format URL foto banner tidak valid'], 422);
    }

    $link = trim((string)($d['link'] ?? ''));
    if (!isValidHttpUrl($link)) {
        sendJSON(['error' => 'Format URL tautan banner tidak valid'], 422);
    }

    return [
        'judul'     => $judul,
        'deskripsi' => $deskripsi,
        'foto'      => $foto,
        'link'      => $link,
        'posisi'    => $posisi,
        'status'    => $status,
    ];
}

switch ($method) {

    case 'GET':
        if ($id) {
            $banner = fetchOne($db, "SELECT * FROM banners WHERE id=?", [$id], 's');
            if (!$banner) sendJSON(['error' => 'Banner not found'], 404);
            if ($banner['status'] !== 'Aktif' && !getAuthenticatedAdmin($db)) {
                sendJSON(['error' => 'Banner not found'], 404);
            }
            $banner['klikCount'] = (int)$banner['klik_count'];
            sendJSON($banner);
        }
        if ($all) {
            requireAdminAuth($db);
            $rows = fetchAll($db, "SELECT * FROM banners ORDER BY created_at DESC");
        } else {
            $rows = fetchAll($db, "SELECT * FROM banners WHERE status='Aktif' ORDER BY created_at DESC");
        }
        foreach ($rows as &$r) {
            $r['klikCount'] = (int)$r['klik_count'];
        }
        unset($r);
        sendJSON($rows);
        break;

    case 'POST':
        requireAdminAuth($db);
        $p     = sanitizeBannerPayload(getBody(), $allowedPosisi, $allowedStatus);
        $newId = generateSecureId('banner');
        execute(
            $db,
            "INSERT INTO banners (id,judul,deskripsi,foto,link,posisi,status,klik_count) VALUES (?,?,?,?,?,?,?,0)",
            [$newId, $p['judul'], $p['deskripsi'], $p['foto'], $p['link'], $p['posisi'], $p['status']],
            'sssssss'
        );
        sendJSON(['success' => true, 'id' => $newId], 201);
        break;

    case 'PUT':
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        $d = getBody();

        if (!empty($d['incrementKlik'])) {
            checkRateLimit($db, 'banner_click_' . $id, 30, 300);
            execute($db, "UPDATE banners SET klik_count=klik_count+1 WHERE id=? AND status='Aktif'", [$id], 's');
            sendJSON(['success' => true]);
            break;
        }

        requireAdminAuth($db);

        if (!empty($d['toggleStatus'])) {
            execute($db, "UPDATE banners SET status=IF(status='Aktif','Nonaktif','Aktif'),updated_at=NOW() WHERE id=?", [$id], 's');
            sendJSON(['success' => true]);
            break;
        }

        $p = sanitizeBannerPayload($d, $allowedPosisi, $allowedStatus);
        execute(
            $db,
            "UPDATE banners SET judul=?,deskripsi=?,foto=?,link=?,posisi=?,status=?,updated_at=NOW() WHERE id=?",
            [$p['judul'], $p['deskripsi'], $p['foto'], $p['link'], $p['posisi'], $p['status'], $id],
            'sssssss'
        );
        sendJSON(['success' => true]);
        break;

    case 'DELETE':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        execute($db, "DELETE FROM banners WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
