<?php
declare(strict_types=1);

/**
 * 配置加载与 PDO 单例数据库连接（严格使用预处理，防 SQL 注入）
 */

function app_root(): string
{
    return dirname(__DIR__);
}

function app_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }

    $configFile = app_root() . DIRECTORY_SEPARATOR . 'config.php';
    if (!is_file($configFile)) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'    => false,
            'error' => '系统尚未配置：请将 htdocs/config.example.php 复制为 htdocs/config.php 并填写数据库与安全密钥。',
            'code'  => 'CONFIG_MISSING',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $loaded = require $configFile;
    if (!is_array($loaded)) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'config.php 格式无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tz = $loaded['site']['timezone'] ?? 'Asia/Shanghai';
    @date_default_timezone_set($tz);

    $cfg = $loaded;
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = app_config();
    $dbCfg = $cfg['db'] ?? [];
    $driver = (string)($dbCfg['driver'] ?? 'mysql');

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        if ($driver === 'sqlite' && !empty($dbCfg['sqlite_path'])) {
            $pdo = new PDO('sqlite:' . $dbCfg['sqlite_path'], null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            return $pdo;
        }

        $host    = (string)($dbCfg['host'] ?? '127.0.0.1');
        $port    = (int)($dbCfg['port'] ?? 3306);
        $name    = (string)($dbCfg['name'] ?? '');
        $user    = (string)($dbCfg['user'] ?? '');
        $pass    = (string)($dbCfg['pass'] ?? '');
        $charset = (string)($dbCfg['charset'] ?? 'utf8mb4');

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
        $pdo = new PDO($dsn, $user, $pass, $options);
        return $pdo;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        $msg = !empty($cfg['site']['debug'])
            ? ('数据库连接失败: ' . $e->getMessage())
            : '数据库连接失败，请检查 config.php 中的 MySQL 凭据。';
        echo json_encode(['ok' => false, 'error' => $msg, 'code' => 'DB_CONNECT_ERROR'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function db_driver(): string
{
    return (string)db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}
