<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

function fetch_tags_for_posts(PDO $pdo, array $postIds): array
{
    if (empty($postIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($postIds), '?'));
    $sql = "SELECT pt.post_id, t.id, t.name, t.slug
            FROM post_tags pt
            INNER JOIN tags t ON t.id = pt.tag_id
            WHERE pt.post_id IN ($placeholders)
            ORDER BY t.name ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_values($postIds));
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $pid = (int)$row['post_id'];
        $map[$pid][] = ['id' => (int)$row['id'], 'name' => $row['name'], 'slug' => $row['slug']];
    }
    return $map;
}

function fetch_comment_counts(PDO $pdo, array $postIds): array
{
    if (empty($postIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($postIds), '?'));
    $sql = "SELECT post_id, COUNT(*) AS cnt
            FROM comments
            WHERE status = 'approved' AND post_id IN ($placeholders)
            GROUP BY post_id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_values($postIds));
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['post_id']] = (int)$row['cnt'];
    }
    return $map;
}

function sync_post_tags(PDO $pdo, int $postId, $rawTags): array
{
    $names = [];
    if (is_array($rawTags)) {
        $names = $rawTags;
    } elseif (is_string($rawTags)) {
        $names = preg_split('/[,，\s]+/u', trim($rawTags)) ?: [];
    }

    $clean = [];
    foreach ($names as $n) {
        $n = ltrim(trim((string)$n), '#');
        if ($n !== '') {
            $n = mb_substr($n, 0, 50, 'UTF-8');
            $clean[mb_strtolower($n, 'UTF-8')] = $n;
        }
    }

    $pdo->prepare('DELETE FROM post_tags WHERE post_id = ?')->execute([$postId]);
    $attached = [];

    foreach ($clean as $tagName) {
        $stmt = $pdo->prepare('SELECT id, name, slug FROM tags WHERE name = ? LIMIT 1');
        $stmt->execute([$tagName]);
        $tag = $stmt->fetch();

        if (!$tag) {
            $slug = slugify($tagName);
            $checkSlug = $pdo->prepare('SELECT id FROM tags WHERE slug = ? LIMIT 1');
            $checkSlug->execute([$slug]);
            if ($checkSlug->fetch()) {
                $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            }
            $ins = $pdo->prepare('INSERT INTO tags (name, slug) VALUES (?, ?)');
            $ins->execute([$tagName, $slug]);
            $tagId = (int)$pdo->lastInsertId();
            $tag = ['id' => $tagId, 'name' => $tagName, 'slug' => $slug];
        }

        $chkPt = $pdo->prepare('SELECT 1 FROM post_tags WHERE post_id = ? AND tag_id = ? LIMIT 1');
        $chkPt->execute([$postId, (int)$tag['id']]);
        if (!$chkPt->fetchColumn()) {
            $pdo->prepare('INSERT INTO post_tags (post_id, tag_id) VALUES (?, ?)')
                ->execute([$postId, (int)$tag['id']]);
        }
        $attached[] = $tag;
    }

    return $attached;
}

function ensure_unique_slug(PDO $pdo, string $baseSlug, int $ignoreId = 0): string
{
    $slug = slugify($baseSlug);
    $candidate = $slug;
    $suffix = 1;
    while (true) {
        $stmt = $pdo->prepare('SELECT id FROM posts WHERE slug = ? AND id <> ? LIMIT 1');
        $stmt->execute([$candidate, $ignoreId]);
        if (!$stmt->fetch()) {
            return $candidate;
        }
        $candidate = $slug . '-' . $suffix;
        $suffix++;
    }
}

try {
    $pdo = db();

    if ($method === 'GET') {
        $isAdmin = is_admin_logged_in();

        // 单篇文章详情（按 id 或 slug）
        $slug = trim((string)($_GET['slug'] ?? ''));
        $id = (int)($_GET['id'] ?? 0);
        if ($slug !== '' || $id > 0) {
            if ($id > 0) {
                $stmt = $pdo->prepare('SELECT * FROM posts WHERE id = ? LIMIT 1');
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare('SELECT * FROM posts WHERE slug = ? LIMIT 1');
                $stmt->execute([$slug]);
            }
            $post = $stmt->fetch();
            if (!$post) {
                json_error('文章不存在', 404, 'POST_NOT_FOUND');
            }
            if ($post['status'] !== 'published' && !$isAdmin) {
                json_error('文章未发布或无权访问', 403, 'FORBIDDEN');
            }

            $pid = (int)$post['id'];
            // 前台访问已发布文章时累计阅读量（同会话防刷）
            if ($post['status'] === 'published' && empty($_GET['no_view'])) {
                start_secure_session();
                $viewed = $_SESSION['viewed_posts'] ?? [];
                if (!is_array($viewed)) {
                    $viewed = [];
                }
                if (!in_array($pid, $viewed, true)) {
                    $pdo->prepare('UPDATE posts SET views = views + 1 WHERE id = ?')->execute([$pid]);
                    $post['views'] = (int)$post['views'] + 1;
                    $viewed[] = $pid;
                    $_SESSION['viewed_posts'] = array_slice($viewed, -50);
                }
            }

            $tagsMap = fetch_tags_for_posts($pdo, [$pid]);
            $cmtMap = fetch_comment_counts($pdo, [$pid]);
            $post['id'] = $pid;
            $post['is_pinned'] = (int)$post['is_pinned'];
            $post['views'] = (int)$post['views'];
            $post['tags'] = $tagsMap[$pid] ?? [];
            $post['comment_count'] = $cmtMap[$pid] ?? 0;

            // 上一篇 / 下一篇
            $prevStmt = $pdo->prepare(
                "SELECT id, title, slug FROM posts WHERE status = 'published' AND created_at < ? ORDER BY created_at DESC LIMIT 1"
            );
            $prevStmt->execute([$post['created_at']]);
            $nextStmt = $pdo->prepare(
                "SELECT id, title, slug FROM posts WHERE status = 'published' AND created_at > ? ORDER BY created_at ASC LIMIT 1"
            );
            $nextStmt->execute([$post['created_at']]);

            $post['prev_post'] = $prevStmt->fetch() ?: null;
            $post['next_post'] = $nextStmt->fetch() ?: null;

            json_ok($post);
        }

        // 列表查询
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 10)));
        $offset = ($page - 1) * $perPage;
        $q = trim((string)($_GET['q'] ?? ''));
        $tagFilter = trim((string)($_GET['tag'] ?? ''));
        $category = trim((string)($_GET['category'] ?? ''));
        $statusFilter = trim((string)($_GET['status'] ?? 'published'));
        $adminMode = !empty($_GET['admin']) && $isAdmin;

        $where = [];
        $params = [];

        if ($adminMode) {
            if (in_array($statusFilter, ['draft', 'published'], true)) {
                $where[] = 'p.status = ?';
                $params[] = $statusFilter;
            }
        } else {
            $where[] = "p.status = 'published'";
        }

        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(p.title LIKE ? OR p.excerpt LIKE ? OR p.content_md LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($category !== '') {
            $where[] = 'p.category = ?';
            $params[] = $category;
        }

        $join = '';
        if ($tagFilter !== '') {
            $join = ' INNER JOIN post_tags pt ON pt.post_id = p.id INNER JOIN tags t ON t.id = pt.tag_id ';
            $where[] = '(t.slug = ? OR t.name = ?)';
            $params[] = $tagFilter;
            $params[] = $tagFilter;
        }

        $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

        $countSql = "SELECT COUNT(DISTINCT p.id) FROM posts p {$join}{$whereSql}";
        $cStmt = $pdo->prepare($countSql);
        $cStmt->execute($params);
        $total = (int)$cStmt->fetchColumn();

        $listSql = "SELECT DISTINCT p.id, p.title, p.slug, p.excerpt, p.cover_url, p.category,
                           p.status, p.is_pinned, p.views, p.created_at, p.updated_at
                    FROM posts p {$join}{$whereSql}
                    ORDER BY p.is_pinned DESC, p.created_at DESC
                    LIMIT ? OFFSET ?";
        $lStmt = $pdo->prepare($listSql);
        $bindParams = array_merge($params, [$perPage, $offset]);
        foreach ($bindParams as $idx => $val) {
            $lStmt->bindValue($idx + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $lStmt->execute();
        $rows = $lStmt->fetchAll();

        $postIds = array_map(static fn($r) => (int)$r['id'], $rows);
        $tagsMap = fetch_tags_for_posts($pdo, $postIds);
        $cmtMap = fetch_comment_counts($pdo, $postIds);

        foreach ($rows as &$r) {
            $pid = (int)$r['id'];
            $r['id'] = $pid;
            $r['is_pinned'] = (int)$r['is_pinned'];
            $r['views'] = (int)$r['views'];
            $r['tags'] = $tagsMap[$pid] ?? [];
            $r['comment_count'] = $cmtMap[$pid] ?? 0;
        }
        unset($r);

        // 首页置顶档案（仅无筛选条件且前台第1页时单独返回）
        $pinned = null;
        if (!$adminMode && $q === '' && $tagFilter === '' && $category === '') {
            $pStmt = $pdo->query(
                "SELECT id, title, slug, excerpt, cover_url, category, status, is_pinned, views, created_at, updated_at
                 FROM posts WHERE status = 'published' AND is_pinned = 1
                 ORDER BY updated_at DESC LIMIT 1"
            );
            $pRow = $pStmt->fetch();
            if ($pRow) {
                $ppid = (int)$pRow['id'];
                $pRow['id'] = $ppid;
                $pRow['is_pinned'] = 1;
                $pRow['views'] = (int)$pRow['views'];
                $pRow['tags'] = fetch_tags_for_posts($pdo, [$ppid])[$ppid] ?? [];
                $pRow['comment_count'] = fetch_comment_counts($pdo, [$ppid])[$ppid] ?? 0;
                $pinned = $pRow;
            }
        }

        $cats = $pdo->query("SELECT DISTINCT category FROM posts WHERE category <> '' ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);

        json_ok([
            'items'      => $rows,
            'pinned'     => $pinned,
            'categories' => $cats,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => max(1, (int)ceil($total / $perPage)),
            ],
        ]);
    }

    if ($method === 'POST' || $method === 'PUT') {
        require_admin(true);
        $body = get_json_body();

        $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
        $title = trim((string)($body['title'] ?? ''));
        $contentMd = (string)($body['content_md'] ?? '');
        $excerpt = trim((string)($body['excerpt'] ?? ''));
        $coverUrl = trim((string)($body['cover_url'] ?? ''));
        $category = trim((string)($body['category'] ?? '技术分享'));
        $rawStatus = (string)($body['status'] ?? 'published');
        $status = in_array($rawStatus, ['draft', 'published'], true) ? $rawStatus : 'published';
        $isPinned = !empty($body['is_pinned']) ? 1 : 0;
        $rawSlug = trim((string)($body['slug'] ?? ''));
        $rawTags = $body['tags'] ?? [];

        if ($title === '') {
            json_error('文章标题不能为空', 422);
        }
        if (!is_safe_media_reference($coverUrl)) {
            json_error('封面图地址格式无效', 422);
        }
        if ($category === '') {
            $category = '技术分享';
        }
        if ($excerpt === '') {
            $plain = trim(preg_replace('/[#>*`\[\]()!~_\-]+/u', ' ', strip_tags($contentMd)));
            $plain = preg_replace('/\s+/u', ' ', (string)$plain);
            $excerpt = mb_substr((string)$plain, 0, 160, 'UTF-8');
        }

        $slug = ensure_unique_slug($pdo, $rawSlug !== '' ? $rawSlug : $title, $id);

        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE posts SET title = ?, slug = ?, excerpt = ?, content_md = ?, cover_url = ?, category = ?, status = ?, is_pinned = ? WHERE id = ?'
            );
            $stmt->execute([
                mb_substr($title, 0, 200, 'UTF-8'),
                $slug,
                mb_substr($excerpt, 0, 500, 'UTF-8'),
                $contentMd,
                mb_substr($coverUrl, 0, 255, 'UTF-8'),
                mb_substr($category, 0, 64, 'UTF-8'),
                $status,
                $isPinned,
                $id,
            ]);
            $tags = sync_post_tags($pdo, $id, $rawTags);
            json_ok(['id' => $id, 'slug' => $slug, 'tags' => $tags, 'updated' => true]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO posts (title, slug, excerpt, content_md, cover_url, category, status, is_pinned) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                mb_substr($title, 0, 200, 'UTF-8'),
                $slug,
                mb_substr($excerpt, 0, 500, 'UTF-8'),
                $contentMd,
                mb_substr($coverUrl, 0, 255, 'UTF-8'),
                mb_substr($category, 0, 64, 'UTF-8'),
                $status,
                $isPinned,
            ]);
            $newId = (int)$pdo->lastInsertId();
            $tags = sync_post_tags($pdo, $newId, $rawTags);
            json_ok(['id' => $newId, 'slug' => $slug, 'tags' => $tags, 'created' => true], 201);
        }
    }

    if ($method === 'DELETE') {
        require_admin(true);
        $body = get_json_body();
        $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
        if ($id <= 0) {
            json_error('缺少文章 ID', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM posts WHERE id = ?');
        $stmt->execute([$id]);
        json_ok(['deleted' => $stmt->rowCount() > 0, 'id' => $id]);
    }

    json_error('不支持的请求方法', 405);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : '文章接口处理失败', 500);
}
