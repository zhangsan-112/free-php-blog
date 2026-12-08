<?php
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-cache, must-revalidate');
ob_start();
function asset_v(string $rel): string {
    $t = @filemtime(__DIR__ . '/' . $rel);
    return $rel . '?v=' . ($t ?: time());
}
?><!DOCTYPE html>
<html lang="zh-CN" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>root@admin:~$ _ // 博客管理控制台</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_v('assets/css/tokens.css'), ENT_QUOTES) ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_v('assets/css/blog.css'), ENT_QUOTES) ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_v('assets/css/admin.css'), ENT_QUOTES) ?>">
</head>
<body class="is-admin">
  <div id="bg-layer" aria-hidden="true">
    <canvas id="bg-canvas" class="active"></canvas>
    <video id="bg-video" autoplay muted loop playsinline></video>
    <img id="bg-image" alt="">
    <div class="bg-scrim"></div>
    <div class="bg-scanlines"></div>
  </div>

  <div id="admin-root">
    <div class="auth-screen">
      <div class="hud-card auth-card" style="text-align:center;">
        <div class="mono" style="color:var(--accent);">BOOTING_ADMIN_TERMINAL...</div>
      </div>
    </div>
  </div>

  <?php require __DIR__ . '/includes/player_ui.php'; ?>
  <audio id="admin-preview-audio" preload="none"></audio>
  <div id="toast-container"></div>

  <script src="<?= htmlspecialchars(asset_v('assets/js/api.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/markdown.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/theme.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/player.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/admin-app.js'), ENT_QUOTES) ?>"></script>
</body>
</html><?php
if (is_file(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/includes/db.php';
    require_once __DIR__ . '/includes/helpers.php';
    record_traffic_bytes(0, (int)ob_get_length(), 'page');
}
if (ob_get_level() > 0) {
    ob_end_flush();
}
?>
