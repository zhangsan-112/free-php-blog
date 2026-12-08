<?php
declare(strict_types=1);

/**
 * 通用工具函数：JSON 响应、真实 MIME 校验、安全文件管理、目录体积与 Inode 统计
 */

function send_security_headers(): void
{
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
}

function json_ok($data = null, int $status = 200): void
{
    send_security_headers();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $json = (string)json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    record_traffic_bytes(0, strlen($json), !empty($_FILES) ? 'upload' : 'api');
    echo $json;
    exit;
}

function json_error(string $message, int $status = 400, string $code = 'ERROR', array $extra = []): void
{
    send_security_headers();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $payload = array_merge(['ok' => false, 'error' => $message, 'code' => $code], $extra);
    $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    record_traffic_bytes(0, strlen($json), 'api');
    echo $json;
    exit;
}

function get_json_body(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $cached = [];
        return $cached;
    }

    $decoded = json_decode($raw, true);
    $cached = is_array($decoded) ? $decoded : [];
    return $cached;
}

function max_upload_bytes(): int
{
    $cfg = app_config();
    $limit = (int)($cfg['limits']['max_upload_bytes'] ?? (8 * 1024 * 1024));
    return min($limit, 8 * 1024 * 1024);
}

function disk_quota_bytes(): int
{
    $cfg = app_config();
    return (int)($cfg['limits']['disk_quota_bytes'] ?? (5 * 1024 * 1024 * 1024));
}

function slugify(string $text): string
{
    $text = trim(mb_strtolower($text, 'UTF-8'));
    $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', $text);
    $slug = trim((string)$slug, '-');
    if ($slug === '' || mb_strlen($slug, 'UTF-8') > 120) {
        $slug = 'post-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
    }
    return $slug;
}

function is_safe_http_url(string $url): bool
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }
    $scheme = strtolower($parts['scheme']);
    return in_array($scheme, ['http', 'https'], true);
}

function is_safe_media_reference(string $url): bool
{
    $url = trim($url);
    if ($url === '') {
        return true;
    }
    if (strpos($url, 'uploads/') === 0 && strpos($url, '..') === false) {
        return true;
    }
    if (strpos($url, 'preset:') === 0) {
        return true;
    }
    return is_safe_http_url($url);
}

/**
 * 检测文件真实 MIME 类型（基于 fileinfo 魔数，不信任浏览器 Content-Type）
 */
function detect_real_mime(string $tmpPath): string
{
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        if (is_string($mime) && $mime !== '') {
            return strtolower(trim($mime));
        }
    }
    if (function_exists('mime_content_type')) {
        $mime = mime_content_type($tmpPath);
        if (is_string($mime) && $mime !== '') {
            return strtolower(trim($mime));
        }
    }
    return 'application/octet-stream';
}

/**
 * 校验并保存上传文件至 uploads/<subDir>/
 *
 * @param array  $file         $_FILES['xxx']
 * @param string $subDir       如 'attachments/202612' | 'backgrounds' | 'music'
 * @param array  $allowedMimes ['mime/type' => 'ext', ...]
 * @return array{relative_path:string,url:string,size:int,mime:string,original_name:string}
 */
function save_uploaded_file(array $file, string $subDir, array $allowedMimes, ?int $maxBytes = null): array
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => '文件超过服务器 php.ini 单文件大小限制',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单允许的最大体积',
            UPLOAD_ERR_PARTIAL    => '文件仅部分上传，请重试',
            UPLOAD_ERR_NO_FILE    => '未检测到上传文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时上传目录',
            UPLOAD_ERR_CANT_WRITE => '服务器磁盘写入失败',
        ];
        json_error($errMap[$err] ?? ('文件上传失败（错误码 ' . $err . '）'), 400, 'UPLOAD_ERROR');
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && !is_file($tmpPath))) {
        json_error('无效的上传临时文件', 400, 'UPLOAD_INVALID');
    }

    $size = (int)($file['size'] ?? filesize($tmpPath));
    $limit = $maxBytes ?? max_upload_bytes();
    if ($size <= 0) {
        json_error('上传文件为空', 400, 'FILE_EMPTY');
    }
    if ($size > $limit) {
        $mb = round($limit / (1024 * 1024), 1);
        json_error("文件体积超出 {$mb}MB 单文件上传限制，请压缩或改用外部直链 URL", 413, 'FILE_TOO_LARGE');
    }

    $mime = detect_real_mime($tmpPath);
    $origName = (string)($file['name'] ?? '');
    $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    // 部分 MP3 带特殊 ID3 头会被 finfo 识别为 application/octet-stream，做魔数二次核验
    if ($mime === 'application/octet-stream' && isset($allowedMimes['audio/mpeg']) && $origExt === 'mp3') {
        $head = file_get_contents($tmpPath, false, null, 0, 4);
        if ($head !== false && (substr($head, 0, 3) === 'ID3' || (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0))) {
            $mime = 'audio/mpeg';
        }
    }

    if (!isset($allowedMimes[$mime])) {
        json_error("不支持的文件类型（真实 MIME: {$mime}）", 415, 'MIME_NOT_ALLOWED');
    }

    $ext = $allowedMimes[$mime];
    $cleanSub = trim(str_replace(['\\', '..'], ['/', ''], $subDir), '/');
    $targetDir = app_root() . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanSub);

    if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        json_error('无法创建上传目录，请检查 uploads 目录权限', 500, 'MKDIR_FAILED');
    }

    $filename = date('Ymd_His_') . bin2hex(random_bytes(6)) . '.' . $ext;
    $destPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $destPath) : @rename($tmpPath, $destPath);
    if (!$moved) {
        json_error('保存上传文件失败', 500, 'MOVE_FAILED');
    }
    @chmod($destPath, 0644);

    $relative = 'uploads/' . $cleanSub . '/' . $filename;
    return [
        'relative_path' => $relative,
        'url'           => $relative,
        'size'          => $size,
        'mime'          => $mime,
        'original_name' => $origName,
    ];
}

/**
 * 仅允许安全删除 uploads/ 目录内部的物理文件（防止路径穿越）
 */
function safe_delete_upload_file(string $relativePath): bool
{
    $rel = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
    if ($rel === '' || strpos($rel, 'uploads/') !== 0 || strpos($rel, '..') !== false) {
        return false;
    }
    $base = realpath(app_root() . DIRECTORY_SEPARATOR . 'uploads');
    if ($base === false) {
        return false;
    }
    $full = realpath(app_root() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
    if ($full === false || !is_file($full)) {
        return false;
    }
    // 确保目标严格处于 uploads 目录内且不删除 .htaccess/.gitkeep
    $bn = basename($full);
    if ($bn === '.htaccess' || $bn === '.gitkeep') {
        return false;
    }
    if (stripos($full, $base . DIRECTORY_SEPARATOR) !== 0) {
        return false;
    }
    return @unlink($full);
}

/**
 * 递归统计目录字节数与文件数（Inodes）
 * @return array{bytes:int,files:int}
 */
function dir_stats(string $absPath, bool $excludeDotMeta = true): array
{
    $bytes = 0;
    $files = 0;
    if (!is_dir($absPath)) {
        return ['bytes' => 0, 'files' => 0];
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $name = $fileInfo->getFilename();
        if ($excludeDotMeta && ($name === '.gitkeep' || $name === '.htaccess')) {
            continue;
        }
        $files++;
        $sz = $fileInfo->getSize();
        if ($sz > 0) {
            $bytes += $sz;
        }
    }

    return ['bytes' => $bytes, 'files' => $files];
}

/**
 * 列出 uploads 下所有业务文件（不含 .htaccess 与 .gitkeep），返回相对路径及大小
 * @return array<int, array{path:string,size:int,mtime:int}>
 */
function list_upload_files(): array
{
    $root = app_root();
    $uploadsAbs = $root . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($uploadsAbs)) {
        return [];
    }

    $items = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($uploadsAbs, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    $rootNorm = str_replace('\\', '/', rtrim($root, '\\/')) . '/';
    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $bn = $fileInfo->getFilename();
        if ($bn === '.gitkeep' || $bn === '.htaccess') {
            continue;
        }
        $fullNorm = str_replace('\\', '/', $fileInfo->getPathname());
        if (stripos($fullNorm, $rootNorm) === 0) {
            $rel = substr($fullNorm, strlen($rootNorm));
            $items[] = [
                'path'  => $rel,
                'size'  => (int)$fileInfo->getSize(),
                'mtime' => (int)$fileInfo->getMTime(),
            ];
        }
    }
    return $items;
}

/**
 * 查询 MySQL 当前数据库占用字节数（兼容 SQLite 测试模式）
 */
function database_size_bytes(): int
{
    $pdo = db();
    $driver = db_driver();
    if ($driver === 'sqlite') {
        $cfg = app_config();
        $path = (string)($cfg['db']['sqlite_path'] ?? '');
        return ($path !== '' && is_file($path)) ? (int)filesize($path) : 0;
    }

    try {
        $stmt = $pdo->query(
            'SELECT COALESCE(SUM(data_length + index_length), 0) AS db_bytes
             FROM information_schema.tables
             WHERE table_schema = DATABASE()'
        );
        $row = $stmt->fetch();
        return (int)($row['db_bytes'] ?? 0);
    } catch (Throwable $e) {
        // 某些受限免费主机关闭 information_schema 统计时降级用 SHOW TABLE STATUS
        try {
            $stmt = $pdo->query('SHOW TABLE STATUS');
            $total = 0;
            foreach ($stmt->fetchAll() as $r) {
                $total += (int)($r['Data_length'] ?? 0) + (int)($r['Index_length'] ?? 0);
            }
            return $total;
        } catch (Throwable $e2) {
            return 0;
        }
    }
}

/**
 * 读取所有 site_settings 为键值数组
 */
function get_all_settings(): array
{
    $stmt = db()->query('SELECT setting_key, setting_value FROM site_settings');
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[$row['setting_key']] = $row['setting_value'];
    }
    return $map;
}

function upsert_setting(string $key, string $value): void
{
    $pdo = db();
    if (db_driver() === 'sqlite') {
        $stmt = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value, updated_at)
             VALUES (?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$key, $value]);
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value, updated_at)
         VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
    );
    $stmt->execute([$key, $value]);
}

function traffic_quota_bytes(): int
{
    $cfg = app_config();
    $defaultQuota = (int)($cfg['limits']['traffic_quota_bytes'] ?? 0);
    try {
        $stmt = db()->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'traffic_quota_bytes' LIMIT 1");
        $stmt->execute();
        $raw = $stmt->fetchColumn();
        if ($raw !== false && $raw !== null && $raw !== '') {
            $val = (int)$raw;
            return $val >= 0 ? $val : 0;
        }
    } catch (Throwable $e) {
    }
    return $defaultQuota > 0 ? $defaultQuota : 0;
}

function empty_traffic_state(string $ym, int $quotaBytes, array $prevMonths = []): array
{
    return [
        'month'          => $ym,
        'quota_bytes'    => $quotaBytes,
        'baseline_bytes' => 0,
        'used_bytes'     => 0,
        'in_bytes'       => 0,
        'out_bytes'      => 0,
        'requests'       => 0,
        'buckets'        => ['page' => 0, 'api' => 0, 'upload' => 0, 'backup' => 0],
        'daily'          => [],
        'daily_hits'     => [],
        'prev_months'    => array_slice($prevMonths, 0, 6),
    ];
}

function load_traffic_state(): array
{
    $ym = date('Y-m');
    $quotaBytes = traffic_quota_bytes();
    $raw = '';
    try {
        $stmt = db()->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'traffic_monthly_v1' LIMIT 1");
        $stmt->execute();
        $raw = (string)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return empty_traffic_state($ym, $quotaBytes);
    }

    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded) || empty($decoded['month'])) {
        return empty_traffic_state($ym, $quotaBytes);
    }

    $prevMonths = is_array($decoded['prev_months'] ?? null) ? $decoded['prev_months'] : [];
    if ((string)$decoded['month'] !== $ym) {
        array_unshift($prevMonths, [
            'month'      => (string)$decoded['month'],
            'used_bytes' => (int)($decoded['used_bytes'] ?? 0) + (int)($decoded['baseline_bytes'] ?? 0),
            'requests'   => (int)($decoded['requests'] ?? 0),
        ]);
        return empty_traffic_state($ym, $quotaBytes, $prevMonths);
    }

    $decoded['quota_bytes'] = $quotaBytes;
    if (!is_array($decoded['buckets'] ?? null)) {
        $decoded['buckets'] = ['page' => 0, 'api' => 0, 'upload' => 0, 'backup' => 0];
    }
    if (!is_array($decoded['daily'] ?? null)) {
        $decoded['daily'] = [];
    }
    if (!is_array($decoded['daily_hits'] ?? null)) {
        $decoded['daily_hits'] = [];
    }
    $decoded['prev_months'] = array_slice($prevMonths, 0, 6);
    return $decoded;
}

function record_traffic_bytes(int $inBytes, int $outBytes, string $bucket = 'api'): void
{
    static $recorded = false;
    if ($recorded || !is_file(app_root() . DIRECTORY_SEPARATOR . 'config.php')) {
        return;
    }
    $recorded = true;

    try {
        $reqLen = $inBytes > 0 ? $inBytes : max(0, (int)($_SERVER['CONTENT_LENGTH'] ?? 0));
        $outLen = max(0, $outBytes);
        $delta = $reqLen + $outLen;
        if ($delta <= 0) {
            return;
        }

        $state = load_traffic_state();
        $today = date('Y-m-d');
        $bKey = in_array($bucket, ['page', 'api', 'upload', 'backup'], true) ? $bucket : 'api';

        $state['in_bytes'] = (int)($state['in_bytes'] ?? 0) + $reqLen;
        $state['out_bytes'] = (int)($state['out_bytes'] ?? 0) + $outLen;
        $state['used_bytes'] = (int)($state['used_bytes'] ?? 0) + $delta;
        $state['requests'] = (int)($state['requests'] ?? 0) + 1;
        $state['buckets'][$bKey] = (int)($state['buckets'][$bKey] ?? 0) + $delta;
        $state['daily'][$today] = (int)($state['daily'][$today] ?? 0) + $delta;
        $state['daily_hits'][$today] = (int)($state['daily_hits'][$today] ?? 0) + 1;

        if (count($state['daily']) > 35) {
            ksort($state['daily']);
            $state['daily'] = array_slice($state['daily'], -35, null, true);
        }
        if (count($state['daily_hits']) > 35) {
            ksort($state['daily_hits']);
            $state['daily_hits'] = array_slice($state['daily_hits'], -35, null, true);
        }

        upsert_setting('traffic_monthly_v1', (string)json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    } catch (Throwable $e) {
    }
}

function get_traffic_summary(): array
{
    $cfg = app_config();
    $state = load_traffic_state();
    $quota = max(0, (int)($state['quota_bytes'] ?? traffic_quota_bytes()));
    $unlimited = ($quota === 0);
    $measured = (int)($state['used_bytes'] ?? 0);
    $baseline = max(0, (int)($state['baseline_bytes'] ?? 0));
    $totalUsed = $measured + $baseline;
    $remaining = $unlimited ? null : max(0, $quota - $totalUsed);
    $percent = $unlimited ? 0.0 : round(min(100, ($totalUsed / $quota) * 100), 2);
    $todayKey = date('Y-m-d');
    $dailyHitsLimit = max(0, (int)($cfg['limits']['daily_hits_limit'] ?? 50000));

    $series = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $series[] = [
            'date'  => substr($d, 5),
            'bytes' => (int)($state['daily'][$d] ?? 0),
        ];
    }

    return [
        'month'            => (string)$state['month'],
        'unlimited'        => $unlimited,
        'quota_bytes'      => $quota,
        'measured_bytes'   => $measured,
        'baseline_bytes'   => $baseline,
        'used_bytes'       => $totalUsed,
        'remaining_bytes'  => $remaining,
        'usage_percent'    => $percent,
        'today_bytes'      => (int)($state['daily'][$todayKey] ?? 0),
        'today_hits'       => (int)($state['daily_hits'][$todayKey] ?? 0),
        'daily_hits_limit' => $dailyHitsLimit,
        'in_bytes'         => (int)($state['in_bytes'] ?? 0),
        'out_bytes'        => (int)($state['out_bytes'] ?? 0),
        'requests'         => (int)($state['requests'] ?? 0),
        'buckets'          => [
            'page'   => (int)($state['buckets']['page'] ?? 0),
            'api'    => (int)($state['buckets']['api'] ?? 0),
            'upload' => (int)($state['buckets']['upload'] ?? 0),
            'backup' => (int)($state['buckets']['backup'] ?? 0),
        ],
        'daily_series'     => $series,
        'prev_months'      => $state['prev_months'] ?? [],
    ];
}

function get_client_ip(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];
    foreach ($candidates as $ip) {
        $clean = trim((string)$ip);
        if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_IP)) {
            return $clean;
        }
    }
    return '0.0.0.0';
}
