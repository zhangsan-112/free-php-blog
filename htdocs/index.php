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
  <title>Cheser's Blog // Dark Cyber HUD</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_v('assets/css/tokens.css'), ENT_QUOTES) ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_v('assets/css/blog.css'), ENT_QUOTES) ?>">
</head>
<body>
  <!-- 动态背景层（支持 Canvas 粒子/矩阵雨 + 本地上传图/视频 + 外部高清视频直链） -->
  <div id="bg-layer" aria-hidden="true">
    <canvas id="bg-canvas" class="active"></canvas>
    <video id="bg-video" autoplay muted loop playsinline></video>
    <img id="bg-image" alt="">
    <div class="bg-scrim"></div>
    <div class="bg-scanlines"></div>
  </div>

  <!-- 顶部悬浮 HUD 导航栏 -->
  <header class="hud-topbar">
    <nav class="hud-nav" aria-label="主导航">
      <a class="hud-nav-link active" data-route="home" href="#/">01.首页</a>
      <a class="hud-nav-link" data-route="archive" href="#/archive">02.归档</a>
      <a class="hud-nav-link" data-route="tags" href="#/tags">03.标签</a>
      <a class="hud-nav-link" data-route="about" href="#/about">04.关于</a>
    </nav>

    <div class="hud-actions">
      <button class="hud-icon-btn" id="btn-open-search" title="站内搜索 (Ctrl+K)" aria-label="搜索">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
      </button>
      <button class="hud-icon-btn" id="btn-open-drawer" title="视觉与换肤配置" aria-label="主题定制">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/></svg>
      </button>
      <a class="hud-icon-btn" href="admin.php" title="进入管理后台 (root@admin)" aria-label="管理后台">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="m7 9 3 3-3 3"/><path d="M13 15h4"/></svg>
      </a>
    </div>
  </header>

  <!-- 前台 SPA 主视口（路由切换不刷新页面，音乐连续播放不断音） -->
  <main class="blog-shell">
    <div class="container">
      <div class="mobile-nav-strip">
        <a class="hud-nav-link active" data-route="home" href="#/">01.首页</a>
        <a class="hud-nav-link" data-route="archive" href="#/archive">02.归档</a>
        <a class="hud-nav-link" data-route="tags" href="#/tags">03.标签</a>
        <a class="hud-nav-link" data-route="about" href="#/about">04.关于</a>
      </div>
      <div id="app-main">
        <div class="hud-card" style="padding:36px;text-align:center;">
          <div class="mono" style="color:var(--accent);">INITIALIZING_HUD_KERNEL...</div>
        </div>
      </div>
    </div>
  </main>

  <!-- 全站搜索弹窗 -->
  <div class="search-modal" id="search-modal" role="dialog" aria-modal="true" aria-label="站内搜索">
    <div class="hud-card search-box">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
        <span class="mono" style="font-size:13px;color:var(--accent);">SEARCH_INDEX // 全站检索</span>
        <button class="btn btn-icon" id="btn-close-search" aria-label="关闭">&times;</button>
      </div>
      <input type="search" id="search-input" class="input-field mono" placeholder="输入关键词搜索标题、摘要或正文...">
      <div id="search-results" class="search-results">
        <div class="mono" style="font-size:12px;color:var(--text-muted);padding:12px 4px;">输入关键词开始检索...</div>
      </div>
    </div>
  </div>

  <!-- 右侧滑出式实时换肤抽屉 SYSTEM_VISUAL_CONFIG -->
  <div class="drawer-backdrop" id="drawer-backdrop"></div>
  <aside class="hud-card visual-drawer" id="visual-drawer" aria-label="视觉主题配置">
    <div class="drawer-header">
      <div class="drawer-title">
        <span>&#9881;</span>
        <span>SYSTEM_VISUAL_CONFIG</span>
      </div>
      <div style="display:flex;gap:6px;">
        <button class="btn btn-primary" id="btn-save-site-theme" style="padding:5px 10px;font-size:12px;">保存为全站默认</button>
        <button class="btn" id="btn-reset-theme" style="padding:5px 10px;font-size:12px;">重置</button>
      </div>
    </div>

    <div>
      <div class="drawer-section-label"><span>主题预设与主色调</span></div>
      <div class="mode-toggle-row">
        <button class="mode-btn active" data-mode="dark">&#9790; 极客暗夜</button>
        <button class="mode-btn" data-mode="light">&#9728; 清透浅色</button>
      </div>
      <div class="swatch-row" id="accent-swatches">
        <button class="swatch-btn active" data-accent="#00FF66" style="background:#00FF66;color:#00FF66;" title="霓虹绿"></button>
        <button class="swatch-btn" data-accent="#00F0FF" style="background:#00F0FF;color:#00F0FF;" title="赛博青"></button>
        <button class="swatch-btn" data-accent="#FF8A00" style="background:#FF8A00;color:#FF8A00;" title="电子橙"></button>
        <button class="swatch-btn" data-accent="#7C4DFF" style="background:#7C4DFF;color:#7C4DFF;" title="赛博紫"></button>
        <button class="swatch-btn" data-accent="#FF3B6B" style="background:#FF3B6B;color:#FF3B6B;" title="霓虹粉"></button>
        <button class="swatch-btn" data-accent="#E6EDF3" style="background:#E6EDF3;color:#E6EDF3;" title="星尘白"></button>
      </div>
    </div>

    <div class="slider-group">
      <div class="slider-row">
        <span>背景模糊度 (BLUR)</span>
        <input type="range" id="slider-blur" min="0" max="36" step="1" value="18">
        <span class="slider-val" id="val-blur">18px</span>
      </div>
      <div class="slider-row">
        <span>卡片透明度 (OPACITY)</span>
        <input type="range" id="slider-opacity" min="35" max="96" step="1" value="78">
        <span class="slider-val" id="val-opacity">78%</span>
      </div>
      <div class="slider-row">
        <span>边框圆角 (RADIUS)</span>
        <input type="range" id="slider-radius" min="0" max="28" step="1" value="14">
        <span class="slider-val" id="val-radius">14px</span>
      </div>
    </div>

    <div>
      <div class="drawer-section-label">
        <span>动态背景库</span>
        <a href="admin.php#backgrounds" class="mono" style="font-size:11px;color:var(--cyan);">管理 &gt;</a>
      </div>
      <div class="bg-grid-2x2" id="drawer-bg-grid"></div>
    </div>

    <div style="margin-top:auto;display:flex;flex-direction:column;gap:8px;padding-top:10px;border-top:1px solid var(--border-subtle);">
      <button class="btn" id="btn-drawer-add-bg-url" style="width:100%;border-style:dashed;">+ 添加外部视频/图片直链 URL</button>
      <div class="mono" style="font-size:11px;color:var(--text-muted);text-align:center;">访客调节实时保存在本地 localStorage</div>
    </div>
  </aside>

<?php require __DIR__ . '/includes/player_ui.php'; ?>
  <div id="toast-container"></div>

  <script src="<?= htmlspecialchars(asset_v('assets/js/api.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/markdown.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/theme.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/player.js'), ENT_QUOTES) ?>"></script>
  <script src="<?= htmlspecialchars(asset_v('assets/js/blog-app.js'), ENT_QUOTES) ?>"></script>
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
