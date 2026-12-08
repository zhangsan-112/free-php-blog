<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

start_secure_session();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

try {
    $pdo = db();

    if ($method === 'GET' && ($action === '' || $action === 'me')) {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $admin = current_admin();
        json_ok([
            'authenticated'     => $admin !== null,
            'user'              => $admin,
            'csrf_token'        => csrf_token(),
            'needs_setup'       => $count === 0,
            'single_admin_only' => true,
            'admin_count'       => $count,
        ]);
    }

    if ($method === 'POST') {
        $body = get_json_body();
        if ($action === '') {
            $action = (string)($body['action'] ?? '');
        }

        // 首次初始化唯一管理员账号（严格单用户模式：仅 users 表为空且密钥匹配 config.php backup_token 时允许）
        if ($action === 'setup') {
            $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($count > 0) {
                json_error('系统已锁定为唯一管理员模式，禁止重复初始化或新增其他用户', 403, 'ALREADY_INITIALIZED');
            }

            $setupSecret = trim((string)($body['setup_secret'] ?? ''));
            if (!verify_backup_token_string($setupSecret)) {
                json_error('初始化密钥校验失败，请核对 config.php 中的 backup_token（至少24位且不能为默认占位符）', 403, 'INVALID_SETUP_SECRET');
            }

            $username = trim((string)($body['username'] ?? ''));
            $password = (string)($body['password'] ?? '');
            $displayName = trim((string)($body['display_name'] ?? 'Cheser'));

            if (!preg_match('/^[a-zA-Z0-9_\-]{3,40}$/', $username)) {
                json_error('用户名需为 3~40 位字母、数字、下划线或短横线', 422);
            }
            if (strlen($password) < 8) {
                json_error('管理员密码长度至少需要 8 位', 422);
            }
            if ($displayName === '') {
                $displayName = $username;
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare(
                'INSERT INTO users (username, password_hash, display_name, status_text) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$username, $hash, mb_substr($displayName, 0, 80, 'UTF-8'), 'ONLINE']);
            $uid = (int)$pdo->lastInsertId();

            upsert_setting('owner_name', mb_substr($displayName, 0, 80, 'UTF-8'));

            session_regenerate_id(true);
            $_SESSION['admin_user_id'] = $uid;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            json_ok([
                'authenticated' => true,
                'user'          => current_admin(),
                'csrf_token'    => $_SESSION['csrf_token'],
            ], 201);
        }

        if ($action === 'login') {
            check_login_rate_limit();

            $username = trim((string)($body['username'] ?? ''));
            $password = (string)($body['password'] ?? '');
            if ($username === '' || $password === '') {
                json_error('请输入用户名和密码', 422);
            }

            // 严格单管理员模式：只校验系统唯一根管理员账号，禁止任何多用户登录
            $user = $pdo->query('SELECT id, username, password_hash, display_name, avatar_url, bio, status_text FROM users ORDER BY id ASC LIMIT 1')->fetch();

            if (!$user || !hash_equals((string)$user['username'], $username) || !password_verify($password, (string)$user['password_hash'])) {
                record_login_failure();
                json_error('用户名或密码错误（后台仅限唯一管理员登录）', 401, 'INVALID_CREDENTIALS');
            }

            clear_login_failures();
            session_regenerate_id(true);
            $_SESSION['admin_user_id'] = (int)$user['id'];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            unset($user['password_hash']);
            json_ok([
                'authenticated' => true,
                'user'          => $user,
                'csrf_token'    => $_SESSION['csrf_token'],
            ]);
        }

        if ($action === 'logout') {
            require_admin(true);
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
            }
            session_destroy();
            json_ok(['authenticated' => false]);
        }

        if ($action === 'change_password') {
            $admin = require_admin(true);
            $oldPwd = (string)($body['old_password'] ?? '');
            $newPwd = (string)($body['new_password'] ?? '');
            if (strlen($newPwd) < 8) {
                json_error('新密码长度至少为 8 位', 422);
            }

            $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([(int)$admin['id']]);
            $hash = (string)$stmt->fetchColumn();
            if (!password_verify($oldPwd, $hash)) {
                json_error('原密码不正确', 403);
            }

            $newHash = password_hash($newPwd, PASSWORD_DEFAULT);
            $up = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $up->execute([$newHash, (int)$admin['id']]);
            json_ok(['updated' => true]);
        }
    }

    json_error('不支持的请求方法或操作', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '认证服务内部错误', 500);
}
