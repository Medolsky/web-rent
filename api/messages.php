<?php
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;

switch ($method) {

    case 'GET':
        requireAdminAuth($db);
        $rows = fetchAll($db, "SELECT * FROM messages ORDER BY tanggal DESC");
        foreach ($rows as &$r) {
            $r['dibaca'] = (bool)$r['dibaca'];
        }
        unset($r);
        sendJSON($rows);
        break;

    case 'POST':
        // Proteksi spam / flood pada form kontak publik (maks 5 pesan per 10 menit per IP)
        checkRateLimit($db, 'contact_message', 5, 600);
        $d = getBody(65536);

        $nama    = sanitizeText($d['nama'] ?? '', 150);
        $email   = sanitizeText($d['email'] ?? '', 255);
        $telepon = sanitizeText($d['telepon'] ?? '', 30);
        $subjek  = sanitizeText($d['subjek'] ?? 'Pertanyaan Sewa Bus', 255);
        $pesan   = sanitizeText($d['pesan'] ?? '', 5000, true);

        if ($nama === '' || $pesan === '') {
            sendJSON(['error' => 'Nama dan pesan wajib diisi'], 422);
        }
        if ($email !== '' && $email !== 'tanpa.email@domain.com' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            sendJSON(['error' => 'Format alamat email tidak valid'], 422);
        }
        if ($subjek === '') {
            $subjek = 'Pertanyaan Sewa Bus';
        }

        $newId = generateSecureId('msg');
        $tgl   = date('Y-m-d H:i:s');
        execute(
            $db,
            "INSERT INTO messages (id,nama,email,telepon,subjek,pesan,tanggal,dibaca) VALUES (?,?,?,?,?,?,?,0)",
            [$newId, $nama, $email, $telepon, $subjek, $pesan, $tgl],
            'sssssss'
        );
        sendJSON(['success' => true, 'id' => $newId], 201);
        break;

    case 'PUT':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        $d = getBody();
        if (!empty($d['toggleDibaca'])) {
            execute($db, "UPDATE messages SET dibaca=IF(dibaca=1,0,1) WHERE id=?", [$id], 's');
            sendJSON(['success' => true]);
            break;
        }
        sendJSON(['error' => 'Action tidak dikenal'], 400);
        break;

    case 'DELETE':
        requireAdminAuth($db);
        if (!$id) sendJSON(['error' => 'ID diperlukan'], 400);
        execute($db, "DELETE FROM messages WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
