/* ==========================================================================
   Real-Time Visual Theme Engine (SYSTEM_VISUAL_CONFIG) + Dynamic Backgrounds
   支持：极客暗夜/清透浅色、6 套主色调、BLUR/OPACITY/RADIUS 实时滑块、
         localStorage 本地持久化、管理员保存全站默认、4 种 Canvas 动效 + 图片/视频背景
   ========================================================================== */
(function (global) {
  'use strict';

  const STORAGE_KEY = 'cyber_blog_visual_config_v1';
  const DEFAULT_THEME = {
    mode: 'dark',
    accent: '#00FF66',
    blur: 18,
    opacity: 78,
    radius: 14,
    bg_key: 'preset:matrix',
  };

  let serverDefault = { ...DEFAULT_THEME };
  let current = { ...DEFAULT_THEME };
  let backgrounds = [];
  let rafId = 0;
  let activePreset = 'preset:matrix';

  function hexToRgb(hex) {
    const m = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(String(hex || ''));
    if (!m) return '0, 255, 102';
    return `${parseInt(m[1], 16)}, ${parseInt(m[2], 16)}, ${parseInt(m[3], 16)}`;
  }

  function applyTheme(cfg, persistLocal = true) {
    current = Object.assign({}, DEFAULT_THEME, cfg);
    const root = document.documentElement;
    root.setAttribute('data-theme', current.mode === 'light' ? 'light' : 'dark');
    root.style.setProperty('--accent', current.accent);
    root.style.setProperty('--accent-rgb', hexToRgb(current.accent));
    root.style.setProperty('--blur-px', `${current.blur}px`);
    root.style.setProperty('--card-alpha', String((current.opacity / 100).toFixed(2)));
    root.style.setProperty('--radius-px', `${current.radius}px`);

    if (persistLocal) {
      try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(current));
      } catch (_) {}
    }

    renderBackground(current.bg_key);
    syncDrawerUI();
  }

  function stopCanvas() {
    if (rafId) {
      cancelAnimationFrame(rafId);
      rafId = 0;
    }
  }

  function renderBackground(bgKey) {
    const canvas = document.getElementById('bg-canvas');
    const video = document.getElementById('bg-video');
    const img = document.getElementById('bg-image');
    if (!canvas || !video || !img) return;

    const key = String(bgKey || 'preset:matrix');
    const matched = backgrounds.find((b) => b.media_url === key);
    const isPreset = key.startsWith('preset:');
    const isVideo =
      (matched && matched.type === 'video') ||
      /\.(mp4|webm|ogg)(\?.*)?$/i.test(key);

    canvas.classList.remove('active');
    video.classList.remove('active');
    img.classList.remove('active');
    stopCanvas();

    if (isPreset) {
      video.pause();
      video.removeAttribute('src');
      canvas.classList.add('active');
      activePreset = key;
      startCanvasPreset(canvas, key);
    } else if (isVideo) {
      video.src = key;
      video.classList.add('active');
      video.play().catch(() => {});
    } else {
      video.pause();
      video.removeAttribute('src');
      img.src = key;
      img.classList.add('active');
    }
  }

  function startCanvasPreset(canvas, presetKey) {
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    let w = (canvas.width = window.innerWidth);
    let h = (canvas.height = window.innerHeight);
    let lastDrawTs = 0;
    const minFrameMs = document.body.classList.contains('is-admin') ? 95 : 33;

    const onResize = () => {
      w = canvas.width = window.innerWidth;
      h = canvas.height = window.innerHeight;
    };
    window.removeEventListener('resize', canvas._resizeHandler || (() => {}));
    canvas._resizeHandler = onResize;
    window.addEventListener('resize', onResize);

    if (presetKey === 'preset:matrix') {
      const fontSize = 15;
      let cols = Math.ceil(w / fontSize);
      let drops = Array.from({ length: cols }, () => Math.random() * -40);
      const chars = '01アイウエオカキクケコABCDEF#$%&*';

      const draw = (ts = 0) => {
        if (activePreset !== 'preset:matrix') return;
        rafId = requestAnimationFrame(draw);
        if (document.hidden || (ts && ts - lastDrawTs < minFrameMs)) return;
        lastDrawTs = ts;
        const isLight = current.mode === 'light';
        ctx.fillStyle = isLight ? 'rgba(236, 243, 248, 0.14)' : 'rgba(5, 10, 16, 0.10)';
        ctx.fillRect(0, 0, w, h);

        if (Math.ceil(w / fontSize) !== cols) {
          cols = Math.ceil(w / fontSize);
          drops = Array.from({ length: cols }, () => Math.random() * -40);
        }

        ctx.fillStyle = current.accent || '#00FF66';
        ctx.font = `${fontSize}px JetBrains Mono, monospace`;
        for (let i = 0; i < drops.length; i++) {
          const ch = chars[(Math.random() * chars.length) | 0];
          ctx.fillText(ch, i * fontSize, drops[i] * fontSize);
          if (drops[i] * fontSize > h && Math.random() > 0.975) drops[i] = 0;
          drops[i] += 0.62;
        }
      };
      draw();
      return;
    }

    if (presetKey === 'preset:starfield') {
      const stars = Array.from({ length: 130 }, () => ({
        x: Math.random() * w,
        y: Math.random() * h,
        r: Math.random() * 1.8 + 0.4,
        vx: (Math.random() - 0.5) * 0.35,
        vy: (Math.random() - 0.5) * 0.35,
      }));
      const draw = (ts = 0) => {
        if (activePreset !== 'preset:starfield') return;
        rafId = requestAnimationFrame(draw);
        if (document.hidden || (ts && ts - lastDrawTs < minFrameMs)) return;
        lastDrawTs = ts;
        const isLight = current.mode === 'light';
        ctx.fillStyle = isLight ? '#E6F0F8' : '#050a12';
        ctx.fillRect(0, 0, w, h);

        for (let i = 0; i < stars.length; i++) {
          const s = stars[i];
          s.x = (s.x + s.vx + w) % w;
          s.y = (s.y + s.vy + h) % h;
          ctx.beginPath();
          ctx.arc(s.x, s.y, s.r, 0, Math.PI * 2);
          ctx.fillStyle = i % 3 === 0 ? current.accent : '#00F0FF';
          ctx.fill();

          for (let j = i + 1; j < stars.length; j++) {
            const o = stars[j];
            const dx = s.x - o.x;
            const dy = s.y - o.y;
            const dist = dx * dx + dy * dy;
            if (dist < 13000) {
              ctx.strokeStyle = `rgba(0, 240, 255, ${(1 - dist / 13000) * 0.16})`;
              ctx.lineWidth = 0.7;
              ctx.beginPath();
              ctx.moveTo(s.x, s.y);
              ctx.lineTo(o.x, o.y);
              ctx.stroke();
            }
          }
        }
      };
      draw();
      return;
    }

    if (presetKey === 'preset:cybercity') {
      let t = 0;
      const buildings = Array.from({ length: 34 }, (_, idx) => ({
        x: idx / 34,
        w: 0.022 + Math.random() * 0.025,
        h: 0.18 + Math.random() * 0.38,
        hue: idx % 2 === 0 ? '#00F0FF' : '#00FF66',
      }));
      const draw = (ts = 0) => {
        if (activePreset !== 'preset:cybercity') return;
        rafId = requestAnimationFrame(draw);
        if (document.hidden || (ts && ts - lastDrawTs < minFrameMs)) return;
        lastDrawTs = ts;
        t += 0.016;
        const grad = ctx.createLinearGradient(0, 0, 0, h);
        grad.addColorStop(0, '#040914');
        grad.addColorStop(0.55, '#091b2c');
        grad.addColorStop(1, '#04121b');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, w, h);

        // 赛博霓虹光晕球
        const glow = ctx.createRadialGradient(w * 0.65, h * 0.32, 10, w * 0.65, h * 0.32, Math.max(w, h) * 0.35);
        glow.addColorStop(0, `rgba(${hexToRgb(current.accent)}, 0.25)`);
        glow.addColorStop(1, 'transparent');
        ctx.fillStyle = glow;
        ctx.fillRect(0, 0, w, h);

        // 建筑剪影与霓虹窗格
        buildings.forEach((b, idx) => {
          const bx = b.x * w;
          const bw = b.w * w;
          const bh = b.h * h;
          const by = h - bh;
          ctx.fillStyle = 'rgba(5, 12, 22, 0.92)';
          ctx.fillRect(bx, by, bw, bh);
          ctx.strokeStyle = `rgba(0, 240, 255, 0.28)`;
          ctx.strokeRect(bx, by, bw, bh);
          for (let wy = by + 12; wy < h - 18; wy += 16) {
            if (Math.sin(t + idx + wy) > -0.2) {
              ctx.fillStyle = wy % 32 === 0 ? current.accent : 'rgba(0, 240, 255, 0.55)';
              ctx.fillRect(bx + 5, wy, Math.max(4, bw - 10), 4);
            }
          }
        });
      };
      draw();
      return;
    }

    // preset:grid 极简透视赛博网格
    let offset = 0;
    const drawGrid = (ts = 0) => {
      if (activePreset !== 'preset:grid') return;
      rafId = requestAnimationFrame(drawGrid);
      if (document.hidden || (ts && ts - lastDrawTs < minFrameMs)) return;
      lastDrawTs = ts;
      offset = (offset + 0.8) % 44;
      const isLight = current.mode === 'light';
      ctx.fillStyle = isLight ? '#EBF3FA' : '#050a11';
      ctx.fillRect(0, 0, w, h);

      ctx.strokeStyle = isLight
        ? 'rgba(15, 40, 70, 0.08)'
        : `rgba(${hexToRgb(current.accent)}, 0.13)`;
      ctx.lineWidth = 1;
      for (let x = 0; x < w; x += 44) {
        ctx.beginPath();
        ctx.moveTo(x, 0);
        ctx.lineTo(x, h);
        ctx.stroke();
      }
      for (let y = offset; y < h; y += 44) {
        ctx.beginPath();
        ctx.moveTo(0, y);
        ctx.lineTo(w, y);
        ctx.stroke();
      }
    };
    drawGrid();
  }

  function syncDrawerUI() {
    document.querySelectorAll('#visual-drawer .mode-btn').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.mode === current.mode);
    });
    document.querySelectorAll('#accent-swatches .swatch-btn').forEach((btn) => {
      btn.classList.toggle('active', (btn.dataset.accent || '').toUpperCase() === current.accent.toUpperCase());
    });

    const blurEl = document.getElementById('slider-blur');
    const opEl = document.getElementById('slider-opacity');
    const radEl = document.getElementById('slider-radius');
    if (blurEl) {
      blurEl.value = String(current.blur);
      const v = document.getElementById('val-blur');
      if (v) v.textContent = `${current.blur}px`;
    }
    if (opEl) {
      opEl.value = String(current.opacity);
      const v = document.getElementById('val-opacity');
      if (v) v.textContent = `${current.opacity}%`;
    }
    if (radEl) {
      radEl.value = String(current.radius);
      const v = document.getElementById('val-radius');
      if (v) v.textContent = `${current.radius}px`;
    }

    renderDrawerBgGrid();
  }

  function presetThumbGradient(url) {
    switch (url) {
      case 'preset:matrix':
        return 'linear-gradient(135deg,#041d11,#0a3b22,#041019)';
      case 'preset:cybercity':
        return 'linear-gradient(135deg,#07192f,#0f3554,#08202c)';
      case 'preset:starfield':
        return 'linear-gradient(135deg,#090d26,#171c45,#040814)';
      default:
        return 'linear-gradient(135deg,#0b1622,#132436,#070e17)';
    }
  }

  function renderDrawerBgGrid() {
    const grid = document.getElementById('drawer-bg-grid');
    if (!grid) return;

    const list = backgrounds.length
      ? backgrounds
      : [
          { name: '矩阵雨', media_url: 'preset:matrix', type: 'preset' },
          { name: '赛博都市', media_url: 'preset:cybercity', type: 'preset' },
          { name: '星空粒子', media_url: 'preset:starfield', type: 'preset' },
          { name: '极简网格', media_url: 'preset:grid', type: 'preset' },
        ];

    grid.innerHTML = list
      .slice(0, 8)
      .map((bg) => {
        const isActive = bg.media_url === current.bg_key;
        let mediaHtml = '';
        if (bg.type === 'image' && bg.media_url) {
          mediaHtml = `<img src="${BlogAPI.escapeHtml(bg.media_url)}" alt="">`;
        } else if (bg.type === 'video' && bg.media_url) {
          mediaHtml = `<video src="${BlogAPI.escapeHtml(bg.media_url)}" muted playsinline></video>`;
        }
        const styleBg = bg.type === 'preset' ? `style="background:${presetThumbGradient(bg.media_url)};"` : '';
        return `
          <div class="bg-thumb-card ${isActive ? 'active' : ''}" data-bg-key="${BlogAPI.escapeHtml(bg.media_url)}" ${styleBg}>
            ${mediaHtml}
            ${isActive ? '<span class="bg-thumb-check">✓</span>' : ''}
            <span class="bg-thumb-label">${BlogAPI.escapeHtml(bg.name)}${bg.type === 'preset' ? ' <span class="mono" style="color:var(--accent);font-size:10px;">LIVE</span>' : ''}</span>
          </div>
        `;
      })
      .join('');

    grid.querySelectorAll('.bg-thumb-card').forEach((card) => {
      card.addEventListener('click', () => {
        applyTheme({ ...current, bg_key: card.dataset.bgKey }, true);
      });
    });
  }

  function bindDrawerControls() {
    const drawer = document.getElementById('visual-drawer');
    const backdrop = document.getElementById('drawer-backdrop');
    const openBtn = document.getElementById('btn-open-drawer');
    if (!drawer) return;

    const toggle = (open) => {
      drawer.classList.toggle('open', open);
      if (backdrop) backdrop.classList.toggle('open', open);
      if (openBtn) openBtn.classList.toggle('active', open);
    };

    if (openBtn) openBtn.addEventListener('click', () => toggle(!drawer.classList.contains('open')));
    if (backdrop) backdrop.addEventListener('click', () => toggle(false));

    drawer.querySelectorAll('.mode-btn').forEach((btn) => {
      btn.addEventListener('click', () => applyTheme({ ...current, mode: btn.dataset.mode }, true));
    });

    drawer.querySelectorAll('.swatch-btn').forEach((btn) => {
      btn.addEventListener('click', () => applyTheme({ ...current, accent: btn.dataset.accent }, true));
    });

    const blurEl = document.getElementById('slider-blur');
    const opEl = document.getElementById('slider-opacity');
    const radEl = document.getElementById('slider-radius');

    if (blurEl) blurEl.addEventListener('input', () => applyTheme({ ...current, blur: Number(blurEl.value) }, true));
    if (opEl) opEl.addEventListener('input', () => applyTheme({ ...current, opacity: Number(opEl.value) }, true));
    if (radEl) radEl.addEventListener('input', () => applyTheme({ ...current, radius: Number(radEl.value) }, true));

    const resetBtn = document.getElementById('btn-reset-theme');
    if (resetBtn) {
      resetBtn.addEventListener('click', () => {
        localStorage.removeItem(STORAGE_KEY);
        applyTheme({ ...serverDefault }, false);
        BlogAPI.toast('已恢复全站默认视觉配置');
      });
    }

    const saveSiteBtn = document.getElementById('btn-save-site-theme');
    if (saveSiteBtn) {
      saveSiteBtn.addEventListener('click', async () => {
        try {
          await BlogAPI.refreshAuth();
          if (!BlogAPI.state.authenticated) {
            BlogAPI.toast('请先登录管理后台 (admin.php) 后再保存为全站默认', true);
            return;
          }
          await BlogAPI.request('api/settings.php', {
            method: 'POST',
            json: { theme_default: current },
          });
          serverDefault = { ...current };
          BlogAPI.toast('已保存为全站默认视觉主题（写入 MySQL site_settings）');
        } catch (err) {
          BlogAPI.toast(err.message || '保存失败', true);
        }
      });
    }

    const addUrlBtn = document.getElementById('btn-drawer-add-bg-url');
    if (addUrlBtn) {
      addUrlBtn.addEventListener('click', async () => {
        const url = window.prompt('请输入外部高清视频 (MP4/WebM) 或图片直链 URL (https://...)：');
        if (!url || !/^https?:\/\//i.test(url.trim())) {
          if (url) BlogAPI.toast('请输入合法的 http/https 地址', true);
          return;
        }
        const cleanUrl = url.trim();
        // 访客可直接本地预览；若已登录管理员则同步入库
        applyTheme({ ...current, bg_key: cleanUrl }, true);
        try {
          const me = await BlogAPI.refreshAuth();
          if (me.authenticated) {
            const type = /\.(mp4|webm|ogg)(\?.*)?$/i.test(cleanUrl) ? 'video' : 'image';
            await BlogAPI.request('api/backgrounds.php?action=add_url', {
              method: 'POST',
              json: { name: '外部直链背景', media_url: cleanUrl, type },
            });
            await loadBackgrounds();
            BlogAPI.toast('已添加至背景库并应用');
          } else {
            BlogAPI.toast('已在本地预览外部背景（登录后台可保存至全站背景库）');
          }
        } catch (err) {
          BlogAPI.toast(err.message, true);
        }
      });
    }
  }

  async function loadBackgrounds() {
    try {
      const data = await BlogAPI.request('api/backgrounds.php');
      backgrounds = data.items || [];
      renderDrawerBgGrid();
    } catch (_) {}
  }

  async function init(initialServerTheme) {
    if (initialServerTheme && typeof initialServerTheme === 'object') {
      serverDefault = Object.assign({}, DEFAULT_THEME, initialServerTheme);
    }

    let localSaved = null;
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (raw) localSaved = JSON.parse(raw);
    } catch (_) {}

    await loadBackgrounds();
    applyTheme(localSaved ? Object.assign({}, serverDefault, localSaved) : serverDefault, false);
    bindDrawerControls();
  }

  global.CyberTheme = {
    init,
    applyTheme,
    loadBackgrounds,
    getCurrent: () => ({ ...current }),
    getServerDefault: () => ({ ...serverDefault }),
  };
})(window);
