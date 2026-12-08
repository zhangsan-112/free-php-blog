<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

/**
 * 收集数据库中所有被引用的 uploads/... 相对路径
 * @return array<string, bool>
 */
function collect_referenced_upload_paths(PDO $pdo): array
{
    $refs = [];
    $addFromText = static function (?string $text) use (&$refs): void {
        if ($text === null || $text === '') {
            return;
        }
        $norm = str_replace('\\', '/', $text);
        if (preg_match_all('#uploads/[a-zA-Z0-9_\-./]+#', $norm, $matches)) {
            foreach ($matches[0] as $m) {
                $clean = rtrim($m, '.,);"\'<>');
                if (strpos($clean, '..') === false) {
                    $refs[$clean] = true;
                }
            }
        }
    };

    foreach ($pdo->query('SELECT cover_url, content_md FROM posts')->fetchAll() as $p) {
        $addFromText($p['cover_url']);
        $addFromText($p['content_md']);
    }
    foreach ($pdo->query('SELECT file_path, media_url, thumb_url FROM backgrounds')->fetchAll() as $b) {
        $addFromText($b['file_path']);
        $addFromText($b['media_url']);
        $addFromText($b['thumb_url']);
    }
    foreach ($pdo->query('SELECT audio_path, audio_url, cover_path, cover_url FROM music_tracks')->fetchAll() as $m) {
        $addFromText($m['audio_path']);
        $addFromText($m['audio_url']);
        $addFromText($m['cover_path']);
        $addFromText($m['cover_url']);
    }
    foreach ($pdo->query('SELECT avatar_url FROM users')->fetchAll() as $u) {
        $addFromText($u['avatar_url']);
    }
    foreach ($pdo->query('SELECT setting_value FROM site_settings')->fetchAll() as $s) {
        $addFromText($s['setting_value']);
    }

    return $refs;
}

function find_orphan_upload_files(PDO $pdo): array
{
    $refs = collect_referenced_upload_paths($pdo);
    $allFiles = list_upload_files();
    $orphans = [];
    foreach ($allFiles as $f) {
        if (!isset($refs[$f['path']])) {
            $orphans[] = $f;
        }
    }
    return $orphans;
}

try {
    $pdo = db();

    if ($method === 'GET') {
        require_admin(false);
        $root = app_root();
        $uploadsBase = $root . DIRECTORY_SEPARATOR . 'uploads';

        $attachments = dir_stats($uploadsBase . DIRECTORY_SEPARATOR . 'attachments');
        $backgrounds = dir_stats($uploadsBase . DIRECTORY_SEPARATOR . 'backgrounds');
        $music       = dir_stats($uploadsBase . DIRECTORY_SEPARATOR . 'music');
        $allHtdocs   = dir_stats($root, false);
        $dbBytes     = database_size_bytes();

        $uploadsBytes = $attachments['bytes'] + $backgrounds['bytes'] + $music['bytes'];
        $codeBytes    = max(0, $allHtdocs['bytes'] - $uploadsBytes);
        $totalUsed    = $allHtdocs['bytes'] + $dbBytes;
        $quota        = disk_quota_bytes();
        $percent      = $quota > 0 ? round(min(100, ($totalUsed / $quota) * 100), 2) : 0.0;

        $orphans = find_orphan_upload_files($pdo);
        $orphanBytes = 0;
        foreach ($orphans as $o) {
            $orphanBytes += $o['size'];
        }

        $settings = get_all_settings();
        $logs = $pdo->query('SELECT id, trigger_type, filename, file_size, status, checksum_sha256, note, created_at FROM backup_logs ORDER BY id DESC LIMIT 10')->fetchAll();
        foreach ($logs as &$l) {
            $l['id'] = (int)$l['id'];
            $l['file_size'] = (int)$l['file_size'];
        }
        unset($l);

        json_ok([
            'quota_bytes'      => $quota,
            'total_used_bytes' => $totalUsed,
            'usage_percent'    => $percent,
            'total_inodes'     => $allHtdocs['files'],
            'breakdown'        => [
                'attachments' => $attachments,
                'backgrounds' => $backgrounds,
                'music'       => $music,
                'database'    => ['bytes' => $dbBytes],
                'code'        => ['bytes' => $codeBytes],
            ],
            'orphans'          => [
                'count' => count($orphans),
                'bytes' => $orphanBytes,
                'items' => array_slice($orphans, 0, 200),
            ],
            'auto_backup'      => [
                'enabled'        => ($settings['auto_backup_enabled'] ?? '1') === '1',
                'schedule_label' => $settings['backup_schedule_label'] ?? '每月1日 03:00',
                'last_backup'    => $logs[0] ?? null,
                'recent_logs'    => $logs,
            ],
            'traffic'          => get_traffic_summary(),
        ]);
    }

    if ($method === 'POST') {
        require_admin(true);
        $body = get_json_body();
        if ($action === '') {
            $action = (string)($body['action'] ?? '');
        }

        if ($action === 'cleanup_orphans') {
            $orphans = find_orphan_upload_files($pdo);
            $deletedFiles = [];
            $freedBytes = 0;

            foreach ($orphans as $o) {
                if (safe_delete_upload_file($o['path'])) {
                    $deletedFiles[] = $o['path'];
                    $freedBytes += (int)$o['size'];
                }
            }

            json_ok([
                'deleted_count' => count($deletedFiles),
                'freed_bytes'   => $freedBytes,
                'deleted_files' => $deletedFiles,
            ]);
        }

        if ($action === 'update_traffic_config') {
            $quotaGb = isset($body['quota_gb']) ? (float)$body['quota_gb'] : 0.0;
            if ($quotaGb >= 1 && $quotaGb <= 102400) {
                $bytes = (int)round($quotaGb * 1024 * 1024 * 1024);
                upsert_setting('traffic_quota_bytes', (string)$bytes);
            }

            $state = load_traffic_state();
            if (!empty($body['reset_month'])) {
                $state = empty_traffic_state(date('Y-m'), traffic_quota_bytes(), $state['prev_months'] ?? []);
            } elseif (isset($body['baseline_mb'])) {
                $baseMb = max(0.0, (float)$body['baseline_mb']);
                $state['baseline_bytes'] = (int)round($baseMb * 1024 * 1024);
            }
            upsert_setting('traffic_monthly_v1', (string)json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            json_ok(['traffic' => get_traffic_summary()]);
        }

        json_error('未知空间管理操作', 400);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '空间监控接口错误', 500);
}
