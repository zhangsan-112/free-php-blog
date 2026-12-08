<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

function read_lrc_upload(?array $lrcFile, string $fallbackText = ''): string
{
    if ($lrcFile && (int)($lrcFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $tmp = (string)($lrcFile['tmp_name'] ?? '');
        $size = (int)($lrcFile['size'] ?? 0);
        if ($size > 512 * 1024) {
            json_error('LRC 歌词文件不能超过 512KB', 413);
        }
        $raw = file_get_contents($tmp);
        if ($raw !== false) {
            // 移除 UTF-8 BOM 并统一换行符
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
            if (!mb_check_encoding((string)$raw, 'UTF-8') && function_exists('mb_convert_encoding')) {
                $raw = mb_convert_encoding((string)$raw, 'UTF-8', 'GBK,GB18030,UTF-16,ISO-8859-1');
            }
            return str_replace(["\r\n", "\r"], "\n", trim((string)$raw));
        }
    }
    return str_replace(["\r\n", "\r"], "\n", trim($fallbackText));
}

try {
    $pdo = db();

    if ($method === 'GET') {
        $rows = $pdo->query('SELECT * FROM music_tracks ORDER BY sort_order ASC, id ASC')->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['duration_sec'] = (int)$r['duration_sec'];
            $r['file_size'] = (int)$r['file_size'];
            $r['sort_order'] = (int)$r['sort_order'];
            $r['has_lyrics'] = trim((string)($r['lrc_content'] ?? '')) !== '';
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
            if (empty($_FILES['audio'])) {
                json_error('请选择要上传的音频文件（支持 MP3/M4A/OGG，<= 8MB）', 422);
            }

            $allowedAudio = [
                'audio/mpeg'       => 'mp3',
                'audio/mp3'        => 'mp3',
                'audio/mp4'        => 'm4a',
                'audio/x-m4a'      => 'm4a',
                'audio/aac'        => 'm4a',
                'video/mp4'        => 'm4a', // 部分 M4A 文件被 finfo 识别为 video/mp4
                'audio/ogg'        => 'ogg',
                'application/ogg'  => 'ogg',
            ];
            $savedAudio = save_uploaded_file($_FILES['audio'], 'music', $allowedAudio, max_upload_bytes());

            // 可选封面图
            $coverUrl = '';
            $coverPath = '';
            if (!empty($_FILES['cover']) && (int)($_FILES['cover']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $allowedImg = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                $savedCover = save_uploaded_file($_FILES['cover'], 'music', $allowedImg, 2 * 1024 * 1024);
                $coverUrl = $savedCover['url'];
                $coverPath = $savedCover['relative_path'];
            }

            $lrcText = read_lrc_upload($_FILES['lrc'] ?? null, (string)($_POST['lrc_content'] ?? ''));
            $origTitle = pathinfo($savedAudio['original_name'], PATHINFO_FILENAME) ?: 'Untitled Track';
            $title = trim((string)($_POST['title'] ?? '')) ?: $origTitle;
            $artist = trim((string)($_POST['artist'] ?? '')) ?: 'Unknown Artist';
            $duration = max(0, (int)($_POST['duration_sec'] ?? 0));

            $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM music_tracks')->fetchColumn();
            $stmt = $pdo->prepare(
                "INSERT INTO music_tracks
                 (title, artist, source_type, audio_url, audio_path, cover_url, cover_path, lrc_content, duration_sec, file_size, mime_type, sort_order)
                 VALUES (?, ?, 'local', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                mb_substr($title, 0, 120, 'UTF-8'),
                mb_substr($artist, 0, 120, 'UTF-8'),
                $savedAudio['url'],
                $savedAudio['relative_path'],
                $coverUrl,
                $coverPath,
                $lrcText,
                $duration,
                $savedAudio['size'],
                $savedAudio['mime'],
                $maxSort + 1,
            ]);
            $id = (int)$pdo->lastInsertId();

            json_ok([
                'id'          => $id,
                'title'       => $title,
                'artist'      => $artist,
                'source_type' => 'local',
                'audio_url'   => $savedAudio['url'],
                'cover_url'   => $coverUrl,
                'has_lyrics'  => $lrcText !== '',
                'file_size'   => $savedAudio['size'],
            ], 201);
        }

        if ($action === 'add_url') {
            $title = trim((string)($body['title'] ?? ''));
            $artist = trim((string)($body['artist'] ?? 'Unknown Artist'));
            $audioUrl = trim((string)($body['audio_url'] ?? ''));
            $coverUrl = trim((string)($body['cover_url'] ?? ''));
            $lrcText = str_replace(["\r\n", "\r"], "\n", trim((string)($body['lrc_content'] ?? '')));
            $duration = max(0, (int)($body['duration_sec'] ?? 0));

            if ($title === '') {
                json_error('请输入歌曲名称', 422);
            }
            if (!is_safe_http_url($audioUrl)) {
                json_error('请输入合法的 http:// 或 https:// 外部音频直链 URL', 422);
            }
            if ($coverUrl !== '' && !is_safe_media_reference($coverUrl)) {
                json_error('封面图地址无效', 422);
            }

            $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM music_tracks')->fetchColumn();
            $stmt = $pdo->prepare(
                "INSERT INTO music_tracks
                 (title, artist, source_type, audio_url, audio_path, cover_url, cover_path, lrc_content, duration_sec, file_size, mime_type, sort_order)
                 VALUES (?, ?, 'url', ?, '', ?, '', ?, ?, 0, '', ?)"
            );
            $stmt->execute([
                mb_substr($title, 0, 120, 'UTF-8'),
                mb_substr($artist ?: 'Unknown Artist', 0, 120, 'UTF-8'),
                $audioUrl,
                $coverUrl,
                $lrcText,
                $duration,
                $maxSort + 1,
            ]);
            $id = (int)$pdo->lastInsertId();

            json_ok(['id' => $id, 'title' => $title, 'source_type' => 'url', 'audio_url' => $audioUrl], 201);
        }

        if ($action === 'update') {
            $id = (int)($body['id'] ?? 0);
            if ($id <= 0) {
                json_error('缺少歌曲 ID', 422);
            }
            $title = trim((string)($body['title'] ?? ''));
            $artist = trim((string)($body['artist'] ?? ''));
            $lrc = str_replace(["\r\n", "\r"], "\n", trim((string)($body['lrc_content'] ?? '')));
            $duration = max(0, (int)($body['duration_sec'] ?? 0));

            if ($title === '') {
                json_error('歌名不能为空', 422);
            }

            $stmt = $pdo->prepare('UPDATE music_tracks SET title = ?, artist = ?, lrc_content = ?, duration_sec = ? WHERE id = ?');
            $stmt->execute([
                mb_substr($title, 0, 120, 'UTF-8'),
                mb_substr($artist ?: 'Unknown Artist', 0, 120, 'UTF-8'),
                $lrc,
                $duration,
                $id,
            ]);
            json_ok(['updated' => true, 'id' => $id]);
        }

        if ($action === 'reorder') {
            $ids = $body['ids'] ?? [];
            if (!is_array($ids) || empty($ids)) {
                json_error('排序 ID 列表不能为空', 422);
            }

            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('UPDATE music_tracks SET sort_order = ? WHERE id = ?');
                foreach (array_values($ids) as $idx => $tid) {
                    $stmt->execute([$idx + 1, (int)$tid]);
                }
                $pdo->commit();
            } catch (Throwable $txErr) {
                $pdo->rollBack();
                throw $txErr;
            }
            json_ok(['reordered' => true, 'count' => count($ids)]);
        }

        json_error('未知音乐库操作', 400);
    }

    if ($method === 'DELETE') {
        require_admin(true);
        $body = get_json_body();
        $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
        if ($id <= 0) {
            json_error('缺少歌曲 ID', 422);
        }

        $stmt = $pdo->prepare('SELECT * FROM music_tracks WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $track = $stmt->fetch();
        if (!$track) {
            json_error('歌曲不存在', 404);
        }

        $pdo->prepare('DELETE FROM music_tracks WHERE id = ?')->execute([$id]);
        $audioDeleted = !empty($track['audio_path']) ? safe_delete_upload_file((string)$track['audio_path']) : false;
        $coverDeleted = !empty($track['cover_path']) ? safe_delete_upload_file((string)$track['cover_path']) : false;

        json_ok([
            'deleted'       => true,
            'id'            => $id,
            'audio_deleted' => $audioDeleted,
            'cover_deleted' => $coverDeleted,
        ]);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '音乐库接口错误', 500);
}
