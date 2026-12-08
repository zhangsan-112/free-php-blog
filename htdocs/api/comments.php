<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $pdo = db();

    if ($method === 'GET') {
        $postId = (int)($_GET['post_id'] ?? 0);
        if ($postId <= 0) {
            json_error('缺少 post_id 参数', 422);
        }

        $isAdmin = is_admin_logged_in();
        $sql = $isAdmin
            ? 'SELECT id, post_id, author_name, content, status, created_at FROM comments WHERE post_id = ? ORDER BY created_at DESC'
            : "SELECT id, post_id, author_name, content, status, created_at FROM comments WHERE post_id = ? AND status = 'approved' ORDER BY created_at DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$postId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['post_id'] = (int)$r['post_id'];
        }
        unset($r);
        json_ok(['items' => $rows]);
    }

    if ($method === 'POST') {
        start_secure_session();
        $lastAt = (int)($_SESSION['last_comment_at'] ?? 0);
        if (time() - $lastAt < 8 && !is_admin_logged_in()) {
            json_error('评论太频繁，请稍候几秒再发', 429, 'COMMENT_COOLDOWN');
        }

        $body = get_json_body();
        $postId = (int)($body['post_id'] ?? 0);
        $author = trim((string)($body['author_name'] ?? ''));
        $email = trim((string)($body['author_email'] ?? ''));
        $content = trim((string)($body['content'] ?? ''));

        if ($postId <= 0) {
            json_error('文章 ID 无效', 422);
        }
        if ($author === '' || mb_strlen($author, 'UTF-8') > 60) {
            json_error('昵称需在 1~60 个字符之间', 422);
        }
        if (mb_strlen($content, 'UTF-8') < 2 || mb_strlen($content, 'UTF-8') > 1000) {
            json_error('评论内容需在 2~1000 个字符之间', 422);
        }

        // 确认文章存在且已发布
        $pStmt = $pdo->prepare("SELECT id FROM posts WHERE id = ? AND status = 'published' LIMIT 1");
        $pStmt->execute([$postId]);
        if (!$pStmt->fetch()) {
            json_error('目标文章不存在或未发布', 404);
        }

        $salt = (string)(app_config()['security']['ip_salt'] ?? 'cyberblog');
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $ipHash = hash('sha256', $salt . '|' . $ip);

        $ins = $pdo->prepare(
            "INSERT INTO comments (post_id, author_name, author_email, content, status, ip_hash) VALUES (?, ?, ?, ?, 'approved', ?)"
        );
        $ins->execute([$postId, $author, mb_substr($email, 0, 120, 'UTF-8'), $content, $ipHash]);
        $newId = (int)$pdo->lastInsertId();
        $_SESSION['last_comment_at'] = time();

        json_ok([
            'id'          => $newId,
            'post_id'     => $postId,
            'author_name' => $author,
            'content'     => $content,
            'status'      => 'approved',
            'created_at'  => date('Y-m-d H:i:s'),
        ], 201);
    }

    if ($method === 'DELETE') {
        require_admin(true);
        $body = get_json_body();
        $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
        if ($id <= 0) {
            json_error('缺少评论 ID', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM comments WHERE id = ?');
        $stmt->execute([$id]);
        json_ok(['deleted' => $stmt->rowCount() > 0, 'id' => $id]);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '评论接口错误', 500);
}
