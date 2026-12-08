<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    json_error('仅支持 GET 请求', 405);
}

try {
    $pdo = db();
    $mode = (string)($_GET['mode'] ?? 'tags');

    if ($mode === 'archive') {
        $stmt = $pdo->query(
            "SELECT id, title, slug, category, views, is_pinned, created_at
             FROM posts
             WHERE status = 'published'
             ORDER BY created_at DESC"
        );
        $posts = $stmt->fetchAll();
        $groups = [];
        foreach ($posts as $p) {
            $ym = substr((string)$p['created_at'], 0, 7);
            if (!isset($groups[$ym])) {
                $groups[$ym] = ['month' => $ym, 'items' => []];
            }
            $groups[$ym]['items'][] = [
                'id'         => (int)$p['id'],
                'title'      => $p['title'],
                'slug'       => $p['slug'],
                'category'   => $p['category'],
                'views'      => (int)$p['views'],
                'is_pinned'  => (int)$p['is_pinned'],
                'created_at' => $p['created_at'],
            ];
        }
        json_ok([
            'total'  => count($posts),
            'groups' => array_values($groups),
        ]);
    }

    // 默认返回热门标签矩阵与分类统计
    $sql = "SELECT t.id, t.name, t.slug, COUNT(p.id) AS post_count
            FROM tags t
            LEFT JOIN post_tags pt ON pt.tag_id = t.id
            LEFT JOIN posts p ON p.id = pt.post_id AND p.status = 'published'
            GROUP BY t.id, t.name, t.slug
            HAVING COUNT(p.id) > 0
            ORDER BY post_count DESC, t.name ASC";
    $tags = $pdo->query($sql)->fetchAll();
    foreach ($tags as &$t) {
        $t['id'] = (int)$t['id'];
        $t['post_count'] = (int)$t['post_count'];
    }
    unset($t);

    $catSql = "SELECT category, COUNT(*) AS post_count
               FROM posts
               WHERE status = 'published' AND category <> ''
               GROUP BY category
               ORDER BY post_count DESC, category ASC";
    $categories = $pdo->query($catSql)->fetchAll();
    foreach ($categories as &$c) {
        $c['post_count'] = (int)$c['post_count'];
    }
    unset($c);

    json_ok([
        'tags'       => $tags,
        'categories' => $categories,
    ]);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '标签与归档接口错误', 500);
}
