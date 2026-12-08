/* ==========================================================================
   Frontend Blog SPA Controller（跨页不断音、首页/归档/标签/关于/文章详情/搜索）
   ========================================================================== */
(function (global) {
  'use strict';

  const appMain = document.getElementById('app-main');
  let siteData = null;
  let tagsCache = [];
  let tocScrollHandler = null;
  let lastTrackedRoute = '';
  let lastTrackTs = 0;

  function trackPageView(route, label) {
    const cleanRoute = String(route || '/');
    const now = Date.now();
    if (cleanRoute === lastTrackedRoute && now - lastTrackTs < 1500) return;
    lastTrackedRoute = cleanRoute;
    lastTrackTs = now;
    try {
      fetch('api/storage.php?action=track', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json; charset=utf-8' },
        body: JSON.stringify({
          route: cleanRoute,
          label: String(label || '首页'),
          ref: document.referrer || '',
        }),
        keepalive: true,
      }).catch(() => {});
    } catch (_) {}
  }

  const DEFAULT_AVATAR_SVG = `<svg viewBox="0 0 80 80" width="72" height="72" xmlns="http://www.w3.org/2000/svg">
    <defs><linearGradient id="avG" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#00FF66"/><stop offset="100%" stop-color="#00F0FF"/></linearGradient></defs>
    <rect width="80" height="80" fill="#071320"/>
    <circle cx="40" cy="30" r="14" fill="none" stroke="url(#avG)" stroke-width="2.5"/>
    <path d="M18 68c4-14 14-20 22-20s18 6 22 20" fill="none" stroke="url(#avG)" stroke-width="2.5" stroke-linecap="round"/>
    <text x="40" y="34" text-anchor="middle" fill="#00FF66" font-family="monospace" font-size="11">&gt;_</text>
  </svg>`;

  function cleanupScrollSpy() {
    if (tocScrollHandler) {
      window.removeEventListener('scroll', tocScrollHandler);
      tocScrollHandler = null;
    }
  }

  function setActiveNav(routeKey) {
    document.querySelectorAll('.hud-nav-link').forEach((a) => {
      a.classList.toggle('active', a.dataset.route === routeKey);
    });
  }

  function renderSidebar(activeTag = '') {
    const p = (siteData && siteData.profile) || { display_name: 'Cheser', status_text: 'ONLINE', avatar_url: '' };
    const st = (siteData && siteData.stats) || { post_count: 0, tag_count: 0, running_days: 1 };
    const notice = (siteData && siteData.notice_text) || '欢迎来到我的极客博客！';

    const avatarHtml = p.avatar_url
      ? `<img src="${BlogAPI.escapeHtml(p.avatar_url)}" alt="${BlogAPI.escapeHtml(p.display_name)}">`
      : DEFAULT_AVATAR_SVG;

    const tagsHtml = tagsCache.length
      ? tagsCache
          .slice(0, 14)
          .map(
            (t) =>
              `<a class="tag-chip ${activeTag === t.slug || activeTag === t.name ? 'active' : ''}" href="#/tag/${encodeURIComponent(
                t.slug
              )}">${BlogAPI.escapeHtml(t.name)} <span class="tag-count">${t.post_count}</span></a>`
          )
          .join('')
      : '<span class="mono" style="font-size:12px;color:var(--text-muted);">暂无标签</span>';

    return `
      <aside class="side-col">
        <section class="hud-card profile-card">
          <div class="profile-top">
            <div class="hex-avatar-wrap"><div class="hex-avatar-inner">${avatarHtml}</div></div>
            <div>
              <h2 class="profile-name">${BlogAPI.escapeHtml(p.display_name)}</h2>
              <div class="status-online"><span class="status-dot"></span><span>${BlogAPI.escapeHtml(p.status_text || 'ONLINE')}</span></div>
            </div>
          </div>
          <div class="profile-stats">
            <div><div class="stat-label">文章</div><div class="stat-num">${st.post_count}</div></div>
            <div><div class="stat-label">标签</div><div class="stat-num">${st.tag_count}</div></div>
            <div><div class="stat-label">运行天数</div><div class="stat-num">${st.running_days}</div></div>
          </div>
        </section>

        <section class="hud-card side-widget">
          <h3 class="widget-title"><span class="widget-bar"></span><span>热门标签</span></h3>
          <div class="tag-matrix">${tagsHtml}</div>
        </section>

        <section class="hud-card side-widget">
          <h3 class="widget-title"><span class="widget-bar"></span><span>系统公告</span></h3>
          <div class="notice-box">
            <span class="notice-icon">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
            </span>
            <div>${BlogAPI.escapeHtml(notice)}</div>
          </div>
        </section>
      </aside>
    `;
  }

  function renderPostCard(post, index) {
    const thumb = post.cover_url
      ? `<img src="${BlogAPI.escapeHtml(post.cover_url)}" alt="" loading="lazy">`
      : `<div class="post-thumb-fallback"><span style="font-size:18px;color:var(--accent);">&gt;_</span><span>${BlogAPI.escapeHtml(post.category || 'POST')}</span></div>`;

    const tags = (post.tags || [])
      .slice(0, 3)
      .map((t) => `<span class="mono" style="font-size:11px;color:var(--cyan);">#${BlogAPI.escapeHtml(t.name)}</span>`)
      .join(' ');

    return `
      <article class="hud-card post-card ${index === 0 ? 'is-highlighted' : ''}" data-slug="${BlogAPI.escapeHtml(post.slug)}">
        <div class="post-thumb">${thumb}</div>
        <div class="post-body">
          <div>
            <h3 class="post-title">${BlogAPI.escapeHtml(post.title)}</h3>
            <p class="post-excerpt">${BlogAPI.escapeHtml(post.excerpt || '')}</p>
          </div>
          <div class="meta-row">
            <span class="meta-item">&#128197; ${BlogAPI.formatDate(post.created_at)}</span>
            <span class="meta-item">&#128065; ${BlogAPI.formatNumber(post.views)}</span>
            <span class="meta-item">&#128172; ${post.comment_count || 0}</span>
            ${tags}
          </div>
        </div>
      </article>
    `;
  }

  async function renderHome(filterTag = '', page = 1) {
    cleanupScrollSpy();
    setActiveNav(filterTag ? 'tags' : 'home');

    const params = new URLSearchParams({ page: String(page), per_page: '10' });
    if (filterTag) params.set('tag', filterTag);

    const data = await BlogAPI.request('api/posts.php?' + params.toString());
    const pinned = !filterTag && page === 1 ? data.pinned : null;
    const listItems = (data.items || []).filter((p) => !pinned || p.id !== pinned.id);

    let pinnedHtml = '';
    if (pinned) {
      const bgStyle = pinned.cover_url
        ? `background-image:url('${BlogAPI.escapeHtml(pinned.cover_url)}')`
        : 'background:radial-gradient(circle at 75% 35%, rgba(0,240,255,0.45), rgba(0,255,102,0.18) 45%, #071321 85%)';
      const pTags = (pinned.tags || [])
        .map((t) => `<span class="pill">#${BlogAPI.escapeHtml(t.name)}</span>`)
        .join('');

      pinnedHtml = `
        <section class="hud-card pinned-card" data-slug="${BlogAPI.escapeHtml(pinned.slug)}">
          <div class="pinned-bg" style="${bgStyle}"></div>
          <div class="pinned-scrim"></div>
          <div class="pinned-content">
            <div class="pinned-eyebrow">&#128204; PINNED // 置顶档案</div>
            <h1 class="pinned-title">${BlogAPI.escapeHtml(pinned.title)}</h1>
            <p class="pinned-sub">${BlogAPI.escapeHtml(pinned.excerpt || (siteData && siteData.site_subtitle) || '')}</p>
            <div class="pinned-tags">${pTags}</div>
            <div class="meta-row">
              <span class="meta-item">&#128197; ${BlogAPI.formatDate(pinned.created_at)}</span>
              <span class="meta-item">&#128065; ${BlogAPI.formatNumber(pinned.views)}</span>
              <span class="meta-item">&#128172; ${pinned.comment_count || 0}</span>
            </div>
          </div>
        </section>
      `;
    }

    const filterBanner = filterTag
      ? `<div class="hud-card" style="padding:14px 18px;display:flex;align-items:center;justify-content:space-between;">
           <span class="mono" style="color:var(--accent);">FILTER_TAG // #${BlogAPI.escapeHtml(filterTag)} (${data.pagination.total} 篇)</span>
           <a href="#/" class="btn" style="padding:4px 10px;font-size:12px;">清除筛选</a>
         </div>`
      : '';

    const cardsHtml = listItems.length
      ? listItems.map((p, idx) => renderPostCard(p, idx)).join('')
      : `<div class="hud-card" style="padding:36px;text-align:center;color:var(--text-muted);" class="mono">暂无符合条件的文章</div>`;

    const pag = data.pagination || { page: 1, total_pages: 1 };
    let pagHtml = '';
    if (pag.total_pages > 1) {
      pagHtml = `
        <div style="display:flex;justify-content:center;gap:10px;margin-top:6px;">
          <button class="btn" id="btn-prev-page" ${pag.page <= 1 ? 'disabled' : ''}>&larr; 上一页</button>
          <span class="pill">PAGE ${pag.page} / ${pag.total_pages}</span>
          <button class="btn" id="btn-next-page" ${pag.page >= pag.total_pages ? 'disabled' : ''}>下一页 &rarr;</button>
        </div>
      `;
    }

    appMain.innerHTML = `
      <div class="home-grid">
        <div class="main-col">
          ${filterBanner}
          ${pinnedHtml}
          <div class="post-list">${cardsHtml}</div>
          ${pagHtml}
        </div>
        ${renderSidebar(filterTag)}
      </div>
    `;

    appMain.querySelectorAll('[data-slug]').forEach((el) => {
      el.addEventListener('click', () => {
        window.location.hash = '#/post/' + encodeURIComponent(el.dataset.slug);
      });
    });

    const prevBtn = document.getElementById('btn-prev-page');
    const nextBtn = document.getElementById('btn-next-page');
    if (prevBtn) prevBtn.addEventListener('click', () => renderHome(filterTag, pag.page - 1));
    if (nextBtn) nextBtn.addEventListener('click', () => renderHome(filterTag, pag.page + 1));
  }

  async function renderPostDetail(slug) {
    cleanupScrollSpy();
    setActiveNav('home');

    const post = await BlogAPI.request('api/posts.php?slug=' + encodeURIComponent(slug));
    const rendered = CyberMarkdown.render(post.content_md || '');
    const commentsRes = await BlogAPI.request('api/comments.php?post_id=' + post.id);
    const comments = commentsRes.items || [];

    const tagPills = (post.tags || [])
      .map((t) => `<a class="pill-cyan pill" href="#/tag/${encodeURIComponent(t.slug)}">#${BlogAPI.escapeHtml(t.name)}</a>`)
      .join('');

    const tocHtml = rendered.toc.length
      ? rendered.toc
          .map(
            (h, idx) =>
              `<li><a class="toc-link level-${h.level} ${idx === 0 ? 'active' : ''}" href="#${h.id}" data-toc-id="${h.id}">${BlogAPI.escapeHtml(
                h.text
              )}</a></li>`
          )
          .join('')
      : '<li class="mono" style="font-size:12px;color:var(--text-muted);">本文暂无二级标题</li>';

    const commentsHtml = comments.length
      ? comments
          .map(
            (c) => `
            <div class="comment-item">
              <div style="display:flex;justify-content:space-between;margin-bottom:6px;font-size:12px;">
                <strong class="mono" style="color:var(--accent);">${BlogAPI.escapeHtml(c.author_name)}</strong>
                <span class="mono" style="color:var(--text-muted);">${BlogAPI.escapeHtml(c.created_at)}</span>
              </div>
              <div style="font-size:13.5px;white-space:pre-wrap;">${BlogAPI.escapeHtml(c.content)}</div>
            </div>`
          )
          .join('')
      : '<div class="mono" style="font-size:12px;color:var(--text-muted);">还没有评论，来写下第一条留言吧。</div>';

    appMain.innerHTML = `
      <div class="article-grid">
        <article class="hud-card article-card">
          <div class="article-path">~/posts/${BlogAPI.escapeHtml(post.category || 'general')}/${BlogAPI.escapeHtml(post.slug)}</div>
          <h1 class="article-h1">${BlogAPI.escapeHtml(post.title)}</h1>
          <div class="article-meta">
            <span>&#128197; ${BlogAPI.formatDate(post.created_at)}</span>
            <span>&#128065; ${BlogAPI.formatNumber(post.views)}</span>
            <span>&#128172; ${comments.length}</span>
            ${tagPills}
          </div>

          <div class="md-body" id="post-md-body">${rendered.html}</div>

          <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:28px;padding-top:16px;border-top:1px solid var(--border-subtle);">
            ${post.prev_post ? `<a class="btn" href="#/post/${encodeURIComponent(post.prev_post.slug)}">&larr; ${BlogAPI.escapeHtml(post.prev_post.title)}</a>` : '<span></span>'}
            ${post.next_post ? `<a class="btn" href="#/post/${encodeURIComponent(post.next_post.slug)}">${BlogAPI.escapeHtml(post.next_post.title)} &rarr;</a>` : '<span></span>'}
          </div>

          <section class="comments-section">
            <h3 class="mono" style="font-size:14px;color:var(--cyan);margin:0 0 14px;">COMMENTS // 评论交流 (${comments.length})</h3>
            <form class="comment-form" id="comment-form">
              <div class="comment-fields-grid">
                <input class="input-field" name="author_name" placeholder="你的昵称 *" required maxlength="60">
                <input class="input-field" name="author_email" type="email" placeholder="邮箱（选填，不公开）" maxlength="120">
              </div>
              <textarea class="input-field" name="content" rows="3" placeholder="输入评论内容..." required maxlength="1000"></textarea>
              <div><button class="btn btn-primary" type="submit">发射评论</button></div>
            </form>
            <div id="comments-list">${commentsHtml}</div>
          </section>
        </article>

        <aside class="hud-card toc-card">
          <h3 class="toc-title">目录 // OUTLINE</h3>
          <ul class="toc-list" id="toc-list">${tocHtml}</ul>
        </aside>
      </div>
    `;

    const bodyEl = document.getElementById('post-md-body');
    CyberMarkdown.bindCopyButtons(bodyEl);

    // 目录点击平滑滚动与滚动高亮（ScrollSpy）
    const tocLinks = Array.from(document.querySelectorAll('#toc-list .toc-link'));
    tocLinks.forEach((link) => {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        const target = document.getElementById(link.dataset.tocId);
        if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });

    if (rendered.toc.length) {
      tocScrollHandler = () => {
        let activeId = rendered.toc[0].id;
        for (const h of rendered.toc) {
          const el = document.getElementById(h.id);
          if (el && el.getBoundingClientRect().top <= 120) {
            activeId = h.id;
          }
        }
        tocLinks.forEach((l) => l.classList.toggle('active', l.dataset.tocId === activeId));
      };
      window.addEventListener('scroll', tocScrollHandler, { passive: true });
    }

    // 评论提交
    const form = document.getElementById('comment-form');
    if (form) {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        try {
          await BlogAPI.request('api/comments.php', {
            method: 'POST',
            json: {
              post_id: post.id,
              author_name: fd.get('author_name'),
              author_email: fd.get('author_email'),
              content: fd.get('content'),
            },
          });
          BlogAPI.toast('评论发表成功');
          renderPostDetail(slug);
        } catch (err) {
          BlogAPI.toast(err.message, true);
        }
      });
    }
  }

  async function renderArchive() {
    cleanupScrollSpy();
    setActiveNav('archive');
    const data = await BlogAPI.request('api/tags.php?mode=archive');
    const groups = data.groups || [];

    const html = groups.length
      ? groups
          .map(
            (g) => `
          <div class="archive-month">&#9656; ${BlogAPI.escapeHtml(g.month)} (${g.items.length})</div>
          ${g.items
            .map(
              (item) => `
              <a class="archive-item" href="#/post/${encodeURIComponent(item.slug)}">
                <div>
                  <span class="mono" style="color:var(--text-muted);font-size:12px;margin-right:10px;">${BlogAPI.formatDate(item.created_at)}</span>
                  <strong>${BlogAPI.escapeHtml(item.title)}</strong>
                </div>
                <span class="pill">${BlogAPI.escapeHtml(item.category || '文章')}</span>
              </a>`
            )
            .join('')}
        `
          )
          .join('')
      : '<div class="mono" style="color:var(--text-muted);">暂无已发布文章</div>';

    appMain.innerHTML = `
      <div class="home-grid">
        <section class="hud-card" style="padding:24px 28px;">
          <div class="mono" style="color:var(--cyan);font-size:12px;margin-bottom:6px;">~/archive // 共归档 ${data.total || 0} 篇文章</div>
          <h1 style="margin:0 0 18px;font-size:24px;">时间轴归档</h1>
          ${html}
        </section>
        ${renderSidebar()}
      </div>
    `;
  }

  async function renderTagsPage() {
    cleanupScrollSpy();
    setActiveNav('tags');
    const data = await BlogAPI.request('api/tags.php?mode=tags');
    tagsCache = data.tags || [];

    const tagsHtml = tagsCache.length
      ? tagsCache
          .map(
            (t) =>
              `<a class="tag-chip" style="padding:8px 14px;font-size:13px;" href="#/tag/${encodeURIComponent(t.slug)}">#${BlogAPI.escapeHtml(
                t.name
              )} <span class="pill" style="padding:1px 7px;font-size:11px;">${t.post_count}</span></a>`
          )
          .join('')
      : '<span class="mono" style="color:var(--text-muted);">暂无标签</span>';

    const catsHtml = (data.categories || [])
      .map((c) => `<span class="pill-cyan pill">${BlogAPI.escapeHtml(c.category)} (${c.post_count})</span>`)
      .join(' ');

    appMain.innerHTML = `
      <div class="home-grid">
        <section class="hud-card" style="padding:24px 28px;">
          <div class="mono" style="color:var(--cyan);font-size:12px;margin-bottom:6px;">~/tags // 标签与分类矩阵</div>
          <h1 style="margin:0 0 18px;font-size:24px;">全站标签索引</h1>
          <div class="tag-matrix" style="gap:10px;margin-bottom:26px;">${tagsHtml}</div>
          <h3 class="mono" style="font-size:13px;color:var(--text-secondary);margin:0 0 12px;">CATEGORIES // 分类统计</h3>
          <div style="display:flex;flex-wrap:wrap;gap:8px;">${catsHtml || '<span class="mono" style="color:var(--text-muted);">暂无分类</span>'}</div>
        </section>
        ${renderSidebar()}
      </div>
    `;
  }

  async function renderAbout() {
    cleanupScrollSpy();
    setActiveNav('about');
    const rendered = CyberMarkdown.render((siteData && siteData.about_md) || '# 关于本站\n\n欢迎访问！');
    appMain.innerHTML = `
      <div class="home-grid">
        <article class="hud-card article-card">
          <div class="article-path">~/about/README.md</div>
          <div class="md-body" id="about-md-body">${rendered.html}</div>
        </article>
        ${renderSidebar()}
      </div>
    `;
    CyberMarkdown.bindCopyButtons(document.getElementById('about-md-body'));
  }

  async function router() {
    const hash = window.location.hash || '#/';
    let trackRoute = '/';
    let trackLabel = '首页';
    try {
      if (hash.startsWith('#/post/')) {
        const slug = decodeURIComponent(hash.slice('#/post/'.length));
        trackRoute = '/post/' + slug;
        trackLabel = '文章详情: ' + slug;
        await renderPostDetail(slug);
      } else if (hash.startsWith('#/tag/')) {
        const tag = decodeURIComponent(hash.slice('#/tag/'.length));
        trackRoute = '/tag/' + tag;
        trackLabel = '标签: #' + tag;
        await renderHome(tag, 1);
      } else if (hash === '#/archive') {
        trackRoute = '/archive';
        trackLabel = '时间归档';
        await renderArchive();
      } else if (hash === '#/tags') {
        trackRoute = '/tags';
        trackLabel = '标签云';
        await renderTagsPage();
      } else if (hash === '#/about') {
        trackRoute = '/about';
        trackLabel = '关于博主';
        await renderAbout();
      } else {
        await renderHome('', 1);
      }
      trackPageView(trackRoute, trackLabel);
      window.scrollTo({ top: 0, behavior: 'instant' });
    } catch (err) {
      appMain.innerHTML = `
        <div class="hud-card" style="padding:36px;text-align:center;">
          <div class="mono" style="color:var(--danger);margin-bottom:10px;">ERROR // ${BlogAPI.escapeHtml(err.message)}</div>
          <a href="#/" class="btn btn-primary">返回首页</a>
        </div>
      `;
    }
  }

  function bindSearchModal() {
    const modal = document.getElementById('search-modal');
    const input = document.getElementById('search-input');
    const results = document.getElementById('search-results');
    const openBtn = document.getElementById('btn-open-search');
    const closeBtn = document.getElementById('btn-close-search');

    const toggle = (open) => {
      if (!modal) return;
      modal.classList.toggle('open', open);
      if (open && input) {
        input.focus();
        input.select();
      }
    };

    if (openBtn) openBtn.addEventListener('click', () => toggle(true));
    if (closeBtn) closeBtn.addEventListener('click', () => toggle(false));
    if (modal) modal.addEventListener('click', (e) => { if (e.target === modal) toggle(false); });

    window.addEventListener('keydown', (e) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        toggle(true);
      } else if (e.key === 'Escape') {
        toggle(false);
      }
    });

    let timer = 0;
    if (input) {
      input.addEventListener('input', () => {
        clearTimeout(timer);
        const q = input.value.trim();
        if (!q) {
          results.innerHTML = '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:12px 4px;">输入关键词开始检索...</div>';
          return;
        }
        timer = setTimeout(async () => {
          try {
            const data = await BlogAPI.request('api/posts.php?per_page=12&q=' + encodeURIComponent(q));
            const items = data.items || [];
            if (!items.length) {
              results.innerHTML = '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:12px 4px;">未找到匹配文章</div>';
              return;
            }
            results.innerHTML = items
              .map(
                (p) => `
                <a class="archive-item" href="#/post/${encodeURIComponent(p.slug)}" data-search-hit="1">
                  <div>
                    <div style="font-weight:700;">${BlogAPI.escapeHtml(p.title)}</div>
                    <div style="font-size:12px;color:var(--text-muted);">${BlogAPI.escapeHtml((p.excerpt || '').slice(0, 72))}</div>
                  </div>
                  <span class="mono" style="font-size:11px;color:var(--cyan);">${BlogAPI.formatDate(p.created_at)}</span>
                </a>`
              )
              .join('');
            results.querySelectorAll('[data-search-hit]').forEach((el) => {
              el.addEventListener('click', () => toggle(false));
            });
          } catch (err) {
            results.innerHTML = `<div class="mono" style="color:var(--danger);font-size:12px;">${BlogAPI.escapeHtml(err.message)}</div>`;
          }
        }, 220);
      });
    }
  }

  async function boot() {
    bindSearchModal();

    try {
      const [settings, tagsData] = await Promise.all([
        BlogAPI.request('api/settings.php'),
        BlogAPI.request('api/tags.php?mode=tags'),
      ]);
      siteData = settings;
      tagsCache = tagsData.tags || [];

      if (siteData.site_title) document.title = siteData.site_title + ' // Cyber HUD';

      await CyberTheme.init(siteData.theme_default);
      CyberPlayer.init();
      window.addEventListener('hashchange', router);
      await router();
    } catch (err) {
      appMain.innerHTML = `
        <div class="hud-card" style="padding:36px;text-align:center;">
          <h2 class="mono" style="color:var(--danger);">SYSTEM_INIT_FAILED</h2>
          <p style="color:var(--text-secondary);">${BlogAPI.escapeHtml(err.message)}</p>
          <p class="mono" style="font-size:12px;color:var(--text-muted);">请确认已完成 config.php 配置并导入 install.sql。</p>
        </div>
      `;
    }
  }

  document.addEventListener('DOMContentLoaded', boot);
})(window);
