<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'POST'));
if ($method !== 'POST') {
    json_error('仅支持 POST 上传', 405);
}

try {
    require_admin(true);

    if (empty($_FILES['file'])) {
        json_error('请选择要上传的图片文件（<= 8MB）', 422);
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    $subDir = 'attachments/' . date('Ym');
    $saved = save_uploaded_file($_FILES['file'], $subDir, $allowed, max_upload_bytes());

    json_ok([
        'url'           => $saved['url'],
        'path'          => $saved['relative_path'],
        'size'          => $saved['size'],
        'mime'          => $saved['mime'],
        'original_name' => $saved['original_name'],
    ], 201);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '附件上传失败', 500);
}
