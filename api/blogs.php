<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;
$all    = ($_GET['all'] ?? '0') === '1';

$allowedStatus = ['Diterbitkan', 'Draf'];

function sanitizeBlogPayload(array $d, array $allowedStatus): array {
    $judul = sanitizeText($d['judul'] ?? '', 500);
    if ($judul === '') {
        sendJSON(['error' => 'Judul artikel wajib diisi'], 422);
    }

    $ringkasan = sanitizeText($d['ringkasan'] ?? '', 2000, true);
    $konten    = sanitizeText($d['konten'] ?? '', 200000, true);
    $penulis   = sanitizeText($d['penulis'] ?? '', 255);
    $status    = sanitizeText($d['status'] ?? 'Diterbitkan', 30);
    if (!in_array($status, $allowedStatus, true)) {
        $status = 'Diterbitkan';
    }

    $tglRaw = sanitizeText($d['tanggal'] ?? '', 20);
    $tgl = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglRaw) ? $tglRaw : date('Y-m-d');

    $foto = trim((string)($d['foto'] ?? ''));
    if (!isValidMediaUrl($foto)) {
        sendJSON(['error' => 'Format URL foto tidak valid'], 422);
    }

    $galeriRaw = is_array($d['galeri'] ?? null) ? $d['galeri'] : [];
    $galeriClean = [];
    foreach (array_slice($galeriRaw, 0, 30) as $g) {
        $gUrl = trim((string)$g);
        if ($gUrl !== '' && isValidMediaUrl($gUrl)) {
            $galeriClean[] = $gUrl;
        }
    }

    return [
        'judul'     => $judul,
        'ringkasan' => $ringkasan,
        'konten'    => $konten,
        'tanggal'   => $tgl,
        'penulis'   => $penulis,
        'foto'      => $foto,
        'galeri'    => json_encode($galeriClean, JSON_UNESCAPED_UNICODE),
        'status'    => $status,
    ];
}

switch ($method) {

    case 'GET':
        if ($id) {
            $blog = fetchOne($db, "SELECT * FROM blogs WHERE id=?", [$id], 's');
            if (!$blog) sendJSON(['error' => 'Blog not found'], 404);
            if ($blog['status'] !== 'Diterbitkan' && !getAuthenticatedAdmin($db)) {
                sendJSON(['error' => 'Blog not found'], 404);
            }
            $blog['views']  = (int)$blog['views'];
            $blog['galeri'] = json_decode($blog['galeri'] ?? '', true) ?? [];
            sendJSON($blog);
        }
        if ($all) {
            requireAdminAuth($db);
            $rows = fetchAll($db, "SELECT * FROM blogs ORDER BY tanggal DESC");
        } else {
            $rows = fetchAll($db, "SELECT * FROM blogs WHERE status='Diterbitkan' ORDER BY tanggal DESC");
        }
        foreach ($rows as &$r) {
            $r['views']  = (int)$r['views'];
            $r['galeri'] = json_decode($r['galeri'] ?? '', true) ?? [];
        }
        unset($r);
        sendJSON($rows);
        break;

    case 'POST':
        requireAdminAuth($db);
        $p     = sanitizeBlogPayload(getBody(), $allowedStatus);
        $newId = generateSecureId('blog');
        execute(
            $db,
            "INSERT INTO blogs (id,judul,ringkasan,konten,tanggal,penulis,foto,galeri,status,views) VALUES (?,?,?,?,?,?,?,?,?,0)",
            [$newId, $p['judul'], $p['ringkasan'], $p['konten'], $p['tanggal'], $p['penulis'], $p['foto'], $p['galeri'], $p['status']],
            'sssssssss'
        );
        sendJSON(['success' => true, 'id' => $newId], 201);
        break;

    case 'PUT':
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        $d = getBody();
        if (!empty($d['incrementViews'])) {
            checkRateLimit($db, 'blog_view_' . $id, 30, 300);
            execute($db, "UPDATE blogs SET views=views+1 WHERE id=? AND status='Diterbitkan'", [$id], 's');
            sendJSON(['success' => true]);
            break;
        }
        requireAdminAuth($db);
        $p = sanitizeBlogPayload($d, $allowedStatus);
        execute(
            $db,
            "UPDATE blogs SET judul=?,ringkasan=?,konten=?,penulis=?,foto=?,galeri=?,status=?,updated_at=NOW() WHERE id=?",
            [$p['judul'], $p['ringkasan'], $p['konten'], $p['penulis'], $p['foto'], $p['galeri'], $p['status'], $id],
            'ssssssss'
        );
        sendJSON(['success' => true]);
        break;

    case 'DELETE':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        execute($db, "DELETE FROM blogs WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
