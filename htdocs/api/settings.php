<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $pdo = db();

    if ($method === 'GET') {
        $map = get_all_settings();

        $themeDefault = json_decode((string)($map['theme_default'] ?? '{}'), true);
        if (!is_array($themeDefault)) {
            $themeDefault = [];
        }
        $themeDefault = array_merge([
            'mode'    => 'dark',
            'accent'  => '#00FF66',
            'blur'    => 18,
            'opacity' => 78,
            'radius'  => 14,
            'bg_key'  => 'preset:matrix',
        ], $themeDefault);

        // 博主资料（优先读取 users 表首条管理员，若尚未初始化则回退 site_settings）
        $owner = $pdo->query('SELECT display_name, avatar_url, bio, status_text FROM users ORDER BY id ASC LIMIT 1')->fetch();
        $hasOwner = is_array($owner);
        $profile = [
            'display_name' => ($hasOwner && $owner['display_name'] !== '') ? $owner['display_name'] : ($map['owner_name'] ?? 'Cheser'),
            'avatar_url'   => ($hasOwner && $owner['avatar_url'] !== '') ? $owner['avatar_url'] : ($map['owner_avatar'] ?? ''),
            'bio'          => ($hasOwner && $owner['bio'] !== '') ? $owner['bio'] : ($map['site_subtitle'] ?? '技术 · 思考 · 生活 · 未来'),
            'status_text'  => ($hasOwner && $owner['status_text'] !== '') ? $owner['status_text'] : ($map['owner_status'] ?? 'ONLINE'),
        ];

        $postCount = (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE status = 'published'")->fetchColumn();
        $tagCount = (int)$pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn();
        $totalViews = (int)$pdo->query("SELECT COALESCE(SUM(views), 0) FROM posts WHERE status = 'published'")->fetchColumn();

        $launchDate = (string)($map['site_launch_date'] ?? '2024-12-01');
        $launchTs = strtotime($launchDate) ?: time();
        $runningDays = max(1, (int)floor((time() - $launchTs) / 86400));

        $activeBg = $pdo->query('SELECT * FROM backgrounds WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch();
        if (!$activeBg) {
            $activeBg = $pdo->query('SELECT * FROM backgrounds ORDER BY sort_order ASC, id ASC LIMIT 1')->fetch() ?: null;
        }

        $lastBackup = $pdo->query('SELECT id, trigger_type, filename, file_size, status, created_at FROM backup_logs ORDER BY id DESC LIMIT 1')->fetch() ?: null;

        json_ok([
            'site_title'            => $map['site_title'] ?? "Cheser's Blog",
            'terminal_prompt'       => $map['terminal_prompt'] ?? 'root@blog:~$ _',
            'site_subtitle'         => $map['site_subtitle'] ?? '技术 · 思考 · 生活 · 未来',
            'notice_text'           => $map['notice_text'] ?? '欢迎来到我的极客博客！一起探索技术的无限可能！',
            'site_launch_date'      => $launchDate,
            'about_md'              => $map['about_md'] ?? '',
            'theme_default'         => $themeDefault,
            'active_background'     => $activeBg,
            'profile'               => $profile,
            'stats'                 => [
                'post_count'   => $postCount,
                'tag_count'    => $tagCount,
                'running_days' => $runningDays,
                'total_views'  => $totalViews,
            ],
            'backup_status'         => [
                'enabled'        => ($map['auto_backup_enabled'] ?? '1') === '1',
                'schedule_label' => $map['backup_schedule_label'] ?? '每月1日 03:00',
                'last_backup'    => $lastBackup,
            ],
        ]);
    }

    if ($method === 'POST') {
        $admin = require_admin(true);
        $body = get_json_body();

        // 全站默认视觉配置保存（来自前台右侧抽屉“保存为全站默认”或后台 [02] 主题定制）
        if (isset($body['theme_default']) && is_array($body['theme_default'])) {
            $t = $body['theme_default'];
            $mode = ($t['mode'] ?? 'dark') === 'light' ? 'light' : 'dark';
            $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($t['accent'] ?? '')) ? strtoupper($t['accent']) : '#00FF66';
            $blur = max(0, min(40, (int)($t['blur'] ?? 18)));
            $opacity = max(25, min(98, (int)($t['opacity'] ?? 78)));
            $radius = max(0, min(32, (int)($t['radius'] ?? 14)));
            $bgKey = trim((string)($t['bg_key'] ?? 'preset:matrix'));
            if (!is_safe_media_reference($bgKey)) {
                $bgKey = 'preset:matrix';
            }

            $cleanTheme = [
                'mode'    => $mode,
                'accent'  => $accent,
                'blur'    => $blur,
                'opacity' => $opacity,
                'radius'  => $radius,
                'bg_key'  => $bgKey,
            ];
            upsert_setting('theme_default', json_encode($cleanTheme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // 如果传入了匹配的背景 URL/key，同步更新 backgrounds.is_active
            $bgStmt = $pdo->prepare('SELECT id FROM backgrounds WHERE media_url = ? LIMIT 1');
            $bgStmt->execute([$bgKey]);
            $bgId = (int)$bgStmt->fetchColumn();
            if ($bgId > 0) {
                $pdo->exec('UPDATE backgrounds SET is_active = 0');
                $pdo->prepare('UPDATE backgrounds SET is_active = 1 WHERE id = ?')->execute([$bgId]);
            }
        }

        $allowedTextKeys = [
            'site_title',
            'terminal_prompt',
            'site_subtitle',
            'notice_text',
            'site_launch_date',
            'about_md',
            'auto_backup_enabled',
            'backup_schedule_label',
        ];
        foreach ($allowedTextKeys as $k) {
            if (array_key_exists($k, $body)) {
                $val = is_bool($body[$k]) ? ($body[$k] ? '1' : '0') : trim((string)$body[$k]);
                upsert_setting($k, $val);
            }
        }

        // 同步更新管理员名片资料
        if (isset($body['profile']) && is_array($body['profile'])) {
            $p = $body['profile'];
            $displayName = trim((string)($p['display_name'] ?? $admin['display_name']));
            $avatarUrl = trim((string)($p['avatar_url'] ?? $admin['avatar_url']));
            $bio = trim((string)($p['bio'] ?? $admin['bio']));
            $statusText = trim((string)($p['status_text'] ?? $admin['status_text']));

            if (!is_safe_media_reference($avatarUrl)) {
                json_error('头像地址格式无效', 422);
            }

            $uStmt = $pdo->prepare('UPDATE users SET display_name = ?, avatar_url = ?, bio = ?, status_text = ? WHERE id = ?');
            $uStmt->execute([
                mb_substr($displayName ?: 'Cheser', 0, 80, 'UTF-8'),
                mb_substr($avatarUrl, 0, 255, 'UTF-8'),
                mb_substr($bio, 0, 255, 'UTF-8'),
                mb_substr($statusText ?: 'ONLINE', 0, 32, 'UTF-8'),
                (int)$admin['id'],
            ]);
            upsert_setting('owner_name', mb_substr($displayName ?: 'Cheser', 0, 80, 'UTF-8'));
            upsert_setting('owner_avatar', mb_substr($avatarUrl, 0, 255, 'UTF-8'));
            upsert_setting('owner_status', mb_substr($statusText ?: 'ONLINE', 0, 32, 'UTF-8'));
        }

        json_ok(['saved' => true]);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '站点配置接口错误', 500);
}
