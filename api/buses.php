<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;

$allowedKategori = ['City Car', 'Mini Bus', 'Medium Bus', 'Big Bus', 'Luxury'];
$allowedStatus   = ['Tersedia', 'Disewa', 'Perbaikan'];

function sanitizeBusPayload(array $d, array $allowedKategori, array $allowedStatus): array {
    $nama = sanitizeText($d['nama'] ?? '', 255);
    $kategori = sanitizeText($d['kategori'] ?? '', 50);
    if ($nama === '' || !in_array($kategori, $allowedKategori, true)) {
        sendJSON(['error' => 'Nama dan kategori armada yang valid wajib diisi'], 422);
    }

    $status = sanitizeText($d['status'] ?? 'Tersedia', 30);
    if (!in_array($status, $allowedStatus, true)) {
        $status = 'Tersedia';
    }

    $kap   = max(1, min(200, (int)($d['kapasitas'] ?? 30)));
    $harga = max(0, min(1000000000, (int)($d['hargaSewa'] ?? 0)));

    $foto = trim((string)($d['foto'] ?? ''));
    if (!isValidMediaUrl($foto)) {
        sendJSON(['error' => 'Format URL foto tidak valid'], 422);
    }

    $fiturRaw = is_array($d['fitur'] ?? null) ? $d['fitur'] : [];
    $fiturClean = [];
    foreach (array_slice($fiturRaw, 0, 50) as $f) {
        $clean = sanitizeText($f, 100);
        if ($clean !== '') {
            $fiturClean[] = $clean;
        }
    }

    $galeriRaw = is_array($d['galeri'] ?? null) ? $d['galeri'] : [];
    $galeriClean = [];
    foreach (array_slice($galeriRaw, 0, 30) as $g) {
        $gUrl = trim((string)$g);
        if ($gUrl !== '' && isValidMediaUrl($gUrl)) {
            $galeriClean[] = $gUrl;
        }
    }

    $deskripsi = sanitizeText($d['deskripsi'] ?? '', 5000, true);

    return [
        'nama'      => $nama,
        'kategori'  => $kategori,
        'kapasitas' => $kap,
        'harga'     => $harga,
        'fitur'     => json_encode($fiturClean, JSON_UNESCAPED_UNICODE),
        'foto'      => $foto,
        'galeri'    => json_encode($galeriClean, JSON_UNESCAPED_UNICODE),
        'deskripsi' => $deskripsi,
        'status'    => $status,
    ];
}

switch ($method) {

    case 'GET':
        if ($id) {
            $bus = fetchOne($db, "SELECT * FROM buses WHERE id = ?", [$id], 's');
            if (!$bus) sendJSON(['error' => 'Bus not found'], 404);
            $bus['fitur']     = json_decode($bus['fitur'], true) ?? [];
            $bus['kapasitas'] = (int)$bus['kapasitas'];
            $bus['hargaSewa'] = (int)$bus['harga_sewa'];
            $bus['galeri']    = json_decode($bus['galeri'] ?? '', true) ?? [];
            sendJSON($bus);
        }
        $buses = fetchAll($db, "SELECT * FROM buses ORDER BY created_at DESC");
        foreach ($buses as &$b) {
            $b['fitur']     = json_decode($b['fitur'], true) ?? [];
            $b['kapasitas'] = (int)$b['kapasitas'];
            $b['hargaSewa'] = (int)$b['harga_sewa'];
            $b['galeri']    = json_decode($b['galeri'] ?? '', true) ?? [];
        }
        unset($b);
        sendJSON($buses);
        break;

    case 'POST':
        requireAdminAuth($db);
        $p     = sanitizeBusPayload(getBody(), $allowedKategori, $allowedStatus);
        $newId = generateSecureId('bus');
        execute(
            $db,
            "INSERT INTO buses (id,nama,kategori,kapasitas,harga_sewa,fitur,foto,galeri,deskripsi,status) VALUES (?,?,?,?,?,?,?,?,?,?)",
            [$newId, $p['nama'], $p['kategori'], $p['kapasitas'], $p['harga'], $p['fitur'], $p['foto'], $p['galeri'], $p['deskripsi'], $p['status']],
            'sssiisssss'
        );
        sendJSON(['success' => true, 'id' => $newId], 201);
        break;

    case 'PUT':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        $p = sanitizeBusPayload(getBody(), $allowedKategori, $allowedStatus);
        execute(
            $db,
            "UPDATE buses SET nama=?,kategori=?,kapasitas=?,harga_sewa=?,fitur=?,foto=?,galeri=?,deskripsi=?,status=?,updated_at=NOW() WHERE id=?",
            [$p['nama'], $p['kategori'], $p['kapasitas'], $p['harga'], $p['fitur'], $p['foto'], $p['galeri'], $p['deskripsi'], $p['status'], $id],
            'ssiissssss'
        );
        sendJSON(['success' => true]);
        break;

    case 'DELETE':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        execute($db, "DELETE FROM buses WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
