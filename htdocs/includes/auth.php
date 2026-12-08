<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * 会话安全、CSRF 校验、管理员鉴权与 BACKUP_TOKEN 校验
 */

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return ((int)($_SERVER['SERVER_PORT'] ?? 80)) === 443;
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $cfg = app_config();
    $sec = $cfg['security'] ?? [];
    $sessionName = (string)($sec['session_name'] ?? 'CYBERBLOG_SESSID');
    $cookieSecure = $sec['cookie_secure'];
    if ($cookieSecure === null) {
        $cookieSecure = is_https_request();
    }

    session_name($sessionName);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => (bool)$cookieSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    @ini_set('session.use_strict_mode', '1');
    session_start();

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function csrf_token(): string
{
    start_secure_session();
    return (string)$_SESSION['csrf_token'];
}

function verify_csrf_token(): void
{
    start_secure_session();
    $expected = (string)($_SESSION['csrf_token'] ?? '');
    $provided = '';

    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $provided = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
    } elseif (!empty($_POST['csrf_token'])) {
        $provided = (string)$_POST['csrf_token'];
    } else {
        $body = get_json_body();
        if (isset($body['csrf_token']) && is_string($body['csrf_token'])) {
            $provided = $body['csrf_token'];
        }
    }

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        json_error('CSRF Token 校验失败，请刷新页面后重试', 403, 'CSRF_INVALID');
    }
}

function current_admin(): ?array
{
    start_secure_session();
    $uid = (int)($_SESSION['admin_user_id'] ?? 0);
    if ($uid <= 0) {
        return null;
    }

    // 单管理员模式：仅允许系统首位根管理员（最小 id）通过后台鉴权
    $user = db()->query('SELECT id, username, display_name, avatar_url, bio, status_text FROM users ORDER BY id ASC LIMIT 1')->fetch();
    if (!$user || (int)$user['id'] !== $uid) {
        unset($_SESSION['admin_user_id']);
        return null;
    }
    return $user;
}

function is_admin_logged_in(): bool
{
    return current_admin() !== null;
}

function require_admin(bool $requireCsrf = true): array
{
    $admin = current_admin();
    if ($admin === null) {
        json_error('未登录或登录已过期，请重新登录管理后台', 401, 'UNAUTHORIZED');
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requireCsrf && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        verify_csrf_token();
    }
    return $admin;
}

function get_configured_backup_token(): string
{
    $cfg = app_config();
    $token = trim((string)($cfg['security']['backup_token'] ?? ''));
    if ($token === '' || strlen($token) < 24 || stripos($token, 'REPLACE_WITH_') !== false) {
        return '';
    }
    return $token;
}

function extract_request_backup_token(): string
{
    $candidates = [
        $_SERVER['HTTP_X_BACKUP_TOKEN'] ?? '',
        $_SERVER['REDIRECT_HTTP_X_BACKUP_TOKEN'] ?? '',
    ];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === 'x-backup-token') {
                $candidates[] = (string)$v;
            }
        }
    }
    // 兼容部分免费主机剥离自定义 Header 的场景：支持 Authorization: Bearer <token>
    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($authHeader, 'Bearer ') === 0) {
        $candidates[] = trim(substr($authHeader, 7));
    }

    foreach ($candidates as $c) {
        $c = trim((string)$c);
        if ($c !== '') {
            return $c;
        }
    }
    return '';
}

function verify_backup_token_string(string $provided): bool
{
    $expected = get_configured_backup_token();
    if ($expected === '' || $provided === '') {
        return false;
    }
    return hash_equals($expected, $provided);
}

function has_valid_backup_token(): bool
{
    return verify_backup_token_string(extract_request_backup_token());
}

function check_login_rate_limit(): void
{
    start_secure_session();
    $cfg = app_config();
    $maxFails = (int)($cfg['limits']['login_max_fails'] ?? 8);
    $now = time();
    $window = 900; // 15 分钟

    $fails = $_SESSION['login_fails'] ?? [];
    if (!is_array($fails)) {
        $fails = [];
    }
    $fails = array_values(array_filter($fails, static fn($ts) => is_int($ts) && ($now - $ts) < $window));
    $_SESSION['login_fails'] = $fails;

    if (count($fails) >= $maxFails) {
        json_error('登录失败次数过多，请 15 分钟后再试', 429, 'RATE_LIMITED');
    }
}

function record_login_failure(): void
{
    start_secure_session();
    $fails = $_SESSION['login_fails'] ?? [];
    if (!is_array($fails)) {
        $fails = [];
    }
    $fails[] = time();
    $_SESSION['login_fails'] = $fails;
}

function clear_login_failures(): void
{
    start_secure_session();
    unset($_SESSION['login_fails']);
}
