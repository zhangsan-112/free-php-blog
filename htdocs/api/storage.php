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

function ensure_traffic_tables(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `traffic_daily` (
          `visit_date` DATE NOT NULL,
          `pv` INT UNSIGNED NOT NULL DEFAULT 0,
          `uv` INT UNSIGNED NOT NULL DEFAULT 0,
          PRIMARY KEY (`visit_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `traffic_visitors` (
          `visit_date` DATE NOT NULL,
          `ip_hash` CHAR(64) NOT NULL,
          PRIMARY KEY (`visit_date`, `ip_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `traffic_logs` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `route` VARCHAR(180) NOT NULL DEFAULT '/',
          `page_label` VARCHAR(120) NOT NULL DEFAULT '首页',
          `device_type` VARCHAR(24) NOT NULL DEFAULT 'Desktop',
          `referer_host` VARCHAR(120) NOT NULL DEFAULT '直接访问',
          `ip_hash` CHAR(16) NOT NULL DEFAULT '',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_traffic_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

function classify_visitor_device(string $ua): string
{
    $low = strtolower($ua);
    if ($low === '' || preg_match('/bot|spider|crawl|slurp|curl|wget|python-requests|go-http-client/i', $low)) {
        return 'Bot';
    }
    if (preg_match('/ipad|tablet|playbook|silk/i', $low) || (strpos($low, 'android') !== false && strpos($low, 'mobile') === false)) {
        return 'Tablet';
    }
    if (preg_match('/mobi|iphone|ipod|android.*mobile|harmonyos|windows phone/i', $low)) {
        return 'Mobile';
    }
    return 'Desktop';
}

function extract_referer_host(string $ref): string
{
    $ref = trim($ref);
    if ($ref === '') {
        return '直接访问';
    }
    $host = (string)(parse_url($ref, PHP_URL_HOST) ?? '');
    if ($host === '') {
        return '直接访问';
    }
    $selfHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($selfHost !== '' && strcasecmp($host, preg_replace('/:\d+$/', '', $selfHost)) === 0) {
        return '站内跳转';
    }
    return mb_substr($host, 0, 120, 'UTF-8');
}

try {
    $pdo = db();

    if ($method === 'GET' && $action === 'traffic') {
        require_admin(false);
        ensure_traffic_tables($pdo);

        $days = max(7, min(30, (int)($_GET['days'] ?? 14)));
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $startDate = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));

        $stmt = $pdo->prepare('SELECT visit_date, pv, uv FROM traffic_daily WHERE visit_date >= ? ORDER BY visit_date ASC');
        $stmt->execute([$startDate]);
        $byDate = [];
        foreach ($stmt->fetchAll() as $row) {
            $byDate[$row['visit_date']] = ['pv' => (int)$row['pv'], 'uv' => (int)$row['uv']];
        }

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $series[] = [
                'date' => $d,
                'pv'   => $byDate[$d]['pv'] ?? 0,
                'uv'   => $byDate[$d]['uv'] ?? 0,
            ];
        }

        $todayRow = $pdo->prepare('SELECT pv, uv FROM traffic_daily WHERE visit_date = ? LIMIT 1');
        $todayRow->execute([$today]);
        $todayStats = $todayRow->fetch() ?: ['pv' => 0, 'uv' => 0];

        $yestRow = $pdo->prepare('SELECT pv, uv FROM traffic_daily WHERE visit_date = ? LIMIT 1');
        $yestRow->execute([$yesterday]);
        $yestStats = $yestRow->fetch() ?: ['pv' => 0, 'uv' => 0];

        $sumDaily = $pdo->query('SELECT COALESCE(SUM(pv), 0) AS total_pv, COALESCE(SUM(uv), 0) AS total_uv FROM traffic_daily')->fetch() ?: ['total_pv' => 0, 'total_uv' => 0];
        $postSum = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(views), 0) AS views FROM posts WHERE status = 'published'")->fetch() ?: ['cnt' => 0, 'views' => 0];
        $commentCnt = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE status = 'approved'")->fetchColumn();

        $topPosts = $pdo->query("SELECT id, title, slug, category, views, created_at FROM posts WHERE status = 'published' ORDER BY views DESC, id DESC LIMIT 5")->fetchAll();
        foreach ($topPosts as &$tp) {
            $tp['id'] = (int)$tp['id'];
            $tp['views'] = (int)$tp['views'];
        }
        unset($tp);

        $devices = $pdo->query('SELECT device_type, COUNT(*) AS cnt FROM traffic_logs GROUP BY device_type ORDER BY cnt DESC')->fetchAll();
        foreach ($devices as &$dv) {
            $dv['cnt'] = (int)$dv['cnt'];
        }
        unset($dv);

        $topRoutes = $pdo->query('SELECT route, page_label, COUNT(*) AS cnt FROM traffic_logs GROUP BY route, page_label ORDER BY cnt DESC LIMIT 6')->fetchAll();
        foreach ($topRoutes as &$tr) {
            $tr['cnt'] = (int)$tr['cnt'];
        }
        unset($tr);

        $recent = $pdo->query('SELECT id, route, page_label, device_type, referer_host, ip_hash, created_at FROM traffic_logs ORDER BY id DESC LIMIT 20')->fetchAll();
        foreach ($recent as &$rc) {
            $rc['id'] = (int)$rc['id'];
        }
        unset($rc);

        $settings = get_all_settings();
        $kgToday = 0;
        if (!empty($settings['kugou_lite_guard'])) {
            $g = json_decode((string)$settings['kugou_lite_guard'], true);
            if (is_array($g) && ($g['day'] ?? '') === $today) {
                $kgToday = (int)($g['today_play_calls'] ?? 0);
            }
        }

        json_ok([
            'days'       => $days,
            'today'      => ['pv' => (int)$todayStats['pv'], 'uv' => (int)$todayStats['uv']],
            'yesterday'  => ['pv' => (int)$yestStats['pv'], 'uv' => (int)$yestStats['uv']],
            'totals'     => [
                'pv'                => (int)$sumDaily['total_pv'],
                'uv'                => (int)$sumDaily['total_uv'],
                'post_views'        => (int)$postSum['views'],
                'published_posts'   => (int)$postSum['cnt'],
                'comments'          => $commentCnt,
                'kugou_today_calls' => $kgToday,
            ],
            'series'     => $series,
            'devices'    => $devices,
            'top_posts'  => $topPosts,
            'top_routes' => $topRoutes,
            'recent'     => $recent,
            'bandwidth'  => get_traffic_summary(),
        ]);
    }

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

    if ($method === 'POST' && $action === 'track') {
        ensure_traffic_tables($pdo);
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $device = classify_visitor_device($ua);
        if ($device === 'Bot') {
            json_ok(['tracked' => false, 'reason' => 'bot']);
        }

        $body = get_json_body();
        $route = trim((string)($body['route'] ?? '/'));
        if ($route === '') {
            $route = '/';
        }
        $route = mb_substr($route, 0, 180, 'UTF-8');

        $label = trim((string)($body['label'] ?? '首页'));
        $label = mb_substr($label !== '' ? $label : '首页', 0, 120, 'UTF-8');
        $refHost = extract_referer_host((string)($body['ref'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));

        $today = date('Y-m-d');
        $salt = (string)(app_config()['security']['ip_salt'] ?? 'cyberblog_traffic');
        $fullHash = hash('sha256', $salt . '|' . get_client_ip());

        $visStmt = $pdo->prepare('INSERT IGNORE INTO traffic_visitors (visit_date, ip_hash) VALUES (?, ?)');
        $visStmt->execute([$today, $fullHash]);
        $isNewUv = $visStmt->rowCount() > 0 ? 1 : 0;

        $dailyStmt = $pdo->prepare(
            'INSERT INTO traffic_daily (visit_date, pv, uv) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE pv = pv + 1, uv = uv + VALUES(uv)'
        );
        $dailyStmt->execute([$today, $isNewUv]);

        $logStmt = $pdo->prepare(
            'INSERT INTO traffic_logs (route, page_label, device_type, referer_host, ip_hash) VALUES (?, ?, ?, ?, ?)'
        );
        $logStmt->execute([$route, $label, $device, $refHost, substr($fullHash, 0, 12)]);

        // 自动精简历史流水与过期 UV 去重记录，防止免费主机数据库体积膨胀
        if (random_int(1, 25) === 1) {
            $cutoffId = (int)$pdo->query('SELECT id FROM traffic_logs ORDER BY id DESC LIMIT 1 OFFSET 300')->fetchColumn();
            if ($cutoffId > 0) {
                $pdo->prepare('DELETE FROM traffic_logs WHERE id <= ?')->execute([$cutoffId]);
            }
            $expireDate = date('Y-m-d', strtotime('-14 days'));
            $pdo->prepare('DELETE FROM traffic_visitors WHERE visit_date < ?')->execute([$expireDate]);
        }

        json_ok(['tracked' => true, 'new_uv' => (bool)$isNewUv]);
    }

    if ($method === 'POST') {
        require_admin(true);
        $body = get_json_body();
        if ($action === '') {
            $action = (string)($body['action'] ?? '');
        }

        if ($action === 'clear_traffic') {
            ensure_traffic_tables($pdo);
            $pdo->exec('TRUNCATE TABLE traffic_logs');
            json_ok(['cleared' => true]);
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
            if (!empty($body['unlimited'])) {
                upsert_setting('traffic_quota_bytes', '0');
            } elseif (isset($body['quota_gb'])) {
                $quotaGb = (float)$body['quota_gb'];
                if ($quotaGb <= 0) {
                    upsert_setting('traffic_quota_bytes', '0');
                } elseif ($quotaGb <= 102400) {
                    $bytes = (int)round($quotaGb * 1024 * 1024 * 1024);
                    upsert_setting('traffic_quota_bytes', (string)$bytes);
                }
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
