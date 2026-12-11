<?php
/**
 * API Background Hero Landing Page
 */
require_once __DIR__ . '/config.php';

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = isset($_GET['id']) ? sanitizeText($_GET['id'], 50) : null;
$all    = ($_GET['all'] ?? '0') === '1';

switch ($method) {

    case 'GET':
        if ($all) {
            requireAdminAuth($db);
            $backgrounds = fetchAll($db, "SELECT * FROM hero_backgrounds ORDER BY created_at DESC");
        } else {
            $backgrounds = fetchAll($db, "SELECT * FROM hero_backgrounds WHERE is_active = 1 ORDER BY created_at DESC");
        }
        foreach ($backgrounds as &$bg) {
            $bg['is_active'] = (int)$bg['is_active'];
        }
        unset($bg);
        sendJSON($backgrounds);
        break;

    case 'POST':
        requireAdminAuth($db);
        $d    = getBody();
        $foto = trim((string)($d['foto'] ?? ''));
        if ($foto === '' || !isValidMediaUrl($foto)) {
            sendJSON(['error' => 'URL foto tidak valid'], 422);
        }
        $newId    = generateSecureId('bg');
        $isActive = isset($d['isActive']) ? ($d['isActive'] ? 1 : 0) : 1;
        execute(
            $db,
            "INSERT INTO hero_backgrounds (id, foto, is_active) VALUES (?, ?, ?)",
            [$newId, $foto, $isActive],
            'ssi'
        );
        sendJSON(['success' => true, 'id' => $newId, 'foto' => $foto, 'is_active' => $isActive], 201);
        break;

    case 'PUT':
        requireAdminAuth($db);
        if (!$id) {
            sendJSON(['error' => 'ID diperlukan'], 400);
        }
        $d = getBody();
        if (!empty($d['toggleActive'])) {
            execute($db, "UPDATE hero_backgrounds SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?", [$id], 's');
            sendJSON(['success' => true]);
            break;
        }
        $foto = trim((string)($d['foto'] ?? ''));
        if ($foto !== '') {
            if (!isValidMediaUrl($foto)) {
                sendJSON(['error' => 'URL foto tidak valid'], 422);
            }
            execute($db, "UPDATE hero_backgrounds SET foto = ? WHERE id = ?", [$foto, $id], 'ss');
            sendJSON(['success' => true]);
            break;
        }
        sendJSON(['error' => 'Aksi update tidak valid'], 400);
        break;

    case 'DELETE':
        requireAdminAuth($db);
        if (!$id) {
            sendJSON(['error' => 'ID diperlukan'], 400);
        }
        execute($db, "DELETE FROM hero_backgrounds WHERE id=?", [$id], 's');
        sendJSON(['success' => true]);
        break;

    default:
        sendJSON(['error' => 'Method not allowed'], 405);
}
