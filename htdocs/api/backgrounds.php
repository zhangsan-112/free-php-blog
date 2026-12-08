<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

try {
    $pdo = db();

    if ($method === 'GET') {
        $rows = $pdo->query('SELECT * FROM backgrounds ORDER BY sort_order ASC, id ASC')->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['file_size'] = (int)$r['file_size'];
            $r['is_active'] = (int)$r['is_active'];
            $r['sort_order'] = (int)$r['sort_order'];
        }
        unset($r);
        json_ok(['items' => $rows]);
    }

    if ($method === 'POST') {
        require_admin(true);
        $body = get_json_body();
        if ($action === '') {
            $action = (string)($_POST['action'] ?? ($body['action'] ?? ''));
        }

        if ($action === 'upload') {
            if (empty($_FILES['file'])) {
                json_error('请选择要上传的背景文件（图片/GIF/MP4/WebM，<= 8MB）', 422);
            }

            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
                'video/mp4'  => 'mp4',
                'video/webm' => 'webm',
            ];
            $saved = save_uploaded_file($_FILES['file'], 'backgrounds', $allowed, max_upload_bytes());
            $type = strpos($saved['mime'], 'video/') === 0 ? 'video' : 'image';
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') {
                $name = pathinfo($saved['original_name'], PATHINFO_FILENAME) ?: ('背景_' . date('His'));
            }

            $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM backgrounds')->fetchColumn();
            $stmt = $pdo->prepare(
                "INSERT INTO backgrounds (name, type, source_type, file_path, media_url, thumb_url, file_size, mime_type, is_active, sort_order)
                 VALUES (?, ?, 'local', ?, ?, ?, ?, ?, 0, ?)"
            );
            $stmt->execute([
                mb_substr($name, 0, 80, 'UTF-8'),
                $type,
                $saved['relative_path'],
                $saved['url'],
                $type === 'image' ? $saved['url'] : '',
                $saved['size'],
                $saved['mime'],
                $maxSort + 1,
            ]);
            $id = (int)$pdo->lastInsertId();

            json_ok([
                'id'          => $id,
                'name'        => mb_substr($name, 0, 80, 'UTF-8'),
                'type'        => $type,
                'source_type' => 'local',
                'file_path'   => $saved['relative_path'],
                'media_url'   => $saved['url'],
                'file_size'   => $saved['size'],
                'mime_type'   => $saved['mime'],
                'is_active'   => 0,
            ], 201);
        }

        if ($action === 'add_url') {
            $name = trim((string)($body['name'] ?? ''));
            $url = trim((string)($body['media_url'] ?? ''));
            $thumb = trim((string)($body['thumb_url'] ?? ''));
            $type = ($body['type'] ?? 'video') === 'image' ? 'image' : 'video';

            if (!is_safe_http_url($url)) {
                json_error('请输入合法的 http:// 或 https:// 外部直链地址', 422);
            }
            if ($thumb !== '' && !is_safe_http_url($thumb)) {
                json_error('缩略图地址格式无效', 422);
            }
            if ($name === '') {
                $name = $type === 'video' ? '外部视频背景' : '外部图片背景';
            }

            $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM backgrounds')->fetchColumn();
            $stmt = $pdo->prepare(
                "INSERT INTO backgrounds (name, type, source_type, file_path, media_url, thumb_url, file_size, mime_type, is_active, sort_order)
                 VALUES (?, ?, 'url', '', ?, ?, 0, '', 0, ?)"
            );
            $stmt->execute([
                mb_substr($name, 0, 80, 'UTF-8'),
                $type,
                $url,
                $thumb !== '' ? $thumb : ($type === 'image' ? $url : ''),
                $maxSort + 1,
            ]);
            $id = (int)$pdo->lastInsertId();
            json_ok(['id' => $id, 'name' => $name, 'type' => $type, 'source_type' => 'url', 'media_url' => $url], 201);
        }

        if ($action === 'activate') {
            $id = (int)($body['id'] ?? 0);
            if ($id <= 0) {
                json_error('缺少背景 ID', 422);
            }
            $stmt = $pdo->prepare('SELECT * FROM backgrounds WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $bg = $stmt->fetch();
            if (!$bg) {
                json_error('背景不存在', 404);
            }

            $pdo->exec('UPDATE backgrounds SET is_active = 0');
            $pdo->prepare('UPDATE backgrounds SET is_active = 1 WHERE id = ?')->execute([$id]);

            // 同步写入全站默认主题配置的 bg_key
            $settings = get_all_settings();
            $theme = json_decode((string)($settings['theme_default'] ?? '{}'), true);
            if (!is_array($theme)) {
                $theme = ['mode' => 'dark', 'accent' => '#00FF66', 'blur' => 18, 'opacity' => 78, 'radius' => 14];
            }
            $theme['bg_key'] = (string)$bg['media_url'];
            upsert_setting('theme_default', json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            json_ok(['activated_id' => $id, 'bg_key' => $bg['media_url']]);
        }

        json_error('未知背景操作', 400);
    }

    if ($method === 'DELETE') {
        require_admin(true);
        $body = get_json_body();
        $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
        if ($id <= 0) {
            json_error('缺少背景 ID', 422);
        }

        $stmt = $pdo->prepare('SELECT * FROM backgrounds WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $bg = $stmt->fetch();
        if (!$bg) {
            json_error('背景不存在', 404);
        }
        if ($bg['source_type'] === 'builtin') {
            json_error('内置动态背景预设不可删除', 403);
        }

        $pdo->prepare('DELETE FROM backgrounds WHERE id = ?')->execute([$id]);
        $fileDeleted = false;
        if (!empty($bg['file_path'])) {
            $fileDeleted = safe_delete_upload_file((string)$bg['file_path']);
        }

        if ((int)$bg['is_active'] === 1) {
            $pdo->exec("UPDATE backgrounds SET is_active = 1 WHERE media_url = 'preset:matrix'");
        }

        json_ok(['deleted' => true, 'id' => $id, 'file_deleted' => $fileDeleted]);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '背景库接口错误', 500);
}
