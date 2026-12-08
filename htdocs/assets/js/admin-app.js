/* ==========================================================================
   Admin Console SPA (root@admin:~$ _)
   [01] 文章管理(分屏行号Markdown) | [02] 主题定制 | [03] 背景库 | [04] 本地音乐库 | [05] 空间监控与备份
   ========================================================================== */
(function (global) {
  'use strict';

  const rootEl = document.getElementById('admin-root');
  const previewAudio = document.getElementById('admin-preview-audio');
  let activeModule = 'posts'; // posts | theme | backgrounds | music | storage
  let editingPost = null;
  let playingTrackId = 0;
  let kgPollTimer = 0;

  function stopKgPoll() {
    if (kgPollTimer) {
      clearInterval(kgPollTimer);
      kgPollTimer = 0;
    }
  }

  function syncGlobalPlayerPlaylist() {
    if (global.CyberPlayer && typeof global.CyberPlayer.reloadTracks === 'function') {
      global.CyberPlayer.reloadTracks();
    }
  }

  if (previewAudio) {
    previewAudio.addEventListener('play', () => {
      if (global.CyberPlayer && typeof global.CyberPlayer.pause === 'function') {
        global.CyberPlayer.pause();
      }
    });
  }

  function renderAuthView() {
    const isSetup = BlogAPI.state.needsSetup;
    rootEl.innerHTML = `
      <div class="auth-screen">
        <div class="hud-card auth-card">
          <h1>root@admin:~$ ${isSetup ? 'init_admin' : 'login'}</h1>
          <p style="font-size:13px;color:var(--text-secondary);margin:0 0 18px;">
            ${
              isSetup
                ? '首次运行检测到尚无管理员账号，请输入 config.php 中的 backup_token 安全创建唯一站长管理员（此后将永久锁定单用户模式）。'
                : '仅限唯一站长管理员凭据登录博客控制终端（已关闭多用户与注册入口）。'
            }
          </p>
          <form id="auth-form">
            ${
              isSetup
                ? `<div class="form-group">
                     <label class="form-label">初始化密钥（config.php 中的 backup_token）</label>
                     <input class="input-field mono" type="password" name="setup_secret" required placeholder="粘贴至少 24 位随机 BACKUP_TOKEN">
                   </div>
                   <div class="form-group">
                     <label class="form-label">博主显示昵称</label>
                     <input class="input-field" name="display_name" value="Cheser" required>
                   </div>`
                : ''
            }
            <div class="form-group">
              <label class="form-label">管理员用户名</label>
              <input class="input-field mono" name="username" required autocomplete="username" placeholder="admin">
            </div>
            <div class="form-group">
              <label class="form-label">管理员密码${isSetup ? '（至少 8 位）' : ''}</label>
              <input class="input-field mono" type="password" name="password" required autocomplete="${isSetup ? 'new-password' : 'current-password'}">
            </div>
            <button class="btn btn-primary" type="submit" style="width:100%;margin-top:6px;">
              ${isSetup ? '初始化并进入控制台' : '登录控制终端'}
            </button>
          </form>
          <div style="margin-top:16px;text-align:center;">
            <a href="index.php" class="mono" style="font-size:12px;color:var(--cyan);">&larr; 返回博客前台</a>
          </div>
        </div>
      </div>
    `;

    document.getElementById('auth-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        if (isSetup) {
          await BlogAPI.request('api/auth.php?action=setup', {
            method: 'POST',
            json: {
              setup_secret: fd.get('setup_secret'),
              display_name: fd.get('display_name'),
              username: fd.get('username'),
              password: fd.get('password'),
            },
          });
          BlogAPI.toast('管理员初始化成功');
        } else {
          await BlogAPI.request('api/auth.php?action=login', {
            method: 'POST',
            json: { username: fd.get('username'), password: fd.get('password') },
          });
          BlogAPI.toast('欢迎回到 root@admin 控制台');
        }
        await BlogAPI.refreshAuth();
        renderShell();
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });
  }

  function renderShell() {
    const hashMod = (window.location.hash || '').replace(/^#/, '');
    if (['posts', 'theme', 'backgrounds', 'music', 'storage', 'traffic'].includes(hashMod)) {
      activeModule = hashMod;
    }

    const adminUser = (BlogAPI.state.user && BlogAPI.state.user.username) || 'admin';
    rootEl.innerHTML = `
      <div class="admin-shell">
        <aside class="hud-card admin-sidebar">
          <div>
            <div class="admin-brand">
              <span>root@admin:~#</span>
              <span class="admin-role-badge">唯一管理员 · ${BlogAPI.escapeHtml(adminUser)}</span>
            </div>
            <nav class="admin-nav">
              <button class="admin-nav-btn ${activeModule === 'posts' ? 'active' : ''}" data-mod="posts">[01] 文章管理</button>
              <button class="admin-nav-btn ${activeModule === 'theme' ? 'active' : ''}" data-mod="theme">[02] 主题定制</button>
              <button class="admin-nav-btn ${activeModule === 'backgrounds' ? 'active' : ''}" data-mod="backgrounds">[03] 背景库管理</button>
              <button class="admin-nav-btn ${activeModule === 'music' ? 'active' : ''}" data-mod="music">[04] 本地音乐库</button>
              <button class="admin-nav-btn ${activeModule === 'storage' ? 'active' : ''}" data-mod="storage">[05] 空间监控与备份</button>
              <button class="admin-nav-btn ${activeModule === 'traffic' ? 'active' : ''}" data-mod="traffic">[06] 流量监控</button>
            </nav>
          </div>
          <div class="admin-sidebar-actions">
            <a class="btn" href="index.php">&#8599; 查看博客前台</a>
            <button class="btn btn-danger" id="btn-admin-logout">退出登录</button>
          </div>
        </aside>

        <main class="admin-main" id="admin-stage"></main>
      </div>
    `;

    rootEl.querySelectorAll('.admin-nav-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        activeModule = btn.dataset.mod;
        window.location.hash = '#' + activeModule;
        rootEl.querySelectorAll('.admin-nav-btn').forEach((b) => b.classList.toggle('active', b === btn));
        loadModule(activeModule);
      });
    });

    document.getElementById('btn-admin-logout').addEventListener('click', async () => {
      try {
        await BlogAPI.request('api/auth.php?action=logout', { method: 'POST', json: {} });
        await BlogAPI.refreshAuth();
        renderAuthView();
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    loadModule(activeModule);
  }

  async function loadModule(mod) {
    stopKgPoll();
    const stage = document.getElementById('admin-stage');
    if (!stage) return;
    stage.innerHTML = '<div class="hud-card" style="padding:28px;"><span class="mono" style="color:var(--accent);">LOADING_MODULE...</span></div>';
    try {
      if (mod === 'posts') await renderPostsModule(stage);
      else if (mod === 'theme') await renderThemeModule(stage);
      else if (mod === 'backgrounds') await renderBackgroundsModule(stage);
      else if (mod === 'music') await renderMusicModule(stage);
      else if (mod === 'storage') await renderStorageModule(stage);
      else if (mod === 'traffic') await renderTrafficModule(stage);
    } catch (err) {
      stage.innerHTML = `<div class="hud-card" style="padding:28px;color:var(--danger);" class="mono">${BlogAPI.escapeHtml(err.message)}</div>`;
    }
  }

  /* ==================== [01] 文章管理与分屏带行号 Markdown 编辑器 ==================== */
  async function renderPostsModule(stage) {
    const data = await BlogAPI.request('api/posts.php?admin=1&status=all&per_page=50');
    const posts = data.items || [];
    const cur = editingPost || {
      id: 0,
      title: '',
      slug: '',
      category: '技术分享',
      tags: [],
      cover_url: '',
      is_pinned: 0,
      status: 'published',
      content_md: '# 开始创作\n\n> 在左侧输入 Markdown，右侧将实时渲染预览。\n\n## 1. 示例章节\n\n```python\nprint("Hello, Cyber Blog!")\n```\n',
    };
    const tagText = Array.isArray(cur.tags) ? cur.tags.map((t) => (typeof t === 'string' ? t : t.name)).join(', ') : '';

    stage.innerHTML = `
      <section class="hud-card" style="padding:18px 20px;">
        <div class="editor-topbar">
          <input id="ed-title" class="input-field editor-title-input" placeholder="输入文章标题..." value="${BlogAPI.escapeHtml(cur.title)}">
          <button class="btn" id="btn-new-post">+ 新建文章</button>
          <button class="btn" id="btn-save-draft">存为草稿</button>
          <button class="btn btn-primary" id="btn-publish-post">发布文章</button>
        </div>

        <div class="editor-meta-row">
          <input id="ed-category" class="input-field" placeholder="分类（如：技术分享）" value="${BlogAPI.escapeHtml(cur.category || '')}">
          <input id="ed-tags" class="input-field" placeholder="标签（逗号分隔：PHP, Linux）" value="${BlogAPI.escapeHtml(tagText)}">
          <input id="ed-slug" class="input-field mono" placeholder="自定义 Slug（留空自动生成）" value="${BlogAPI.escapeHtml(cur.slug || '')}">
          <div style="display:flex;gap:6px;align-items:center;min-width:0;">
            <input id="ed-cover" class="input-field mono" style="flex:1;min-width:0;" placeholder="封面 URL 或点击上传" value="${BlogAPI.escapeHtml(cur.cover_url || '')}">
            <label class="btn" style="cursor:pointer;flex-shrink:0;">上传<input type="file" id="ed-cover-file" accept="image/*" hidden></label>
          </div>
          <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;padding:0 6px;">
            <input type="checkbox" id="ed-pinned" ${cur.is_pinned ? 'checked' : ''} style="accent-color:var(--accent);"> 设为首页置顶档案
          </label>
        </div>

        <div class="split-editor">
          <div class="editor-pane">
            <div class="editor-toolbar">
              <button class="tb-btn" data-ins="**粗体**"><strong>B</strong></button>
              <button class="tb-btn" data-ins="*斜体*"><em>I</em></button>
              <button class="tb-btn" data-ins="~~删除线~~">S</button>
              <button class="tb-btn" data-ins="\n## 小节标题\n">H2</button>
              <button class="tb-btn" data-ins="\n> 引用内容\n">&gt;</button>
              <button class="tb-btn" data-ins="\n\`\`\`bash\n# 代码片段\n\`\`\`\n">&lt;/&gt;</button>
              <button class="tb-btn" data-ins="[链接文字](https://)">链接</button>
              <button class="tb-btn" data-ins="\n| 列1 | 列2 |\n| :--- | :--- |\n| 内容 | 内容 |\n">表格</button>
              <label class="tb-btn" style="cursor:pointer;color:var(--accent);">+ 插图(&lt;=8MB)<input type="file" id="ed-inline-img" accept="image/*" hidden></label>
            </div>
            <div class="code-area-wrap">
              <div class="line-gutter" id="ed-gutter">1</div>
              <textarea id="ed-content" class="md-textarea" spellcheck="false">${BlogAPI.escapeHtml(cur.content_md || '')}</textarea>
            </div>
          </div>

          <div class="preview-pane">
            <div class="editor-toolbar"><span class="mono" style="font-size:12px;color:var(--cyan);">LIVE_PREVIEW // 实时渲染预览</span></div>
            <div class="preview-pane-body md-body" id="ed-preview"></div>
          </div>
        </div>
      </section>

      <section class="hud-card" style="padding:18px 20px;">
        <div class="mono" style="font-size:13px;color:var(--cyan);margin-bottom:12px;">POSTS_ARCHIVE // 已有文章列表 (${posts.length})</div>
        <div style="overflow-x:auto;">
          <table class="admin-table mobile-cards">
            <thead>
              <tr><th>标题</th><th>分类</th><th>状态</th><th>浏览</th><th>时间</th><th>操作</th></tr>
            </thead>
            <tbody>
              ${posts
                .map(
                  (p) => `
                  <tr>
                    <td data-label="标题">
                      ${p.is_pinned ? '<span class="pill" style="margin-right:6px;">PIN</span>' : ''}
                      <strong>${BlogAPI.escapeHtml(p.title)}</strong>
                    </td>
                    <td data-label="分类" class="mono">${BlogAPI.escapeHtml(p.category)}</td>
                    <td data-label="状态"><span class="pill ${p.status === 'published' ? '' : 'pill-cyan'}">${p.status === 'published' ? '已发布' : '草稿'}</span></td>
                    <td data-label="浏览" class="mono">${p.views}</td>
                    <td data-label="时间" class="mono" style="color:var(--text-muted);">${BlogAPI.formatDate(p.created_at)}</td>
                    <td data-label="操作">
                      <button class="btn" style="padding:4px 10px;font-size:12px;" data-edit-post="${p.id}">编辑</button>
                      <button class="btn btn-danger" style="padding:4px 10px;font-size:12px;" data-del-post="${p.id}">删除</button>
                    </td>
                  </tr>`
                )
                .join('')}
            </tbody>
          </table>
        </div>
      </section>
    `;

    const textarea = document.getElementById('ed-content');
    const gutter = document.getElementById('ed-gutter');
    const preview = document.getElementById('ed-preview');

    const syncEditor = () => {
      const linesCount = Math.max(1, textarea.value.split('\n').length);
      gutter.innerHTML = Array.from({ length: linesCount }, (_, i) => i + 1).join('<br>');
      gutter.scrollTop = textarea.scrollTop;
      preview.innerHTML = CyberMarkdown.render(textarea.value).html;
      CyberMarkdown.bindCopyButtons(preview);
    };
    textarea.addEventListener('input', syncEditor);
    textarea.addEventListener('scroll', () => (gutter.scrollTop = textarea.scrollTop));
    syncEditor();

    stage.querySelectorAll('.tb-btn[data-ins]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const ins = btn.dataset.ins;
        textarea.value = textarea.value.slice(0, start) + ins + textarea.value.slice(end);
        textarea.focus();
        textarea.selectionStart = textarea.selectionEnd = start + ins.length;
        syncEditor();
      });
    });

    // 上传封面与正文插图
    const uploadImg = async (file) => {
      const fd = new FormData();
      fd.append('file', file);
      return BlogAPI.request('api/upload.php', { method: 'POST', body: fd });
    };

    document.getElementById('ed-cover-file').addEventListener('change', async (e) => {
      const file = e.target.files[0];
      if (!file) return;
      try {
        const res = await uploadImg(file);
        document.getElementById('ed-cover').value = res.url;
        BlogAPI.toast('封面上传成功');
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('ed-inline-img').addEventListener('change', async (e) => {
      const file = e.target.files[0];
      if (!file) return;
      try {
        const res = await uploadImg(file);
        const mdImg = `\n![${file.name}](${res.url})\n`;
        const pos = textarea.selectionStart;
        textarea.value = textarea.value.slice(0, pos) + mdImg + textarea.value.slice(pos);
        syncEditor();
        BlogAPI.toast('图片已插入正文');
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    const savePost = async (status) => {
      const payload = {
        id: editingPost ? editingPost.id : 0,
        title: document.getElementById('ed-title').value.trim(),
        slug: document.getElementById('ed-slug').value.trim(),
        category: document.getElementById('ed-category').value.trim(),
        tags: document.getElementById('ed-tags').value.trim(),
        cover_url: document.getElementById('ed-cover').value.trim(),
        is_pinned: document.getElementById('ed-pinned').checked ? 1 : 0,
        status,
        content_md: textarea.value,
      };
      try {
        const res = await BlogAPI.request('api/posts.php', { method: payload.id ? 'PUT' : 'POST', json: payload });
        BlogAPI.toast(status === 'draft' ? '草稿已保存' : '文章发布成功');
        editingPost = await BlogAPI.request('api/posts.php?id=' + res.id + '&no_view=1');
        renderPostsModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    };

    document.getElementById('btn-save-draft').addEventListener('click', () => savePost('draft'));
    document.getElementById('btn-publish-post').addEventListener('click', () => savePost('published'));
    document.getElementById('btn-new-post').addEventListener('click', () => {
      editingPost = null;
      renderPostsModule(stage);
    });

    stage.querySelectorAll('[data-edit-post]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        editingPost = await BlogAPI.request('api/posts.php?id=' + btn.dataset.editPost + '&no_view=1');
        renderPostsModule(stage);
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });

    stage.querySelectorAll('[data-del-post]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        if (!confirm('确认永久删除该文章？')) return;
        await BlogAPI.request('api/posts.php?id=' + btn.dataset.delPost, { method: 'DELETE' });
        if (editingPost && editingPost.id === Number(btn.dataset.delPost)) editingPost = null;
        BlogAPI.toast('文章已删除');
        renderPostsModule(stage);
      });
    });
  }

  /* ==================== [02] 主题定制与站点信息 ==================== */
  async function renderThemeModule(stage) {
    const settings = await BlogAPI.request('api/settings.php');
    const td = settings.theme_default || { mode: 'dark', accent: '#00FF66', blur: 18, opacity: 78, radius: 14, bg_key: 'preset:matrix' };
    const p = settings.profile || {};

    stage.innerHTML = `
      <section class="hud-card" style="padding:22px;">
        <div class="mono" style="color:var(--accent);font-size:14px;margin-bottom:16px;">SYSTEM_VISUAL_CONFIG // 全站默认主题与博主名片配置</div>
        <div class="admin-two-col">
          <div>
            <div class="form-group">
              <label class="form-label">全站默认色彩模式</label>
              <select id="th-mode" class="input-field">
                <option value="dark" ${td.mode === 'dark' ? 'selected' : ''}>极客暗夜 (Dark Cyber HUD)</option>
                <option value="light" ${td.mode === 'light' ? 'selected' : ''}>清透浅色 (Frosted Light)</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">默认霓虹主色调</label>
              <div class="swatch-row" id="admin-swatches">
                ${['#00FF66', '#00F0FF', '#FF8A00', '#7C4DFF', '#FF3B6B', '#E6EDF3']
                  .map(
                    (c) =>
                      `<button type="button" class="swatch-btn ${c === td.accent.toUpperCase() ? 'active' : ''}" data-c="${c}" style="background:${c};color:${c};"></button>`
                  )
                  .join('')}
              </div>
            </div>
            <div class="slider-group" style="margin-top:16px;">
              <div class="slider-row"><span>模糊度 (BLUR)</span><input type="range" id="th-blur" min="0" max="36" value="${td.blur}"><span class="slider-val" id="th-blur-v">${td.blur}px</span></div>
              <div class="slider-row"><span>透明度 (OPACITY)</span><input type="range" id="th-opacity" min="35" max="96" value="${td.opacity}"><span class="slider-val" id="th-opacity-v">${td.opacity}%</span></div>
              <div class="slider-row"><span>边框圆角 (RADIUS)</span><input type="range" id="th-radius" min="0" max="28" value="${td.radius}"><span class="slider-val" id="th-radius-v">${td.radius}px</span></div>
            </div>
          </div>

          <div>
            <div class="form-group"><label class="form-label">站点标题</label><input id="st-title" class="input-field" value="${BlogAPI.escapeHtml(settings.site_title)}"></div>
            <div class="form-group"><label class="form-label">顶部终端提示符</label><input id="st-prompt" class="input-field mono" value="${BlogAPI.escapeHtml(settings.terminal_prompt)}"></div>
            <div class="form-group"><label class="form-label">博主昵称 / 在线状态</label>
              <div class="admin-form-row-split">
                <input id="st-owner" class="input-field" value="${BlogAPI.escapeHtml(p.display_name || '')}">
                <input id="st-status" class="input-field mono" value="${BlogAPI.escapeHtml(p.status_text || 'ONLINE')}">
              </div>
            </div>
            <div class="form-group"><label class="form-label">六边形头像（上传或 URL）</label>
              <div style="display:flex;gap:8px;min-width:0;">
                <input id="st-avatar" class="input-field mono" style="flex:1;min-width:0;" value="${BlogAPI.escapeHtml(p.avatar_url || '')}">
                <label class="btn" style="cursor:pointer;flex-shrink:0;">上传<input type="file" id="st-avatar-file" accept="image/*" hidden></label>
              </div>
            </div>
            <div class="form-group"><label class="form-label">建站日期（用于计算运行天数）</label><input id="st-launch" type="date" class="input-field mono" value="${BlogAPI.escapeHtml(settings.site_launch_date || '2024-12-01')}"></div>
          </div>
        </div>

        <div class="form-group" style="margin-top:10px;"><label class="form-label">右侧栏系统公告</label><input id="st-notice" class="input-field" value="${BlogAPI.escapeHtml(settings.notice_text || '')}"></div>
        <div class="form-group"><label class="form-label">04.关于页面内容（Markdown）</label><textarea id="st-about" class="input-field mono" rows="6">${BlogAPI.escapeHtml(settings.about_md || '')}</textarea></div>

        <button class="btn btn-primary" id="btn-save-all-settings">保存全站配置至 MySQL</button>
      </section>
    `;

    let chosenAccent = td.accent || '#00FF66';
    const previewTheme = () => {
      const cfg = {
        mode: document.getElementById('th-mode').value,
        accent: chosenAccent,
        blur: Number(document.getElementById('th-blur').value),
        opacity: Number(document.getElementById('th-opacity').value),
        radius: Number(document.getElementById('th-radius').value),
        bg_key: td.bg_key || 'preset:matrix',
      };
      document.getElementById('th-blur-v').textContent = cfg.blur + 'px';
      document.getElementById('th-opacity-v').textContent = cfg.opacity + '%';
      document.getElementById('th-radius-v').textContent = cfg.radius + 'px';
      CyberTheme.applyTheme(cfg, false);
      return cfg;
    };

    stage.querySelectorAll('#admin-swatches .swatch-btn').forEach((b) => {
      b.addEventListener('click', () => {
        chosenAccent = b.dataset.c;
        stage.querySelectorAll('#admin-swatches .swatch-btn').forEach((x) => x.classList.toggle('active', x === b));
        previewTheme();
      });
    });
    ['th-mode', 'th-blur', 'th-opacity', 'th-radius'].forEach((id) => {
      document.getElementById(id).addEventListener('input', previewTheme);
    });

    document.getElementById('st-avatar-file').addEventListener('change', async (e) => {
      const f = e.target.files[0];
      if (!f) return;
      const fd = new FormData();
      fd.append('file', f);
      try {
        const res = await BlogAPI.request('api/upload.php', { method: 'POST', body: fd });
        document.getElementById('st-avatar').value = res.url;
        BlogAPI.toast('头像已上传');
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('btn-save-all-settings').addEventListener('click', async () => {
      try {
        const themeCfg = previewTheme();
        await BlogAPI.request('api/settings.php', {
          method: 'POST',
          json: {
            theme_default: themeCfg,
            site_title: document.getElementById('st-title').value.trim(),
            terminal_prompt: document.getElementById('st-prompt').value.trim(),
            notice_text: document.getElementById('st-notice').value.trim(),
            site_launch_date: document.getElementById('st-launch').value,
            about_md: document.getElementById('st-about').value,
            profile: {
              display_name: document.getElementById('st-owner').value.trim(),
              status_text: document.getElementById('st-status').value.trim(),
              avatar_url: document.getElementById('st-avatar').value.trim(),
            },
          },
        });
        BlogAPI.toast('全站默认主题与站点配置已写入 MySQL');
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });
  }

  /* ==================== [03] 背景库管理 ==================== */
  async function renderBackgroundsModule(stage) {
    const data = await BlogAPI.request('api/backgrounds.php');
    const items = data.items || [];

    stage.innerHTML = `
      <div class="music-upload-grid">
        <section class="hud-card dropzone-card">
          <div class="mono" style="color:var(--accent);font-weight:700;margin-bottom:8px;">UPLOAD_LOCAL_BG // 上传本地背景</div>
          <p style="font-size:12.5px;color:var(--text-secondary);margin:0 0 12px;">支持 JPG / PNG / WEBP / GIF / MP4 / WebM，单文件严格 &le; 8MB（真实 MIME 校验）。</p>
          <form id="bg-upload-form" style="display:flex;flex-direction:column;gap:8px;">
            <input class="input-field" name="name" placeholder="背景名称（如：赛博雨夜）">
            <input class="input-field" type="file" name="file" accept="image/*,video/mp4,video/webm" required>
            <button class="btn btn-primary" type="submit">上传至 uploads/backgrounds/</button>
          </form>
        </section>

        <section class="hud-card dropzone-card">
          <div class="mono" style="color:var(--cyan);font-weight:700;margin-bottom:8px;">EXTERNAL_BG_URL // 添加外部高清视频/图片直链</div>
          <p style="font-size:12.5px;color:var(--text-secondary);margin:0 0 12px;">零占用虚拟主机 5GB 磁盘空间，适合 1080P/4K 动态视频背景。</p>
          <form id="bg-url-form" style="display:flex;flex-direction:column;gap:8px;">
            <div class="admin-form-row-split">
              <input class="input-field" name="name" placeholder="背景名称" required>
              <select class="input-field" name="type"><option value="video">视频直链</option><option value="image">图片直链</option></select>
            </div>
            <input class="input-field mono" name="media_url" placeholder="https://example.com/cyber.mp4" required>
            <button class="btn" type="submit">添加外部背景</button>
          </form>
        </section>
      </div>

      <section class="hud-card" style="padding:18px 20px;">
        <div class="mono" style="color:var(--cyan);font-size:13px;margin-bottom:14px;">BACKGROUND_LIBRARY // 背景库 (${items.length})</div>
        <div class="bg-lib-grid">
          ${items
            .map(
              (b) => `
              <div class="hud-card" style="padding:12px;border-color:${b.is_active ? 'var(--accent)' : 'var(--border-subtle)'};">
                <div style="height:100px;border-radius:8px;overflow:hidden;background:#081320;margin-bottom:10px;display:grid;place-items:center;">
                  ${
                    b.type === 'image'
                      ? `<img src="${BlogAPI.escapeHtml(b.media_url)}" style="width:100%;height:100%;object-fit:cover;">`
                      : b.type === 'video'
                      ? `<video src="${BlogAPI.escapeHtml(b.media_url)}" muted loop playsinline style="width:100%;height:100%;object-fit:cover;"></video>`
                      : `<span class="mono" style="color:var(--accent);">${BlogAPI.escapeHtml(b.media_url)}</span>`
                  }
                </div>
                <div style="font-weight:700;font-size:13.5px;margin-bottom:4px;">${BlogAPI.escapeHtml(b.name)}</div>
                <div class="mono" style="font-size:11px;color:var(--text-muted);margin-bottom:10px;">${b.source_type.toUpperCase()} · ${b.file_size ? BlogAPI.formatBytes(b.file_size) : '0 B'}</div>
                <div style="display:flex;gap:6px;">
                  <button class="btn ${b.is_active ? 'btn-primary' : ''}" style="flex:1;padding:5px 8px;font-size:12px;" data-act-bg="${b.id}">${b.is_active ? '当前默认 ✓' : '设为默认'}</button>
                  ${b.source_type !== 'builtin' ? `<button class="btn btn-danger" style="padding:5px 8px;font-size:12px;" data-del-bg="${b.id}">删除</button>` : ''}
                </div>
              </div>`
            )
            .join('')}
        </div>
      </section>
    `;

    document.getElementById('bg-upload-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await BlogAPI.request('api/backgrounds.php?action=upload', { method: 'POST', body: new FormData(e.target) });
        BlogAPI.toast('本地背景上传成功');
        renderBackgroundsModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('bg-url-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        await BlogAPI.request('api/backgrounds.php?action=add_url', {
          method: 'POST',
          json: { name: fd.get('name'), type: fd.get('type'), media_url: fd.get('media_url') },
        });
        BlogAPI.toast('外部背景已添加');
        renderBackgroundsModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    stage.querySelectorAll('[data-act-bg]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const res = await BlogAPI.request('api/backgrounds.php?action=activate', {
          method: 'POST',
          json: { id: Number(btn.dataset.actBg) },
        });
        CyberTheme.applyTheme({ ...CyberTheme.getCurrent(), bg_key: res.bg_key }, false);
        BlogAPI.toast('已设为全站默认背景');
        renderBackgroundsModule(stage);
      });
    });

    stage.querySelectorAll('[data-del-bg]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        if (!confirm('确认删除背景记录并同步删除服务器物理文件？')) return;
        await BlogAPI.request('api/backgrounds.php?id=' + btn.dataset.delBg, { method: 'DELETE' });
        BlogAPI.toast('背景已删除并释放空间');
        renderBackgroundsModule(stage);
      });
    });
  }

  /* ==================== [04] 本地音乐库（上传/外链/酷狗概念版扫码+防封号/拖拽排序/试听/物理删除） ==================== */
  async function renderMusicModule(stage) {
    stopKgPoll();
    const [data, kgStatus] = await Promise.all([
      BlogAPI.request('api/music.php'),
      BlogAPI.request('api/kugou.php?action=status').catch(() => ({ connected: false, guard: {} })),
    ]);
    const tracks = data.items || [];
    const kgGuard = kgStatus.guard || {};

    stage.innerHTML = `
      <div class="music-upload-grid">
        <section class="hud-card dropzone-card">
          <div class="mono" style="color:var(--accent);font-weight:700;margin-bottom:8px;">&#9835; 上传本地音频（支持 MP3/M4A/OGG &le; 8MB）</div>
          <form id="music-upload-form" style="display:flex;flex-direction:column;gap:8px;">
            <div class="admin-form-row-2">
              <input class="input-field" name="title" placeholder="歌名（留空取文件名）">
              <input class="input-field" name="artist" placeholder="歌手">
            </div>
            <label class="form-label">音频文件（MP3 / M4A / OGG，&le; 8MB）*</label>
            <input class="input-field" type="file" name="audio" accept=".mp3,.m4a,.ogg,audio/*" required>
            <div class="admin-form-row-2">
              <div><label class="form-label">歌词文件 (.lrc 选填)</label><input class="input-field" type="file" name="lrc" accept=".lrc,.txt"></div>
              <div><label class="form-label">专辑封面 (选填)</label><input class="input-field" type="file" name="cover" accept="image/*"></div>
            </div>
            <button class="btn btn-primary" type="submit">上传本地音轨至 uploads/music/</button>
          </form>
        </section>

        <section class="hud-card dropzone-card">
          <div class="mono" style="color:var(--cyan);font-weight:700;margin-bottom:8px;">&#128279; 导入外部音频 URL（零占用主机空间）</div>
          <form id="music-url-form" style="display:flex;flex-direction:column;gap:8px;">
            <div class="admin-form-row-2">
              <input class="input-field" name="title" placeholder="歌名 *" required>
              <input class="input-field" name="artist" placeholder="歌手">
            </div>
            <input class="input-field mono" name="audio_url" placeholder="音频直链 https://...mp3 *" required>
            <input class="input-field mono" name="cover_url" placeholder="封面图片 URL（选填）">
            <textarea class="input-field mono" name="lrc_content" rows="2" placeholder="粘贴 LRC 歌词文本（如 [00:01.00]夜空中最亮的星...）"></textarea>
            <button class="btn" type="submit">添加外部音频直链</button>
          </form>
        </section>
      </div>

      <!-- 酷狗音乐概念版扫码绑定 + 5 层防封号保护面板 -->
      <section class="hud-card" style="padding:18px 20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
          <div>
            <div class="mono" style="font-size:13px;color:var(--accent);font-weight:700;">KUGOU_LITE_BRIDGE // 酷狗概念版扫码绑定 &amp; 5层防封号护盾</div>
            <div class="mono" style="font-size:12px;color:var(--text-secondary);margin-top:4px;">
              ${
                kgStatus.connected
                  ? `<span style="color:var(--accent);">● 已绑定</span> ${BlogAPI.escapeHtml(kgStatus.nickname || '')} (${BlogAPI.escapeHtml(kgStatus.userid_masked || '')}) · 今日取链 ${kgGuard.today_play_calls || 0} 次`
                  : '<span style="color:var(--warning);">○ 未绑定</span> 请使用手机「酷狗概念版」App 扫码绑定（独立设备指纹 dfid + 仅服务端存储）'
              }
              · ${kgStatus.device_registered ? '<span style="color:var(--cyan);">DFID已固化</span>' : 'DFID待注册'}
              · ${kgGuard.circuit_active ? '<span style="color:var(--danger);">熔断冷却中</span>' : '<span style="color:var(--accent);">熔断护盾正常</span>'}
            </div>
          </div>
          <div style="display:flex;flex-wrap:wrap;gap:8px;">
            <button class="btn btn-primary" id="btn-kg-qr-login">酷狗概念版扫码登录</button>
            ${kgStatus.connected ? '<button class="btn" id="btn-kg-refresh-token">续期 Token</button>' : ''}
            <button class="btn" id="btn-kg-guard-toggle">防封号策略</button>
            ${kgGuard.circuit_active ? '<button class="btn btn-danger" id="btn-kg-reset-circuit">手动解除熔断</button>' : ''}
            ${kgStatus.connected ? '<button class="btn btn-danger" id="btn-kg-unbind">解绑账号</button>' : ''}
          </div>
        </div>

        <div id="kg-qr-box" style="display:none;padding:16px;border-radius:10px;background:var(--bg-subtle);border:1px solid var(--border-accent);margin-bottom:14px;text-align:center;">
          <img id="kg-qr-img" src="" alt="酷狗概念版扫码二维码" style="width:184px;height:184px;border-radius:10px;background:#fff;padding:8px;display:inline-block;">
          <div class="mono" id="kg-qr-msg" style="margin-top:10px;font-size:12.5px;color:var(--accent);">正在注册固定设备指纹并获取二维码...</div>
          <div id="kg-qr-link-wrap" style="margin-top:6px;font-size:11.5px;"></div>
          <button class="btn" id="btn-kg-qr-cancel" style="margin-top:8px;padding:4px 12px;font-size:12px;">取消扫码</button>
        </div>

        <form id="kg-guard-form" style="display:none;padding:14px;border-radius:10px;background:var(--bg-subtle);border:1px solid var(--border-subtle);margin-bottom:14px;">
          <div class="mono" style="font-size:12px;color:var(--cyan);margin-bottom:10px;">ANTI_BAN_SHIELD // 5 层防封号配置（固定 DFID + 搜歌零 Token + 20分钟缓存 + 限流 + 自动熔断）</div>
          <div style="display:flex;flex-wrap:wrap;gap:16px;align-items:center;margin-bottom:10px;font-size:13px;">
            <label style="display:inline-flex;align-items:center;gap:6px;"><input type="checkbox" name="allow_guest_search" ${kgGuard.allow_guest_search !== false ? 'checked' : ''} style="accent-color:var(--accent);"> 允许前台访客搜歌（不带个人 Token）</label>
            <label style="display:inline-flex;align-items:center;gap:6px;"><input type="checkbox" name="allow_guest_play" ${kgGuard.allow_guest_play !== false ? 'checked' : ''} style="accent-color:var(--accent);"> 允许前台访客播放酷狗音源（关闭=仅管理员可播，最安全）</label>
            <label style="display:inline-flex;align-items:center;gap:6px;"><input type="checkbox" name="allow_guest_playlists" ${kgGuard.allow_guest_playlists !== false ? 'checked' : ''} style="accent-color:var(--accent);"> 允许前台展示我的酷狗歌单与收藏列表</label>
          </div>
          <div class="admin-guard-grid">
            <div><label class="form-label">单 IP 每分钟取链上限</label><input class="input-field mono" type="number" name="ip_rpm_limit" min="2" max="30" value="${kgGuard.ip_rpm_limit || 8}"></div>
            <div><label class="form-label">全站每分钟总请求上限</label><input class="input-field mono" type="number" name="global_rpm_limit" min="5" max="60" value="${kgGuard.global_rpm_limit || 25}"></div>
            <button class="btn btn-primary" type="submit">保存防封号策略</button>
          </div>
        </form>

        <div class="kg-admin-search-row">
          <input id="admin-kg-search-input" class="input-field" placeholder="搜索酷狗概念版歌曲（歌名 / 歌手），可试听、收藏到酷狗「我喜欢」或一键加入站内歌单...">
          <button class="btn btn-primary" id="btn-admin-kg-search">搜歌</button>
        </div>
        <div id="admin-kg-results" style="margin-bottom:12px;"></div>

        ${
          kgStatus.connected
            ? `<div style="border-top:1px solid var(--border-subtle);padding-top:12px;margin-top:8px;">
                 <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
                   <span class="mono" style="font-size:12px;color:var(--cyan);">KUGOU_PLAYLISTS // 我的酷狗歌单与「我喜欢」</span>
                   <button class="btn" id="btn-load-kg-playlists" style="padding:4px 10px;font-size:12px;">拉取我的歌单</button>
                 </div>
                 <div id="admin-kg-playlists-area" class="mono" style="font-size:12px;color:var(--text-muted);">点击右侧「拉取我的歌单」查看自建/收藏歌单并一键同步到博客站内</div>
               </div>`
            : ''
        }
      </section>

      <section class="hud-card" style="padding:18px 20px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
          <span class="mono" style="font-size:13px;color:var(--cyan);">MUSIC_LIBRARY // 曲库列表（按住行可拖拽排序）</span>
          <span class="mono" style="font-size:12px;color:var(--text-muted);">共 ${tracks.length} 首</span>
        </div>
        <div style="overflow-x:auto;">
          <table class="admin-table mobile-cards">
            <thead>
              <tr><th style="width:36px;">序</th><th>歌曲与歌手</th><th>来源</th><th>体积</th><th>歌词</th><th>操作</th></tr>
            </thead>
            <tbody id="music-tbody">
              ${
                tracks.length
                  ? tracks
                      .map(
                        (t, idx) => `
                        <tr class="drag-row" draggable="true" data-track-id="${t.id}">
                          <td data-label="序号" class="mono" style="color:var(--text-muted);">&#9776; ${idx + 1}</td>
                          <td data-label="歌曲">
                            <div style="display:flex;align-items:center;gap:10px;">
                              <div class="mini-cover" style="width:34px;height:34px;">${t.cover_url ? `<img src="${BlogAPI.escapeHtml(t.cover_url)}" style="width:100%;height:100%;object-fit:cover;">` : '&#9835;'}</div>
                              <div style="text-align:left;">
                                <div style="font-weight:700;">${BlogAPI.escapeHtml(t.title)}</div>
                                <div style="font-size:12px;color:var(--text-muted);">${BlogAPI.escapeHtml(t.artist)}</div>
                              </div>
                            </div>
                          </td>
                          <td data-label="来源"><span class="pill ${String(t.audio_url || '').startsWith('kugou://') ? '' : t.source_type === 'local' ? '' : 'pill-cyan'}">${String(t.audio_url || '').startsWith('kugou://') ? 'KUGOU_LITE' : t.source_type.toUpperCase()}</span></td>
                          <td data-label="体积" class="mono">${t.file_size ? BlogAPI.formatBytes(t.file_size) : '0 B'}</td>
                          <td data-label="歌词">
                            <button class="btn" style="padding:4px 9px;font-size:11.5px;" data-edit-lrc="${t.id}">
                              ${t.has_lyrics ? '<span style="color:var(--accent);">✓ 已配置</span>' : '+ 编辑 LRC'}
                            </button>
                          </td>
                          <td data-label="操作">
                            <button class="btn" style="padding:4px 10px;font-size:12px;" data-play-track="${t.id}" data-audio-url="${BlogAPI.escapeHtml(t.audio_url)}" data-title="${BlogAPI.escapeHtml(t.title)}" data-artist="${BlogAPI.escapeHtml(t.artist)}" data-dur="${t.duration_sec || 0}">
                              ${playingTrackId === t.id && !previewAudio.paused ? '停止' : '试听'}
                            </button>
                            <button class="btn btn-danger" style="padding:4px 10px;font-size:12px;" data-del-track="${t.id}">删除</button>
                          </td>
                        </tr>`
                      )
                      .join('')
                  : '<tr><td colspan="6" class="mono" style="text-align:center;color:var(--text-muted);padding:24px;">暂无曲目，请从上方上传、导入或从酷狗概念版搜歌添加</td></tr>'
              }
            </tbody>
          </table>
        </div>
      </section>
    `;

    // 酷狗概念版扫码与防封号策略控制
    const qrBox = document.getElementById('kg-qr-box');
    const qrImg = document.getElementById('kg-qr-img');
    const qrMsg = document.getElementById('kg-qr-msg');
    const qrLinkWrap = document.getElementById('kg-qr-link-wrap');

    document.getElementById('btn-kg-qr-login').addEventListener('click', async () => {
      stopKgPoll();
      qrBox.style.display = 'block';
      qrImg.style.display = 'none';
      qrLinkWrap.innerHTML = '';
      qrMsg.textContent = '正在向酷狗服务器注册固定设备指纹 (dfid) 并生成概念版二维码...';
      try {
        const res = await BlogAPI.request('api/kugou.php?action=qr_create', { method: 'POST', json: {} });
        const imgSrc = res.qr_image_base64 || res.qr_image_url || '';
        if (imgSrc) {
          qrImg.src = imgSrc;
          qrImg.style.display = 'inline-block';
        }
        if (res.qr_scan_url) {
          qrLinkWrap.innerHTML = `<a href="${BlogAPI.escapeHtml(res.qr_scan_url)}" target="_blank" rel="noopener" class="mono" style="color:var(--cyan);">若二维码未显示，点此打开酷狗官方扫码页 &rarr;</a>`;
        }
        qrMsg.textContent = '请打开手机「酷狗概念版」App 扫描上方二维码（3 秒节流轮询）';

        kgPollTimer = setInterval(async () => {
          try {
            const st = await BlogAPI.request('api/kugou.php?action=qr_check');
            qrMsg.textContent = st.message || '等待扫码...';
            if (st.state === 'confirmed') {
              stopKgPoll();
              BlogAPI.toast('酷狗概念版绑定成功：' + (st.nickname || st.userid_masked));
              renderMusicModule(stage);
            } else if (st.state === 'expired') {
              stopKgPoll();
              BlogAPI.toast(st.message, true);
            }
          } catch (pe) {
            stopKgPoll();
            qrMsg.textContent = '轮询出错：' + pe.message;
          }
        }, 3200);
      } catch (err) {
        qrMsg.textContent = '获取二维码失败：' + err.message;
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('btn-kg-qr-cancel').addEventListener('click', () => {
      stopKgPoll();
      qrBox.style.display = 'none';
    });

    const guardForm = document.getElementById('kg-guard-form');
    document.getElementById('btn-kg-guard-toggle').addEventListener('click', () => {
      guardForm.style.display = guardForm.style.display === 'none' ? 'block' : 'none';
    });
    guardForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        await BlogAPI.request('api/kugou.php?action=guard_config', {
          method: 'POST',
          json: {
            allow_guest_search: fd.get('allow_guest_search') === 'on',
            allow_guest_play: fd.get('allow_guest_play') === 'on',
            allow_guest_playlists: fd.get('allow_guest_playlists') === 'on',
            ip_rpm_limit: Number(fd.get('ip_rpm_limit') || 8),
            global_rpm_limit: Number(fd.get('global_rpm_limit') || 25),
          },
        });
        BlogAPI.toast('防封号策略已保存');
        renderMusicModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    const resetCircuitBtn = document.getElementById('btn-kg-reset-circuit');
    if (resetCircuitBtn) {
      resetCircuitBtn.addEventListener('click', async () => {
        await BlogAPI.request('api/kugou.php?action=guard_config', { method: 'POST', json: { reset_circuit: true } });
        BlogAPI.toast('已手动解除熔断冷却');
        renderMusicModule(stage);
      });
    }

    const unbindKgBtn = document.getElementById('btn-kg-unbind');
    if (unbindKgBtn) {
      unbindKgBtn.addEventListener('click', async () => {
        if (!confirm('确认解绑酷狗概念版账号并清空服务端 Token？')) return;
        await BlogAPI.request('api/kugou.php?action=logout', { method: 'POST', json: {} });
        BlogAPI.toast('已解绑酷狗账号');
        renderMusicModule(stage);
      });
    }

    const refreshTokenBtn = document.getElementById('btn-kg-refresh-token');
    if (refreshTokenBtn) {
      refreshTokenBtn.addEventListener('click', async () => {
        try {
          const r = await BlogAPI.request('api/kugou.php?action=refresh_token', { method: 'POST', json: {} });
          BlogAPI.toast('Token 续期成功（更新于 ' + (r.updated_at || '刚刚') + '）');
          renderMusicModule(stage);
        } catch (err) {
          BlogAPI.toast(err.message, true);
        }
      });
    }

    const loadPlBtn = document.getElementById('btn-load-kg-playlists');
    if (loadPlBtn) {
      loadPlBtn.addEventListener('click', async () => {
        const area = document.getElementById('admin-kg-playlists-area');
        area.innerHTML = '<span style="color:var(--cyan);">正在从酷狗加载歌单列表...</span>';
        try {
          const res = await BlogAPI.request('api/kugou.php?action=playlists&refresh=1');
          const pls = res.items || [];
          if (!pls.length) {
            area.textContent = '未获取到歌单列表';
            return;
          }
          area.innerHTML = `
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
              ${pls
                .map(
                  (pl, idx) => `
                  <button class="btn" style="padding:5px 11px;font-size:12px;" data-admin-pl="${idx}">
                    ${pl.is_fav ? '&#9829; ' : ''}${BlogAPI.escapeHtml(pl.name)} (${pl.count})
                  </button>`
                )
                .join('')}
            </div>
            <div id="admin-kg-pl-tracks"></div>
          `;

          area.querySelectorAll('[data-admin-pl]').forEach((pb) => {
            pb.addEventListener('click', async () => {
              const pl = pls[Number(pb.dataset.adminPl)];
              const tBox = document.getElementById('admin-kg-pl-tracks');
              tBox.innerHTML = '<span style="color:var(--cyan);">正在读取歌单曲目...</span>';
              try {
                const tr = await BlogAPI.request('api/kugou.php?action=playlist_tracks&id=' + encodeURIComponent(pl.global_collection_id));
                const songs = tr.items || [];
                tBox.innerHTML = `
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <strong style="color:var(--accent);">${BlogAPI.escapeHtml(pl.name)} (${songs.length} 首)</strong>
                    <button class="btn btn-primary" id="btn-sync-whole-pl" style="padding:4px 12px;font-size:12px;">一键同步整单至博客站内歌单</button>
                  </div>
                  <div style="max-height:240px;overflow-y:auto;">
                    ${songs
                      .slice(0, 30)
                      .map(
                        (s, si) => `
                        <div class="archive-item" style="margin-bottom:5px;padding:7px 10px;">
                          <div><strong>${BlogAPI.escapeHtml(s.title)}</strong> <span style="color:var(--text-muted);">- ${BlogAPI.escapeHtml(s.artist)}</span></div>
                          <div style="display:flex;gap:6px;">
                            <button class="btn" style="padding:3px 8px;font-size:11px;" data-pl-prev="${si}">试听</button>
                            <button class="btn btn-primary" style="padding:3px 8px;font-size:11px;" data-pl-imp="${si}">+ 入库</button>
                          </div>
                        </div>`
                      )
                      .join('')}
                  </div>
                `;
                document.getElementById('btn-sync-whole-pl').addEventListener('click', async () => {
                  const sy = await BlogAPI.request('api/kugou.php?action=sync_playlist', {
                    method: 'POST',
                    json: { global_collection_id: pl.global_collection_id },
                  });
                  BlogAPI.toast(`同步完成：新增 ${sy.added} 首，跳过已存在 ${sy.skipped} 首`);
                  syncGlobalPlayerPlaylist();
                  renderMusicModule(stage);
                });
                tBox.querySelectorAll('[data-pl-prev]').forEach((b) => {
                  b.addEventListener('click', async () => {
                    const s = songs[Number(b.dataset.plPrev)];
                    const qs = new URLSearchParams({ action: 'play_url', hash: s.hash, album_id: s.album_id, album_audio_id: String(s.album_audio_id), keyword: `${s.artist} - ${s.title}`, duration: String(s.duration) });
                    const p = await BlogAPI.request('api/kugou.php?' + qs.toString());
                    previewAudio.src = p.audio_url;
                    previewAudio.play().catch(() => {});
                    BlogAPI.toast('正在试听：' + s.title);
                  });
                });
                tBox.querySelectorAll('[data-pl-imp]').forEach((b) => {
                  b.addEventListener('click', async () => {
                    const s = songs[Number(b.dataset.plImp)];
                    await BlogAPI.request('api/kugou.php?action=collect', { method: 'POST', json: Object.assign({ target: 'site' }, s) });
                    BlogAPI.toast('已加入站内歌单：' + s.title);
                    syncGlobalPlayerPlaylist();
                    renderMusicModule(stage);
                  });
                });
              } catch (err) {
                tBox.innerHTML = `<span style="color:var(--danger);">${BlogAPI.escapeHtml(err.message)}</span>`;
              }
            });
          });
        } catch (err) {
          area.innerHTML = `<span style="color:var(--danger);">${BlogAPI.escapeHtml(err.message)}</span>`;
        }
      });
    }

    const runAdminKgSearch = async () => {
      const q = document.getElementById('admin-kg-search-input').value.trim();
      const outEl = document.getElementById('admin-kg-results');
      if (!q) return;
      outEl.innerHTML = '<div class="mono" style="font-size:12px;color:var(--cyan);padding:10px;">正在搜索酷狗概念版曲库...</div>';
      try {
        const res = await BlogAPI.request('api/kugou.php?action=search&num=12&q=' + encodeURIComponent(q));
        const list = res.items || [];
        if (!list.length) {
          outEl.innerHTML = '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:10px;">未搜索到歌曲</div>';
          return;
        }
        outEl.innerHTML = `
          <div style="overflow-x:auto;">
            <table class="admin-table mobile-cards">
              <thead><tr><th>歌曲</th><th>歌手 / 专辑</th><th>时长</th><th>操作</th></tr></thead>
              <tbody>
                ${list
                  .map(
                    (s, i) => `
                    <tr>
                      <td data-label="歌曲">
                        <div style="display:flex;align-items:center;gap:8px;">
                          <div class="mini-cover" style="width:30px;height:30px;">${s.cover ? `<img src="${BlogAPI.escapeHtml(s.cover)}" style="width:100%;height:100%;object-fit:cover;">` : '&#9835;'}</div>
                          <strong>${s.is_vip ? '<span class="mono" style="color:var(--warning);font-size:10px;margin-right:4px;">[VIP]</span>' : ''}${BlogAPI.escapeHtml(s.title)}</strong>
                        </div>
                      </td>
                      <td data-label="歌手" style="font-size:12px;color:var(--text-secondary);">${BlogAPI.escapeHtml(s.artist)}${s.album ? ' · ' + BlogAPI.escapeHtml(s.album) : ''}</td>
                      <td data-label="时长" class="mono" style="font-size:12px;">${s.duration ? BlogAPI.formatTime(s.duration) : '--:--'}</td>
                      <td data-label="操作">
                        <button class="btn" style="padding:4px 9px;font-size:12px;" data-kg-preview="${i}">试听</button>
                        <button class="btn" style="padding:4px 9px;font-size:12px;color:#FF4D79;" data-kg-fav-both="${i}" title="保存站内并同步酷狗我喜欢">&#9829; 收藏</button>
                        <button class="btn btn-primary" style="padding:4px 9px;font-size:12px;" data-kg-import="${i}">+ 站内歌单</button>
                      </td>
                    </tr>`
                  )
                  .join('')}
              </tbody>
            </table>
          </div>
        `;

        outEl.querySelectorAll('[data-kg-preview]').forEach((b) => {
          b.addEventListener('click', async () => {
            const s = list[Number(b.dataset.kgPreview)];
            try {
              const qs = new URLSearchParams({
                action: 'play_url',
                hash: s.hash,
                album_id: s.album_id || '0',
                album_audio_id: String(s.album_audio_id || 0),
                keyword: `${s.artist} - ${s.title}`,
                duration: String(s.duration || 0),
              });
              const p = await BlogAPI.request('api/kugou.php?' + qs.toString());
              previewAudio.src = p.audio_url;
              previewAudio.play().catch((e) => BlogAPI.toast('试听受阻：' + e.message, true));
              BlogAPI.toast(`正在试听：${s.title}${p.cached ? ' (缓存命中)' : ''}`);
            } catch (err) {
              BlogAPI.toast(err.message, true);
            }
          });
        });

        outEl.querySelectorAll('[data-kg-fav-both]').forEach((b) => {
          b.addEventListener('click', async () => {
            const s = list[Number(b.dataset.kgFavBoth)];
            try {
              const r = await BlogAPI.request('api/kugou.php?action=collect', { method: 'POST', json: Object.assign({ target: 'both' }, s) });
              BlogAPI.toast(r.kugou_saved ? `已双端收藏（站内+酷狗我喜欢）：${s.title}` : `已收藏入库（${r.kugou_msg || '站内歌单'}）：${s.title}`);
              syncGlobalPlayerPlaylist();
              renderMusicModule(stage);
            } catch (err) {
              BlogAPI.toast(err.message, true);
            }
          });
        });

        outEl.querySelectorAll('[data-kg-import]').forEach((b) => {
          b.addEventListener('click', async () => {
            const s = list[Number(b.dataset.kgImport)];
            try {
              await BlogAPI.request('api/kugou.php?action=collect', { method: 'POST', json: Object.assign({ target: 'site' }, s) });
              BlogAPI.toast(`已加入站内歌单（自动同步 LRC 歌词）：${s.title}`);
              syncGlobalPlayerPlaylist();
              renderMusicModule(stage);
            } catch (err) {
              BlogAPI.toast(err.message, true);
            }
          });
        });
      } catch (err) {
        outEl.innerHTML = `<div class="mono" style="font-size:12px;color:var(--danger);padding:10px;">${BlogAPI.escapeHtml(err.message)}</div>`;
      }
    };

    document.getElementById('btn-admin-kg-search').addEventListener('click', runAdminKgSearch);
    document.getElementById('admin-kg-search-input').addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        runAdminKgSearch();
      }
    });

    document.getElementById('music-upload-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await BlogAPI.request('api/music.php?action=upload', { method: 'POST', body: new FormData(e.target) });
        BlogAPI.toast('音频上传成功');
        syncGlobalPlayerPlaylist();
        renderMusicModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('music-url-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        await BlogAPI.request('api/music.php?action=add_url', {
          method: 'POST',
          json: {
            title: fd.get('title'),
            artist: fd.get('artist'),
            audio_url: fd.get('audio_url'),
            cover_url: fd.get('cover_url'),
            lrc_content: fd.get('lrc_content'),
          },
        });
        BlogAPI.toast('外部音频已加入歌单');
        syncGlobalPlayerPlaylist();
        renderMusicModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    // 试听按钮（支持本地音频、外部直链与 kugou:// 动态解析）
    stage.querySelectorAll('[data-play-track]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.dataset.playTrack);
        if (playingTrackId === id && !previewAudio.paused) {
          previewAudio.pause();
          playingTrackId = 0;
          btn.textContent = '试听';
        } else {
          try {
            let src = btn.dataset.audioUrl || '';
            if (src.startsWith('kugou://')) {
              const raw = src.slice('kugou://'.length);
              const [hash, qsRaw] = raw.split('?');
              const sp = new URLSearchParams(qsRaw || '');
              const qs = new URLSearchParams({
                action: 'play_url',
                hash: hash || '',
                album_id: sp.get('album_id') || '0',
                album_audio_id: sp.get('album_audio_id') || '0',
                keyword: `${btn.dataset.artist || ''} - ${btn.dataset.title || ''}`,
                duration: String(btn.dataset.dur || 0),
              });
              const res = await BlogAPI.request('api/kugou.php?' + qs.toString());
              src = res.audio_url;
            }
            previewAudio.src = src;
            previewAudio.play().catch((err) => BlogAPI.toast('试听失败：' + err.message, true));
            playingTrackId = id;
            stage.querySelectorAll('[data-play-track]').forEach((b) => (b.textContent = '试听'));
            btn.textContent = '停止';
          } catch (err) {
            BlogAPI.toast(err.message, true);
          }
        }
      });
    });

    // 编辑 LRC 歌词
    stage.querySelectorAll('[data-edit-lrc]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.dataset.editLrc);
        const track = tracks.find((t) => t.id === id);
        if (!track) return;
        const nextLrc = window.prompt(`编辑《${track.title}》的 LRC 歌词文本：`, track.lrc_content || '[00:01.00]请输入歌词');
        if (nextLrc === null) return;
        await BlogAPI.request('api/music.php?action=update', {
          method: 'POST',
          json: { id, title: track.title, artist: track.artist, lrc_content: nextLrc, duration_sec: track.duration_sec },
        });
        BlogAPI.toast('LRC 歌词已更新');
        syncGlobalPlayerPlaylist();
        renderMusicModule(stage);
      });
    });

    // 删除音轨（同步物理删除服务器文件）
    stage.querySelectorAll('[data-del-track]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        if (!confirm('确认删除该曲目并同步物理删除服务器音频与封面文件？')) return;
        await BlogAPI.request('api/music.php?id=' + btn.dataset.delTrack, { method: 'DELETE' });
        BlogAPI.toast('音轨与物理文件已删除');
        syncGlobalPlayerPlaylist();
        renderMusicModule(stage);
      });
    });

    // HTML5 拖拽排序并实时持久化
    const tbody = document.getElementById('music-tbody');
    let dragEl = null;
    tbody.querySelectorAll('.drag-row').forEach((row) => {
      row.addEventListener('dragstart', () => {
        dragEl = row;
        row.classList.add('dragging');
      });
      row.addEventListener('dragend', async () => {
        row.classList.remove('dragging');
        tbody.querySelectorAll('.drag-row').forEach((r) => r.classList.remove('drag-over'));
        const ids = Array.from(tbody.querySelectorAll('.drag-row')).map((r) => Number(r.dataset.trackId));
        if (ids.length > 1) {
          try {
            await BlogAPI.request('api/music.php?action=reorder', { method: 'POST', json: { ids } });
            BlogAPI.toast('歌单顺序已保存');
            syncGlobalPlayerPlaylist();
          } catch (err) {
            BlogAPI.toast(err.message, true);
          }
        }
      });
      row.addEventListener('dragover', (e) => {
        e.preventDefault();
        if (!dragEl || dragEl === row) return;
        row.classList.add('drag-over');
        const rect = row.getBoundingClientRect();
        const after = e.clientY > rect.top + rect.height / 2;
        tbody.insertBefore(dragEl, after ? row.nextSibling : row);
      });
      row.addEventListener('dragleave', () => row.classList.remove('drag-over'));
    });
  }

  /* ==================== [05] 空间监控、每月流量配额与备份 ==================== */
  async function renderStorageModule(stage) {
    const st = await BlogAPI.request('api/storage.php');
    const pct = Math.min(100, Number(st.usage_percent || 0));
    const r = 56;
    const circ = 2 * Math.PI * r;
    const offset = circ * (1 - pct / 100);
    const bk = st.auto_backup || {};
    const last = bk.last_backup;
    const statusMap = { verified: '校验成功 ✓', exported: '已导出待校验', failed: '校验失败' };

    const tr = st.traffic || {};
    const trPct = Math.min(100, Number(tr.usage_percent || 0));
    const trOffset = circ * (1 - trPct / 100);
    const trQuotaGb = Math.max(1, Math.round(((tr.quota_bytes || 50 * 1024 * 1024 * 1024) / (1024 * 1024 * 1024)) * 100) / 100);
    const trBaseMb = Math.max(0, Math.round(((tr.baseline_bytes || 0) / (1024 * 1024)) * 100) / 100);
    const trDays = Array.isArray(tr.daily_series) ? tr.daily_series : [];
    const maxDayBytes = Math.max(1, ...trDays.map((d) => Number(d.bytes || 0)));

    stage.innerHTML = `
      <div class="storage-grid-2">
        <!-- 卡片 1: DISK_QUOTA 5GB 环形空间监控 -->
        <section class="hud-card" style="padding:20px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <span class="mono" style="font-size:13px;color:var(--accent);font-weight:700;">DISK_QUOTA // 网站 5GB 磁盘空间监控</span>
            <button class="btn btn-primary" id="btn-clean-orphans" style="padding:5px 11px;font-size:12px;">
              清理未引用附件 (${st.orphans.count})
            </button>
          </div>
          <div class="quota-body">
            <div class="donut-wrap">
              <svg width="140" height="140" viewBox="0 0 140 140">
                <circle cx="70" cy="70" r="${r}" fill="none" stroke="rgba(255,255,255,0.1)" stroke-width="12"/>
                <circle cx="70" cy="70" r="${r}" fill="none" stroke="var(--accent)" stroke-width="12"
                        stroke-linecap="round" stroke-dasharray="${circ.toFixed(1)}" stroke-dashoffset="${offset.toFixed(1)}"/>
              </svg>
              <div class="donut-center">
                <div class="donut-pct">${pct.toFixed(1)}%</div>
                <div style="font-size:10px;color:var(--text-muted);">5.00 GB</div>
              </div>
            </div>

            <div class="breakdown-list">
              <div class="mono" style="color:var(--cyan);font-size:13px;margin-bottom:4px;">
                USED: ${BlogAPI.formatBytes(st.total_used_bytes)} / ${BlogAPI.formatBytes(st.quota_bytes)}
              </div>
              <div class="breakdown-row"><span>文章与图片</span><strong class="mono">${BlogAPI.formatBytes(st.breakdown.attachments.bytes)}</strong></div>
              <div class="breakdown-row"><span>本地背景</span><strong class="mono">${BlogAPI.formatBytes(st.breakdown.backgrounds.bytes)}</strong></div>
              <div class="breakdown-row"><span>本地音乐库</span><strong class="mono">${BlogAPI.formatBytes(st.breakdown.music.bytes)}</strong></div>
              <div class="breakdown-row"><span>数据库</span><strong class="mono">${BlogAPI.formatBytes(st.breakdown.database.bytes)}</strong></div>
              <div class="breakdown-row"><span>总文件数</span><strong class="mono" style="color:var(--accent);">${st.total_inodes} Inodes</strong></div>
              <div class="breakdown-row"><span>未引用孤儿文件</span><strong class="mono" style="color:${st.orphans.count ? 'var(--warning)' : 'var(--text-muted)'};">${st.orphans.count} 个 (${BlogAPI.formatBytes(st.orphans.bytes)})</strong></div>
            </div>
          </div>
        </section>

        <!-- 卡片 2: TRAFFIC_QUOTA 每月总流量与已使用流量监控 -->
        <section class="hud-card" style="padding:20px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <span class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;">TRAFFIC_QUOTA // ${BlogAPI.escapeHtml(tr.month || '')} 月度流量监控</span>
            <button class="btn" id="btn-toggle-traffic-cfg" style="padding:5px 11px;font-size:12px;">调整月配额 / 校准</button>
          </div>
          <div class="quota-body">
            <div class="donut-wrap">
              <svg width="140" height="140" viewBox="0 0 140 140">
                <circle cx="70" cy="70" r="${r}" fill="none" stroke="rgba(255,255,255,0.1)" stroke-width="12"/>
                <circle cx="70" cy="70" r="${r}" fill="none" stroke="var(--cyan)" stroke-width="12"
                        stroke-linecap="round" stroke-dasharray="${circ.toFixed(1)}" stroke-dashoffset="${trOffset.toFixed(1)}"/>
              </svg>
              <div class="donut-center">
                <div class="donut-pct" style="color:var(--cyan);">${trPct.toFixed(2)}%</div>
                <div style="font-size:10px;color:var(--text-muted);">${trQuotaGb} GB/月</div>
              </div>
            </div>

            <div class="breakdown-list">
              <div class="mono" style="color:var(--accent);font-size:13px;margin-bottom:2px;">
                已用: ${BlogAPI.formatBytes(tr.used_bytes || 0)} / ${BlogAPI.formatBytes(tr.quota_bytes || 0)}
              </div>
              <div class="breakdown-row"><span>本月剩余流量</span><strong class="mono" style="color:var(--cyan);">${BlogAPI.formatBytes(tr.remaining_bytes || 0)}</strong></div>
              <div class="breakdown-row"><span>今日累计 / 请求数</span><strong class="mono">${BlogAPI.formatBytes(tr.today_bytes || 0)} · ${tr.requests || 0} 次</strong></div>
              <div class="breakdown-row"><span>页面 + API 流量</span><strong class="mono">${BlogAPI.formatBytes(((tr.buckets && tr.buckets.page) || 0) + ((tr.buckets && tr.buckets.api) || 0))}</strong></div>
              <div class="breakdown-row"><span>上传 + 备份导出</span><strong class="mono">${BlogAPI.formatBytes(((tr.buckets && tr.buckets.upload) || 0) + ((tr.buckets && tr.buckets.backup) || 0))}</strong></div>
              <div class="breakdown-row"><span>面板校准基数</span><strong class="mono">${BlogAPI.formatBytes(tr.baseline_bytes || 0)}</strong></div>
            </div>
          </div>

          ${
            trDays.length
              ? `<div class="traffic-daily-bars" title="最近 7 日已统计流量">
                   ${trDays
                     .map((d) => {
                       const hPct = Math.max(8, Math.round((Number(d.bytes || 0) / maxDayBytes) * 100));
                       return `<div class="traffic-day-col" title="${BlogAPI.escapeHtml(d.date)}: ${BlogAPI.formatBytes(d.bytes || 0)}">
                                 <div class="traffic-day-bar" style="height:${Math.round((hPct / 100) * 28)}px;"></div>
                                 <span class="traffic-day-lbl">${BlogAPI.escapeHtml(d.date)}</span>
                               </div>`;
                     })
                     .join('')}
                 </div>`
              : ''
          }

          <form id="traffic-cfg-form" style="display:none;margin-top:12px;padding:12px;border-radius:10px;background:var(--bg-subtle);border:1px solid var(--border-subtle);">
            <div class="admin-form-row-2" style="margin-bottom:10px;">
              <div>
                <label class="form-label">每月总流量配额 (GB)</label>
                <input class="input-field mono" type="number" step="0.5" min="1" max="102400" name="quota_gb" value="${trQuotaGb}">
              </div>
              <div>
                <label class="form-label">VistaPanel 校准偏移 (MB)</label>
                <input class="input-field mono" type="number" step="1" min="0" name="baseline_mb" value="${trBaseMb}">
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:space-between;align-items:center;">
              <button class="btn btn-primary" type="submit" style="padding:6px 12px;font-size:12px;">保存流量配置</button>
              <button class="btn btn-danger" type="button" id="btn-reset-month-traffic" style="padding:6px 12px;font-size:12px;">归零本月统计</button>
            </div>
            <div class="mono" style="font-size:11px;color:var(--text-muted);margin-top:8px;">
              实时统计经由 PHP 输出/入站（页面、API、上传、整站备份）的真实字节；静态图片直出可按主机面板读数通过校准偏移对齐。
            </div>
          </form>
        </section>
      </div>

      <div class="storage-grid-2">
        <!-- 卡片 3: SNAPSHOT_EXPORT 一键整站打包导出 -->
        <section class="hud-card backup-center-card">
          <div class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;width:100%;text-align:left;">SNAPSHOT_EXPORT // 一键整站打包导出</div>
          <div style="color:var(--cyan);opacity:0.9;">
            <svg width="58" height="58" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M12 13v8"/><path d="m8 17 4 4 4-4"/><path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"/></svg>
          </div>
          <div style="font-size:13px;color:var(--text-secondary);">
            纯 PHP PDO 导出 <code>database.sql</code> + <code>uploads/</code> 与核心源码，请求结束瞬间自动销毁临时包（服务端 0MB 残留）。
          </div>
          <button class="btn btn-primary" id="btn-export-zip" style="width:100%;padding:11px 14px;">立即打包下载整站 ZIP</button>
        </section>

        <!-- 卡片 4: AUTO_BACKUP 自动备份状态 -->
        <section class="hud-card" style="padding:20px;display:flex;flex-direction:column;justify-content:space-between;gap:14px;">
          <div class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;">AUTO_BACKUP // 自动备份状态</div>
          <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:10px;background:rgba(var(--accent-rgb),0.10);border:1px solid rgba(var(--accent-rgb),0.40);">
            <span style="width:24px;height:24px;border-radius:50%;background:var(--accent);color:#03160a;display:grid;place-items:center;font-weight:900;">✓</span>
            <strong style="color:var(--accent);font-size:15px;">${bk.enabled ? '自动备份已开启' : '自动备份已暂停'}</strong>
          </div>
          <div class="breakdown-list mono" style="font-size:12.5px;">
            <div class="breakdown-row"><span style="color:var(--text-muted);">下次备份:</span><span>${BlogAPI.escapeHtml(bk.schedule_label || '每月1日 03:00')}</span></div>
            <div class="breakdown-row"><span style="color:var(--text-muted);">上次备份:</span><span>${last ? BlogAPI.escapeHtml(last.created_at) : '尚无记录'}</span></div>
            <div class="breakdown-row"><span style="color:var(--text-muted);">备份状态:</span><span style="color:var(--accent);">${last ? (statusMap[last.status] || last.status) : '等待首次执行'}</span></div>
            <div class="breakdown-row"><span style="color:var(--text-muted);">本地目标:</span><span>E:\backup\websiteBackUp</span></div>
          </div>
        </section>
      </div>

      <section class="hud-card" style="padding:18px 20px;">
        <div class="mono" style="font-size:13px;color:var(--cyan);margin-bottom:12px;">BACKUP_AUDIT_LOGS // 最近备份记录</div>
        <div style="overflow-x:auto;">
          <table class="admin-table mobile-cards">
            <thead><tr><th>时间</th><th>触发方式</th><th>文件名</th><th>体积</th><th>状态</th><th>备注</th></tr></thead>
            <tbody>
              ${
                (bk.recent_logs || []).length
                  ? bk.recent_logs
                      .map(
                        (l) => `
                        <tr>
                          <td data-label="时间" class="mono">${BlogAPI.escapeHtml(l.created_at)}</td>
                          <td data-label="方式"><span class="pill ${l.trigger_type === 'auto_script' ? '' : 'pill-cyan'}">${l.trigger_type === 'auto_script' ? '定时脚本' : '手动导出'}</span></td>
                          <td data-label="文件" class="mono">${BlogAPI.escapeHtml(l.filename)}</td>
                          <td data-label="体积" class="mono">${BlogAPI.formatBytes(l.file_size)}</td>
                          <td data-label="状态" class="mono" style="color:var(--accent);">${statusMap[l.status] || l.status}</td>
                          <td data-label="备注" style="color:var(--text-secondary);">${BlogAPI.escapeHtml(l.note || '')}</td>
                        </tr>`
                      )
                      .join('')
                  : '<tr><td colspan="6" class="mono" style="text-align:center;color:var(--text-muted);padding:18px;">暂无备份记录</td></tr>'
              }
            </tbody>
          </table>
        </div>
      </section>
    `;

    document.getElementById('btn-clean-orphans').addEventListener('click', async () => {
      if (!st.orphans.count) {
        BlogAPI.toast('当前没有未引用的孤儿附件');
        return;
      }
      if (!confirm(`检测到 ${st.orphans.count} 个未引用文件（共 ${BlogAPI.formatBytes(st.orphans.bytes)}），确认永久清理？`)) return;
      try {
        const res = await BlogAPI.request('api/storage.php?action=cleanup_orphans', { method: 'POST', json: {} });
        BlogAPI.toast(`已清理 ${res.deleted_count} 个孤儿附件，释放 ${BlogAPI.formatBytes(res.freed_bytes)}`);
        renderStorageModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    document.getElementById('btn-export-zip').addEventListener('click', () => {
      const url = 'api/backup.php?action=export&csrf_token=' + encodeURIComponent(BlogAPI.state.csrfToken);
      BlogAPI.toast('正在流式打包整站 ZIP，即将开始下载...');
      window.location.href = url;
      setTimeout(() => renderStorageModule(stage), 2500);
    });

    const trafficForm = document.getElementById('traffic-cfg-form');
    document.getElementById('btn-toggle-traffic-cfg').addEventListener('click', () => {
      trafficForm.style.display = trafficForm.style.display === 'none' ? 'block' : 'none';
    });
    trafficForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        await BlogAPI.request('api/storage.php?action=update_traffic_config', {
          method: 'POST',
          json: {
            quota_gb: Number(fd.get('quota_gb') || 50),
            baseline_mb: Number(fd.get('baseline_mb') || 0),
          },
        });
        BlogAPI.toast('月度流量配额与校准基数已更新');
        renderStorageModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });
    document.getElementById('btn-reset-month-traffic').addEventListener('click', async () => {
      if (!confirm('确认归零本月已统计流量与请求计数？')) return;
      try {
        await BlogAPI.request('api/storage.php?action=update_traffic_config', {
          method: 'POST',
          json: { reset_month: true },
        });
        BlogAPI.toast('本月流量统计已归零');
        renderStorageModule(stage);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });
  }

  /* ==================== [06] 全站流量监控（每月总流量/已用流量 + 实时 PV/UV 访客） ==================== */
  async function renderTrafficModule(stage, days = 14) {
    const tr = await BlogAPI.request('api/storage.php?action=traffic&days=' + Number(days));
    const today = tr.today || { pv: 0, uv: 0 };
    const yest = tr.yesterday || { pv: 0, uv: 0 };
    const totals = tr.totals || { pv: 0, uv: 0, post_views: 0, published_posts: 0, comments: 0, kugou_today_calls: 0 };
    const series = tr.series || [];
    const maxVal = Math.max(1, ...series.map((d) => Math.max(d.pv || 0, d.uv || 0)));
    const devices = tr.devices || [];
    const devTotal = Math.max(1, devices.reduce((s, d) => s + Number(d.cnt || 0), 0));
    const topPosts = tr.top_posts || [];
    const topRoutes = tr.top_routes || [];
    const recent = tr.recent || [];

    const bw = tr.bandwidth || {};
    const bwUnlimited = Boolean(bw.unlimited || !(bw.quota_bytes > 0));
    const bwPct = bwUnlimited ? 100 : Math.min(100, Number(bw.usage_percent || 0));
    const bwR = 56;
    const bwCirc = 2 * Math.PI * bwR;
    const bwOffset = bwUnlimited ? 0 : bwCirc * (1 - bwPct / 100);
    const bwQuotaGb = bwUnlimited ? 0 : Math.max(0.5, Math.round(((bw.quota_bytes || 0) / (1024 * 1024 * 1024)) * 100) / 100);
    const bwBaseMb = Math.max(0, Math.round(((bw.baseline_bytes || 0) / (1024 * 1024)) * 100) / 100);
    const bwDays = Array.isArray(bw.daily_series) ? bw.daily_series : [];
    const maxBwDay = Math.max(1, ...bwDays.map((d) => Number(d.bytes || 0)));
    const bwRingPct = bwUnlimited ? '不限' : `${bwPct.toFixed(2)}%`;
    const bwRingSub = bwUnlimited ? 'Unlimited' : `${bwQuotaGb} GB/月`;
    const bwQuotaLabel = bwUnlimited ? '不限流量 (vmHost V0_FreeHost)' : BlogAPI.formatBytes(bw.quota_bytes || 0);
    const bwRemainLabel = bwUnlimited ? '不限 (Unlimited)' : BlogAPI.formatBytes(bw.remaining_bytes || 0);

    const pvDelta = yest.pv > 0 ? Math.round(((today.pv - yest.pv) / yest.pv) * 100) : (today.pv > 0 ? 100 : 0);
    const deltaLabel = pvDelta >= 0 ? `+${pvDelta}%` : `${pvDelta}%`;

    stage.innerHTML = `
      <section class="hud-card" style="padding:16px 20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
          <div>
            <div class="mono" style="font-size:13.5px;color:var(--accent);font-weight:700;">TRAFFIC_MONITOR // 每月流量配额与实时访客监控</div>
            <div class="mono" style="font-size:11.5px;color:var(--text-muted);margin-top:3px;">查看本月总流量/已用流量，以及每日脱敏 PV / 独立 UV / 设备终端 / 热门文章轨迹</div>
          </div>
          <div style="display:flex;flex-wrap:wrap;gap:6px;">
            ${[7, 14, 30]
              .map(
                (d) => `<button class="btn ${Number(days) === d ? 'btn-primary' : ''}" data-tr-days="${d}" style="padding:5px 11px;font-size:12px;">近 ${d} 天</button>`
              )
              .join('')}
            <button class="btn" id="btn-tr-refresh" style="padding:5px 11px;font-size:12px;">刷新</button>
            <button class="btn btn-danger" id="btn-tr-clear" style="padding:5px 11px;font-size:12px;">清空流水</button>
          </div>
        </div>
      </section>

      <!-- 每月总流量与已使用流量环形监控 -->
      <section class="hud-card" style="padding:20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
          <span class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;">MONTHLY_BANDWIDTH // ${BlogAPI.escapeHtml(bw.month || '')} 每月总流量与已使用流量</span>
          <button class="btn" id="btn-tr-bw-toggle" style="padding:5px 11px;font-size:12px;">匹配云主机流量上限 / 校准</button>
        </div>
        <div class="quota-body">
          <div class="donut-wrap">
            <svg width="140" height="140" viewBox="0 0 140 140">
              <circle cx="70" cy="70" r="${bwR}" fill="none" stroke="rgba(255,255,255,0.1)" stroke-width="12"/>
              <circle cx="70" cy="70" r="${bwR}" fill="none" stroke="${bwUnlimited ? 'var(--accent)' : 'var(--cyan)'}" stroke-width="12"
                      stroke-linecap="round" stroke-dasharray="${bwCirc.toFixed(1)}" stroke-dashoffset="${bwOffset.toFixed(1)}"/>
            </svg>
            <div class="donut-center">
              <div class="donut-pct" style="color:${bwUnlimited ? 'var(--accent)' : 'var(--cyan)'};font-size:${bwUnlimited ? '18px' : '22px'};">${bwRingPct}</div>
              <div style="font-size:10px;color:var(--text-muted);">${bwRingSub}</div>
            </div>
          </div>

          <div class="breakdown-list">
            <div class="mono" style="color:var(--accent);font-size:13px;margin-bottom:2px;">
              已用流量: ${BlogAPI.formatBytes(bw.used_bytes || 0)} / 每月总流量: ${bwQuotaLabel}
            </div>
            <div class="breakdown-row"><span>本月剩余可用流量</span><strong class="mono" style="color:var(--cyan);">${bwRemainLabel}</strong></div>
            <div class="breakdown-row"><span>今日流量 / 命中红线</span><strong class="mono">${BlogAPI.formatBytes(bw.today_bytes || 0)} · ${bw.today_hits || 0}${bw.daily_hits_limit ? ' / ' + bw.daily_hits_limit : ''} 次</strong></div>
            <div class="breakdown-row"><span>页面 HTML + API 响应</span><strong class="mono">${BlogAPI.formatBytes(((bw.buckets && bw.buckets.page) || 0) + ((bw.buckets && bw.buckets.api) || 0))}</strong></div>
            <div class="breakdown-row"><span>上传入站 + 备份导出</span><strong class="mono">${BlogAPI.formatBytes(((bw.buckets && bw.buckets.upload) || 0) + ((bw.buckets && bw.buckets.backup) || 0))}</strong></div>
            <div class="breakdown-row"><span>云主机面板校准偏移</span><strong class="mono">${BlogAPI.formatBytes(bw.baseline_bytes || 0)}</strong></div>
          </div>
        </div>

        ${
          bwDays.length
            ? `<div class="traffic-daily-bars" title="最近 7 日流量消耗趋势">
                 ${bwDays
                   .map((d) => {
                     const hPct = Math.max(8, Math.round((Number(d.bytes || 0) / maxBwDay) * 100));
                     return `<div class="traffic-day-col" title="${BlogAPI.escapeHtml(d.date)}: ${BlogAPI.formatBytes(d.bytes || 0)}">
                               <div class="traffic-day-bar" style="height:${Math.round((hPct / 100) * 28)}px;"></div>
                               <span class="traffic-day-lbl">${BlogAPI.escapeHtml(d.date)}</span>
                             </div>`;
                   })
                   .join('')}
               </div>`
            : ''
        }

        <form id="tr-bw-cfg-form" style="display:none;margin-top:12px;padding:12px;border-radius:10px;background:var(--bg-subtle);border:1px solid var(--border-subtle);">
          <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px;">
            <span class="mono" style="font-size:11.5px;color:var(--text-muted);width:100%;">快捷匹配部署云主机月流量上限（0 = 不限流量 Unlimited）：</span>
            <button type="button" class="btn ${bwUnlimited ? 'btn-primary' : ''}" data-bw-preset="0" style="padding:4px 10px;font-size:11.5px;">不限流量 (vmHost)</button>
            <button type="button" class="btn ${bwQuotaGb === 100 ? 'btn-primary' : ''}" data-bw-preset="100" style="padding:4px 10px;font-size:11.5px;">100 GB</button>
            <button type="button" class="btn ${bwQuotaGb === 200 ? 'btn-primary' : ''}" data-bw-preset="200" style="padding:4px 10px;font-size:11.5px;">200 GB</button>
            <button type="button" class="btn ${bwQuotaGb === 500 ? 'btn-primary' : ''}" data-bw-preset="500" style="padding:4px 10px;font-size:11.5px;">500 GB</button>
            <button type="button" class="btn ${bwQuotaGb === 1000 ? 'btn-primary' : ''}" data-bw-preset="1000" style="padding:4px 10px;font-size:11.5px;">1000 GB (1TB)</button>
          </div>
          <div class="admin-form-row-2" style="margin-bottom:10px;">
            <div>
              <label class="form-label">云主机每月总流量上限 (GB，0=不限)</label>
              <input class="input-field mono" id="inp-bw-quota-gb" type="number" step="0.5" min="0" max="102400" name="quota_gb" value="${bwQuotaGb}">
            </div>
            <div>
              <label class="form-label">主机面板已用校准偏移 (MB)</label>
              <input class="input-field mono" type="number" step="1" min="0" name="baseline_mb" value="${bwBaseMb}">
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:space-between;align-items:center;">
            <button class="btn btn-primary" type="submit" style="padding:6px 12px;font-size:12px;">保存主机流量上限</button>
            <button class="btn btn-danger" type="button" id="btn-tr-bw-reset" style="padding:6px 12px;font-size:12px;">归零本月流量</button>
          </div>
          <div class="mono" style="font-size:11px;color:var(--text-muted);margin-top:8px;">
            说明：虚拟主机 PHP 沙箱无法直接读取宿主机套餐 API；当前已默认为 vmHost V0_FreeHost 的「不限流量 (Unlimited)」，若迁移至有限流量的云主机可一键切换对应 GB 上限。
          </div>
        </form>
      </section>

      <div class="traffic-kpi-grid">
        <section class="hud-card traffic-kpi-card">
          <span class="mono" style="font-size:11.5px;color:var(--text-muted);">TODAY_PV // 今日浏览量</span>
          <div class="traffic-kpi-val">${BlogAPI.formatNumber(today.pv)}</div>
          <div class="traffic-kpi-sub">独立访客 UV：<strong>${BlogAPI.formatNumber(today.uv)}</strong> 人</div>
        </section>

        <section class="hud-card traffic-kpi-card">
          <span class="mono" style="font-size:11.5px;color:var(--text-muted);">VS_YESTERDAY // 昨日对比</span>
          <div class="traffic-kpi-val" style="color:${pvDelta >= 0 ? 'var(--accent)' : 'var(--warning)'};">${deltaLabel}</div>
          <div class="traffic-kpi-sub">昨日 PV ${yest.pv} · UV ${yest.uv}</div>
        </section>

        <section class="hud-card traffic-kpi-card">
          <span class="mono" style="font-size:11.5px;color:var(--text-muted);">TOTAL_TRAFFIC // 累计访问</span>
          <div class="traffic-kpi-val" style="color:var(--cyan);">${BlogAPI.formatNumber(totals.pv)}</div>
          <div class="traffic-kpi-sub">累计日活 UV：<strong>${BlogAPI.formatNumber(totals.uv)}</strong></div>
        </section>

        <section class="hud-card traffic-kpi-card">
          <span class="mono" style="font-size:11.5px;color:var(--text-muted);">CONTENT_PULSE // 阅读与互动</span>
          <div class="traffic-kpi-val">${BlogAPI.formatNumber(totals.post_views)}</div>
          <div class="traffic-kpi-sub">${totals.published_posts} 篇文章 · ${totals.comments} 条评论 · 酷狗取链 ${totals.kugou_today_calls} 次</div>
        </section>
      </div>

      <section class="hud-card" style="padding:18px 20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
          <span class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;">DAILY_TREND // 近 ${days} 天访问趋势</span>
          <div class="mono" style="display:flex;gap:12px;font-size:11.5px;">
            <span style="color:var(--accent);">■ PV（浏览量）</span>
            <span style="color:var(--cyan);">■ UV（独立访客）</span>
          </div>
        </div>
        <div class="traffic-chart-wrap">
          <div class="traffic-chart-bars">
            ${series
              .map((d) => {
                const pvH = d.pv > 0 ? Math.max(6, Math.round((d.pv / maxVal) * 100)) : 2;
                const uvH = d.uv > 0 ? Math.max(6, Math.round((d.uv / maxVal) * 100)) : 2;
                return `
                  <div class="traffic-bar-col" title="${d.date}：PV ${d.pv} / UV ${d.uv}">
                    <span class="traffic-bar-num">${d.pv || ''}</span>
                    <div class="traffic-bar-pair">
                      <div class="traffic-bar-pv" style="height:${pvH}%;"></div>
                      <div class="traffic-bar-uv" style="height:${uvH}%;"></div>
                    </div>
                    <span class="traffic-bar-date">${d.date.slice(5)}</span>
                  </div>`;
              })
              .join('')}
          </div>
        </div>
      </section>

      <div class="admin-two-col">
        <section class="hud-card" style="padding:18px 20px;">
          <div class="mono" style="font-size:13px;color:var(--accent);font-weight:700;margin-bottom:12px;">TOP_POSTS // 热门文章阅读榜</div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            ${
              topPosts.length
                ? topPosts
                    .map(
                      (p, i) => `
                      <div class="archive-item" style="padding:9px 12px;">
                        <div style="min-width:0;">
                          <div style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <span class="mono" style="color:var(--accent);margin-right:6px;">#${i + 1}</span>${BlogAPI.escapeHtml(p.title)}
                          </div>
                          <div class="mono" style="font-size:11px;color:var(--text-muted);">${BlogAPI.escapeHtml(p.category)} · ${BlogAPI.formatDate(p.created_at)}</div>
                        </div>
                        <span class="pill">${BlogAPI.formatNumber(p.views)} 阅读</span>
                      </div>`
                    )
                    .join('')
                : '<div class="mono" style="color:var(--text-muted);font-size:12px;">暂无已发布文章</div>'
            }
          </div>
        </section>

        <section class="hud-card" style="padding:18px 20px;">
          <div class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;margin-bottom:12px;">DEVICE_AND_ROUTES // 终端占比与热门路径</div>
          <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px;">
            ${
              devices.length
                ? devices
                    .map((dv) => {
                      const pct = Math.round((Number(dv.cnt || 0) / devTotal) * 100);
                      return `
                        <div>
                          <div class="breakdown-row mono" style="font-size:12px;">
                            <span>${BlogAPI.escapeHtml(dv.device_type)}</span>
                            <span>${dv.cnt} 次 (${pct}%)</span>
                          </div>
                          <div class="device-progress-track"><div class="device-progress-fill" style="width:${pct}%;"></div></div>
                        </div>`;
                    })
                    .join('')
                : '<div class="mono" style="color:var(--text-muted);font-size:12px;">等待前台访客访问数据...</div>'
            }
          </div>
          ${
            topRoutes.length
              ? `<div class="mono" style="font-size:11.5px;color:var(--text-muted);border-top:1px solid var(--border-subtle);padding-top:10px;">
                   热门路径：${topRoutes.map((r) => `${BlogAPI.escapeHtml(r.page_label)}(${r.cnt})`).join(' · ')}
                 </div>`
              : ''
          }
        </section>
      </div>

      <section class="hud-card" style="padding:18px 20px;">
        <div class="mono" style="font-size:13px;color:var(--cyan);margin-bottom:12px;">RECENT_VISITORS // 最近访客轨迹（最近 20 条，IP 已加盐脱敏）</div>
        <div style="overflow-x:auto;">
          <table class="admin-table mobile-cards">
            <thead><tr><th>访问时间</th><th>页面</th><th>路由</th><th>终端</th><th>来源</th><th>访客标识</th></tr></thead>
            <tbody>
              ${
                recent.length
                  ? recent
                      .map(
                        (r) => `
                        <tr>
                          <td data-label="时间" class="mono">${BlogAPI.escapeHtml(r.created_at)}</td>
                          <td data-label="页面" style="font-weight:600;">${BlogAPI.escapeHtml(r.page_label)}</td>
                          <td data-label="路由" class="mono" style="font-size:12px;color:var(--text-secondary);">${BlogAPI.escapeHtml(r.route)}</td>
                          <td data-label="终端"><span class="pill ${r.device_type === 'Mobile' ? '' : 'pill-cyan'}">${BlogAPI.escapeHtml(r.device_type)}</span></td>
                          <td data-label="来源" style="font-size:12px;">${BlogAPI.escapeHtml(r.referer_host)}</td>
                          <td data-label="访客" class="mono" style="color:var(--text-muted);">#${BlogAPI.escapeHtml(r.ip_hash)}</td>
                        </tr>`
                      )
                      .join('')
                  : '<tr><td colspan="6" class="mono" style="text-align:center;color:var(--text-muted);padding:18px;">暂无访客轨迹记录，访问博客前台即可自动记录</td></tr>'
              }
            </tbody>
          </table>
        </div>
      </section>
    `;

    const trBwForm = document.getElementById('tr-bw-cfg-form');
    document.getElementById('btn-tr-bw-toggle').addEventListener('click', () => {
      trBwForm.style.display = trBwForm.style.display === 'none' ? 'block' : 'none';
    });
    trBwForm.querySelectorAll('[data-bw-preset]').forEach((pb) => {
      pb.addEventListener('click', () => {
        const inp = document.getElementById('inp-bw-quota-gb');
        if (inp) inp.value = String(pb.dataset.bwPreset || '0');
      });
    });
    trBwForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const qVal = Number(fd.get('quota_gb'));
      try {
        await BlogAPI.request('api/storage.php?action=update_traffic_config', {
          method: 'POST',
          json: {
            unlimited: isNaN(qVal) || qVal <= 0,
            quota_gb: isNaN(qVal) ? 0 : qVal,
            baseline_mb: Number(fd.get('baseline_mb') || 0),
          },
        });
        BlogAPI.toast('云主机月流量上限与校准基数已更新');
        renderTrafficModule(stage, days);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });
    document.getElementById('btn-tr-bw-reset').addEventListener('click', async () => {
      if (!confirm('确认归零本月已统计流量与请求计数？')) return;
      try {
        await BlogAPI.request('api/storage.php?action=update_traffic_config', {
          method: 'POST',
          json: { reset_month: true },
        });
        BlogAPI.toast('本月流量统计已归零');
        renderTrafficModule(stage, days);
      } catch (err) {
        BlogAPI.toast(err.message, true);
      }
    });

    stage.querySelectorAll('[data-tr-days]').forEach((btn) => {
      btn.addEventListener('click', () => renderTrafficModule(stage, Number(btn.dataset.trDays)));
    });
    document.getElementById('btn-tr-refresh').addEventListener('click', () => renderTrafficModule(stage, days));
    document.getElementById('btn-tr-clear').addEventListener('click', async () => {
      if (!confirm('确认清空最近访客流水明细？（每日汇总 PV/UV 会保留）')) return;
      await BlogAPI.request('api/storage.php?action=clear_traffic', { method: 'POST', json: {} });
      BlogAPI.toast('访客流水明细已清空');
      renderTrafficModule(stage, days);
    });
  }

  async function boot() {
    try {
      const settings = await BlogAPI.request('api/settings.php').catch(() => null);
      await CyberTheme.init(settings ? settings.theme_default : null);
      await BlogAPI.refreshAuth();
      if (BlogAPI.state.authenticated) {
        renderShell();
      } else {
        renderAuthView();
      }
      if (global.CyberPlayer && typeof global.CyberPlayer.init === 'function') {
        global.CyberPlayer.init();
      }
    } catch (err) {
      rootEl.innerHTML = `
        <div class="auth-screen">
          <div class="hud-card auth-card">
            <h1 style="color:var(--danger);">ADMIN_BOOT_ERROR</h1>
            <p style="font-size:13px;color:var(--text-secondary);">${BlogAPI.escapeHtml(err.message)}</p>
          </div>
        </div>
      `;
    }
  }

  document.addEventListener('DOMContentLoaded', boot);
})(window);
