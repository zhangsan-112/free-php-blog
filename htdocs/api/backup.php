<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

/**
 * 免 Shell 整站打包导出接口（适配禁用 exec()/mysqldump 的免费虚拟主机）
 * - 使用纯 PHP PDO 导出完整表结构与 INSERT 数据至临时 database.sql
 * - 使用 ZipArchive 将 database.sql + uploads/ + 核心站点代码打包为临时 ZIP 流式输出
 * - 通过 register_shutdown_function 强制销毁全部临时文件，确保服务端 0MB 残留
 */

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? 'export');

function dump_database_to_file(PDO $pdo, string $sqlPath): void
{
    $fh = fopen($sqlPath, 'wb');
    if ($fh === false) {
        throw new RuntimeException('无法创建临时 SQL 导出文件');
    }

    try {
        $driver = db_driver();
        fwrite($fh, "-- Free PHP Blog Full Database Backup\n");
        fwrite($fh, "-- Generated At: " . date('Y-m-d H:i:s T') . "\n");
        fwrite($fh, "-- Driver: {$driver}\n\n");

        if ($driver === 'mysql') {
            fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        } else {
            fwrite($fh, "PRAGMA foreign_keys = OFF;\n\n");
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        }

        foreach ($tables as $table) {
            $tableName = (string)$table;
            $safeTable = '`' . str_replace('`', '``', $tableName) . '`';

            fwrite($fh, "-- --------------------------------------------------------\n");
            fwrite($fh, "-- Table structure for {$safeTable}\n");
            fwrite($fh, "-- --------------------------------------------------------\n");
            fwrite($fh, "DROP TABLE IF EXISTS {$safeTable};\n");

            if ($driver === 'mysql') {
                $createRow = $pdo->query("SHOW CREATE TABLE {$safeTable}")->fetch(PDO::FETCH_NUM);
                $createSql = (string)($createRow[1] ?? '');
                fwrite($fh, $createSql . ";\n\n");
            } else {
                $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name = ?");
                $stmt->execute([$tableName]);
                $createSql = (string)$stmt->fetchColumn();
                fwrite($fh, $createSql . ";\n\n");
            }

            // 分批导出行数据，控制免费主机内存峰值
            $offset = 0;
            $batchSize = 200;
            while (true) {
                $rowsStmt = $pdo->query("SELECT * FROM {$safeTable} LIMIT {$batchSize} OFFSET {$offset}");
                $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
                if (empty($rows)) {
                    break;
                }

                $cols = array_keys($rows[0]);
                $colList = implode(', ', array_map(static fn($c) => '`' . str_replace('`', '``', (string)$c) . '`', $cols));

                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($cols as $c) {
                        $v = $row[$c];
                        if ($v === null) {
                            $vals[] = 'NULL';
                        } else {
                            $vals[] = $pdo->quote((string)$v);
                        }
                    }
                    fwrite($fh, "INSERT INTO {$safeTable} ({$colList}) VALUES (" . implode(', ', $vals) . ");\n");
                }
                fwrite($fh, "\n");

                if (count($rows) < $batchSize) {
                    break;
                }
                $offset += $batchSize;
            }
        }

        if ($driver === 'mysql') {
            fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } else {
            fwrite($fh, "PRAGMA foreign_keys = ON;\n");
        }
    } finally {
        fclose($fh);
    }
}

function add_dir_to_zip(ZipArchive $zip, string $absDir, string $zipPrefix, array $excludeFiles = []): void
{
    if (!is_dir($absDir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    $absNorm = str_replace('\\', '/', rtrim($absDir, '\\/')) . '/';
    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $fullPath = $fileInfo->getPathname();
        $fullNorm = str_replace('\\', '/', $fullPath);
        if (stripos($fullNorm, $absNorm) !== 0) {
            continue;
        }
        $rel = substr($fullNorm, strlen($absNorm));
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (in_array($ext, ['tmp', 'part', 'log'], true)) {
            continue;
        }
        $entryName = trim($zipPrefix, '/') . '/' . $rel;
        if (in_array($entryName, $excludeFiles, true)) {
            continue;
        }
        $zip->addFile($fullPath, $entryName);
    }
}

try {
    $pdo = db();

    // 1. 本地备份脚本在校验 ZIP 成功后回写校验状态（仅限 BACKUP_TOKEN）
    if ($action === 'verify_ack') {
        if ($method !== 'POST') {
            json_error('仅支持 POST', 405);
        }
        if (!has_valid_backup_token()) {
            json_error('BACKUP_TOKEN 校验失败', 403, 'INVALID_BACKUP_TOKEN');
        }

        $body = get_json_body();
        $logId = (int)($body['backup_id'] ?? 0);
        $rawStatus = (string)($body['status'] ?? 'verified');
        $status = in_array($rawStatus, ['verified', 'failed'], true) ? $rawStatus : 'verified';
        $sha256 = preg_match('/^[a-fA-F0-9]{64}$/', (string)($body['sha256'] ?? '')) ? strtolower((string)$body['sha256']) : '';
        $note = mb_substr(trim((string)($body['note'] ?? 'Windows 本地校验通过')), 0, 255, 'UTF-8');

        if ($logId > 0) {
            $stmt = $pdo->prepare('UPDATE backup_logs SET status = ?, checksum_sha256 = ?, note = ? WHERE id = ?');
            $stmt->execute([$status, $sha256, $note, $logId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO backup_logs (trigger_type, filename, file_size, status, checksum_sha256, note) VALUES ('auto_script', ?, ?, ?, ?, ?)");
            $stmt->execute([
                mb_substr(trim((string)($body['filename'] ?? 'local_verified.zip')), 0, 160, 'UTF-8'),
                max(0, (int)($body['file_size'] ?? 0)),
                $status,
                $sha256,
                $note,
            ]);
        }
        json_ok(['acknowledged' => true, 'status' => $status]);
    }

    // 2. 整站打包导出（支持两种合法鉴权：BACKUP_TOKEN 自动拉取 或 后台登录态 + CSRF 手动导出）
    $isTokenAuth = has_valid_backup_token();
    $triggerType = 'auto_script';

    if (!$isTokenAuth) {
        $admin = current_admin();
        if ($admin === null) {
            json_error('鉴权失败：请提供有效的 X-Backup-Token 或登录管理后台', 401, 'UNAUTHORIZED');
        }
        // 手动下载支持 POST Header/Body 或 GET query csrf_token（方便浏览器触发文件下载）
        $expectedCsrf = csrf_token();
        $providedCsrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '')));
        if ($providedCsrf === '' || !hash_equals($expectedCsrf, $providedCsrf)) {
            json_error('CSRF Token 校验失败', 403, 'CSRF_INVALID');
        }
        $triggerType = 'manual';
    }

    if (!class_exists('ZipArchive')) {
        json_error('当前 PHP 环境未启用 ZipArchive 扩展，无法打包 ZIP', 500, 'ZIP_EXTENSION_MISSING');
    }

    @set_time_limit(300);
    @ignore_user_abort(true);

    $tmpDir = sys_get_temp_dir();
    $tokenSuffix = date('Ymd_His_') . bin2hex(random_bytes(6));
    $tmpSql = $tmpDir . DIRECTORY_SEPARATOR . 'blog_db_' . $tokenSuffix . '.sql';
    $tmpZip = $tmpDir . DIRECTORY_SEPARATOR . 'blog_snap_' . $tokenSuffix . '.zip';

    // 强制绑定销毁逻辑：无论下载成功、异常退出还是客户端意外断连，请求结束瞬间立即删除全部临时文件（服务端 0MB 残留）
    $tempFilesToDestroy = [$tmpSql, $tmpZip];
    register_shutdown_function(static function () use (&$tempFilesToDestroy): void {
        foreach ($tempFilesToDestroy as $f) {
            if (is_string($f) && $f !== '' && is_file($f)) {
                @unlink($f);
            }
        }
    });

    // 步骤 1：纯 PHP PDO 导出数据库
    dump_database_to_file($pdo, $tmpSql);

    // 步骤 2：打包 database.sql + uploads/ + 核心站点源码
    $zip = new ZipArchive();
    $openRes = $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($openRes !== true) {
        throw new RuntimeException('无法创建临时 ZIP 压缩包（错误码: ' . $openRes . '）');
    }

    $zip->addFile($tmpSql, 'database.sql');

    $root = app_root();
    $includeConfig = !empty(app_config()['security']['backup_include_config']);

    $coreFiles = [
        '.htaccess',
        'index.php',
        'admin.php',
        'config.example.php',
        'install.sql',
    ];
    if ($includeConfig) {
        $coreFiles[] = 'config.php';
    }

    foreach ($coreFiles as $cf) {
        $abs = $root . DIRECTORY_SEPARATOR . $cf;
        if (is_file($abs)) {
            $zip->addFile($abs, 'htdocs/' . $cf);
        }
    }

    add_dir_to_zip($zip, $root . DIRECTORY_SEPARATOR . 'includes', 'htdocs/includes');
    add_dir_to_zip($zip, $root . DIRECTORY_SEPARATOR . 'api', 'htdocs/api');
    add_dir_to_zip($zip, $root . DIRECTORY_SEPARATOR . 'assets', 'htdocs/assets');
    add_dir_to_zip($zip, $root . DIRECTORY_SEPARATOR . 'uploads', 'htdocs/uploads');

    $zip->addFromString('backup_manifest.json', json_encode([
        'generated_at'    => date('c'),
        'trigger_type'    => $triggerType,
        'includes_config' => $includeConfig,
        'php_version'     => PHP_VERSION,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    $zip->close();

    // ZIP 已闭合，立即提前销毁临时 SQL 文件
    if (is_file($tmpSql)) {
        @unlink($tmpSql);
    }

    if (!is_file($tmpZip)) {
        throw new RuntimeException('临时备份包生成失败');
    }

    $zipSize = (int)filesize($tmpZip);
    $sha256 = hash_file('sha256', $tmpZip) ?: '';
    $downloadName = 'blog_backup_' . date('Ymd_His') . '.zip';

    // 写入备份审计日志
    $logStmt = $pdo->prepare(
        "INSERT INTO backup_logs (trigger_type, filename, file_size, status, checksum_sha256, note)
         VALUES (?, ?, ?, 'exported', ?, ?)"
    );
    $logStmt->execute([
        $triggerType,
        $downloadName,
        $zipSize,
        $sha256,
        $triggerType === 'manual' ? '后台手动打包下载' : '自动备份脚本拉取导出',
    ]);
    $backupLogId = (int)$pdo->lastInsertId();

    // 清空输出缓冲并分块流式传输
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    send_security_headers();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . $zipSize);
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Backup-Log-Id: ' . $backupLogId);
    header('X-Backup-Sha256: ' . $sha256);

    $sentBytes = 0;
    $stream = fopen($tmpZip, 'rb');
    if ($stream !== false) {
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                break;
            }
            $sentBytes += strlen($chunk);
            echo $chunk;
            flush();
            if (connection_aborted() !== 0) {
                break;
            }
        }
        fclose($stream);
    }
    record_traffic_bytes(0, $sentBytes, 'backup');

    // 流结束主动立即清理（shutdown 钩子作为二次双保险）
    if (is_file($tmpZip)) {
        @unlink($tmpZip);
    }
    exit;
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '整站备份导出失败', 500, 'BACKUP_FAILED');
}
