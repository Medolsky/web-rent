<?php
/**
 * API Upload Gambar (Khusus Admin Terautentikasi — OWASP Hardened)
 *
 * POST /api/upload.php
 * - Form field: "image" (file) atau JSON {"base64": "data:image/..."}
 * - Optional: "maxWidth" (int 100-2400, default 1200)
 * - Optional: "quality" (int 30-95, default 80)
 */
require_once __DIR__ . '/config.php';

$db = getDB();

// Hanya izinkan POST oleh Admin terautentikasi
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJSON(['error' => 'Method not allowed'], 405);
}

requireAdminAuth($db);
checkRateLimit($db, 'admin_upload', 60, 60);

$maxSizeBytes = 10 * 1024 * 1024; // 10MB
$allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
$extMap = [
    'image/jpeg' => 'jpeg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];

// Cek apakah ada file yang diupload
if (empty($_FILES['image'])) {
    $body = getBody(15728640);
    if (!empty($body['base64']) && is_string($body['base64'])) {
        $base64   = $body['base64'];
        $maxWidth = max(100, min(2400, (int)($body['maxWidth'] ?? 1200)));
        $quality  = max(30, min(95, (int)($body['quality'] ?? 80)));

        if (!preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,/i', $base64)) {
            sendJSON(['error' => 'Format base64 tidak valid. Harus berupa gambar (jpeg/png/webp/gif).'], 422);
        }

        $rawPayload = preg_replace('/^data:image\/\w+;base64,/i', '', $base64);
        $imageData  = base64_decode($rawPayload, true);

        if ($imageData === false || strlen($imageData) === 0) {
            sendJSON(['error' => 'Gagal decode data gambar base64'], 422);
        }
        if (strlen($imageData) > $maxSizeBytes) {
            sendJSON(['error' => 'Ukuran gambar terlalu besar. Maksimum 10MB.'], 422);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'abbata_img_');
        if ($tempPath === false) {
            sendJSON(['error' => 'Gagal menyiapkan file sementara'], 500);
        }
        file_put_contents($tempPath, $imageData);

        $finfo    = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tempPath);
        if (!in_array($mimeType, $allowedMimes, true)) {
            @unlink($tempPath);
            sendJSON(['error' => 'Tipe file tidak valid. Hanya JPEG, PNG, WebP, dan GIF.'], 422);
        }

        $result = processAndSaveImage($tempPath, $extMap[$mimeType], $maxWidth, $quality);
        @unlink($tempPath);

        if ($result['error']) {
            sendJSON(['error' => $result['error']], $result['status'] ?? 422);
        }
        sendJSON(['success' => true, 'url' => $result['url']], 201);
    }

    sendJSON(['error' => 'Tidak ada file gambar yang diupload.'], 422);
}

$file     = $_FILES['image'];
$maxWidth = max(100, min(2400, (int)($_POST['maxWidth'] ?? 1200)));
$quality  = max(30, min(95, (int)($_POST['quality'] ?? 80)));

if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errorMessages = [
        UPLOAD_ERR_INI_SIZE   => 'File terlalu besar (melebihi batas server)',
        UPLOAD_ERR_FORM_SIZE  => 'File terlalu besar (melebihi batas form)',
        UPLOAD_ERR_PARTIAL    => 'File hanya terupload sebagian',
        UPLOAD_ERR_NO_FILE    => 'Tidak ada file yang diupload',
        UPLOAD_ERR_NO_TMP_DIR => 'Folder temporary tidak ditemukan',
        UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file ke disk',
    ];
    $msg = $errorMessages[$file['error']] ?? 'Upload gagal';
    sendJSON(['error' => $msg], 422);
}

if (!is_uploaded_file($file['tmp_name'])) {
    sendJSON(['error' => 'Sumber file upload tidak valid'], 400);
}

if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxSizeBytes) {
    sendJSON(['error' => 'File terlalu besar. Maksimum 10MB.'], 422);
}

$finfo    = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($file['tmp_name']);
if (!in_array($mimeType, $allowedMimes, true)) {
    sendJSON(['error' => 'Tipe file tidak diizinkan. Hanya JPEG, PNG, WebP, dan GIF.'], 422);
}

$result = processAndSaveImage($file['tmp_name'], $extMap[$mimeType], $maxWidth, $quality);
if ($result['error']) {
    sendJSON(['error' => $result['error']], $result['status'] ?? 422);
}

sendJSON(['success' => true, 'url' => $result['url']], 201);

// ── Helper Functions ─────────────────────────────────────────────────────────

function processAndSaveImage(string $sourcePath, string $ext, int $maxWidth = 1200, int $quality = 80): array {
    // Verifikasi file benar-benar gambar valid dan lindungi dari decompression bomb
    $imgInfo = @getimagesize($sourcePath);
    if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
        return ['error' => 'File bukan gambar yang valid atau rusak.', 'url' => '', 'status' => 422];
    }

    $origWidth  = (int)$imgInfo[0];
    $origHeight = (int)$imgInfo[1];
    if ($origWidth > 10000 || $origHeight > 10000 || ($origWidth * $origHeight) > 25000000) {
        return ['error' => 'Resolusi gambar terlalu besar (maksimal 25 megapiksel).', 'url' => '', 'status' => 422];
    }

    if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
        return ['error' => 'Ekstensi GD server tidak tersedia untuk memproses gambar secara aman.', 'url' => '', 'status' => 500];
    }

    $source = null;
    switch ($ext) {
        case 'jpeg':
            $source = @imagecreatefromjpeg($sourcePath);
            break;
        case 'png':
            $source = @imagecreatefrompng($sourcePath);
            break;
        case 'webp':
            if (function_exists('imagecreatefromwebp')) {
                $source = @imagecreatefromwebp($sourcePath);
            }
            break;
        case 'gif':
            $source = @imagecreatefromgif($sourcePath);
            break;
    }

    // Tolak file yang gagal di-decode GD (cegah polyglot / raw copy)
    if (!$source) {
        return ['error' => 'Gagal memvalidasi isi gambar. Pastikan file gambar asli dan tidak rusak.', 'url' => '', 'status' => 422];
    }

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            imagedestroy($source);
            return ['error' => 'Gagal membuat folder uploads', 'url' => '', 'status' => 500];
        }
        file_put_contents($uploadDir . '/index.html', '');
    }

    $newWidth  = $origWidth;
    $newHeight = $origHeight;
    if ($origWidth > $maxWidth) {
        $newWidth  = $maxWidth;
        $newHeight = max(1, (int)round(($maxWidth / $origWidth) * $origHeight));
    }

    // Re-encode ulang ke canvas bersih (menghapus EXIF & payload tersembunyi)
    $cleanCanvas = imagecreatetruecolor($newWidth, $newHeight);
    $white = imagecolorallocate($cleanCanvas, 255, 255, 255);
    imagefilledrectangle($cleanCanvas, 0, 0, $newWidth, $newHeight, $white);
    imagecopyresampled($cleanCanvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $origWidth, $origHeight);
    imagedestroy($source);

    $filename = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.jpeg';
    $destPath = $uploadDir . '/' . $filename;
    $quality  = max(30, min(95, $quality));

    $saved = imagejpeg($cleanCanvas, $destPath, $quality);
    imagedestroy($cleanCanvas);

    if (!$saved) {
        return ['error' => 'Gagal menyimpan file gambar', 'url' => '', 'status' => 500];
    }

    @chmod($destPath, 0644);
    return ['error' => null, 'url' => '/api/uploads/' . $filename, 'status' => 201];
}
