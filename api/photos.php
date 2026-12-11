<?php
/**
 * API Pustaka Foto Kendaraan (Khusus Admin Terautentikasi)
 */
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;

// Seluruh operasi pustaka foto khusus Admin
requireAdminAuth($db);

switch ($method) {

    case 'GET':
        $photos = fetchAll($db, "SELECT * FROM vehicle_photos ORDER BY created_at DESC");
        sendJSON($photos);
        break;

    case 'POST':
        $d    = getBody();
        $foto = trim((string)($d['foto'] ?? ''));
        if ($foto === '' || !isValidMediaUrl($foto)) {
            sendJSON(['error' => 'URL foto tidak valid'], 422);
        }
        $newId = generateSecureId('photo');
        execute(
            $db,
            "INSERT INTO vehicle_photos (id, foto) VALUES (?, ?)",
            [$newId, $foto],
            'ss'
        );
        sendJSON(['success' => true, 'id' => $newId, 'foto' => $foto], 201);
        break;

    case 'PUT':
        if (!$id) {
            sendJSON(['error' => 'ID diperlukan'], 400);
        }
        $d    = getBody();
        $foto = trim((string)($d['foto'] ?? ''));
        if ($foto === '' || !isValidMediaUrl($foto)) {
            sendJSON(['error' => 'URL foto tidak valid'], 422);
        }
        execute($db, "UPDATE vehicle_photos SET foto = ? WHERE id = ?", [$foto, $id], 'ss');
        sendJSON(['success' => true]);
        break;

    case 'DELETE':
        if (!$id) {
            sendJSON(['error' => 'ID diperlukan'], 400);
        }
        execute($db, "DELETE FROM vehicle_photos WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
