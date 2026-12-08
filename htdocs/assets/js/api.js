/* ==========================================================================
   API Client, CSRF Injection, Toast Notifications & Format Helpers
   ========================================================================== */
(function (global) {
  'use strict';

  const state = {
    csrfToken: '',
    authenticated: false,
    user: null,
    needsSetup: false,
  };

  function toast(message, isError = false) {
    const box = document.getElementById('toast-container');
    if (!box) return;
    const el = document.createElement('div');
    el.className = 'toast-item' + (isError ? ' is-error' : '');
    el.innerHTML = `<span class="toast-dot"></span><span>${escapeHtml(String(message))}</span>`;
    box.appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transition = 'opacity 0.25s ease';
      setTimeout(() => el.remove(), 260);
    }, isError ? 4200 : 2800);
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1024 * 1024 * 1024) return (n / (1024 * 1024)).toFixed(2) + ' MB';
    return (n / (1024 * 1024 * 1024)).toFixed(2) + ' GB';
  }

  function formatNumber(n) {
    const num = Number(n) || 0;
    if (num >= 10000) return (num / 1000).toFixed(1) + 'k';
    if (num >= 1000) return (num / 1000).toFixed(1) + 'k';
    return String(num);
  }

  function formatTime(sec) {
    const s = Math.max(0, Math.floor(Number(sec) || 0));
    const m = Math.floor(s / 60);
    const r = s % 60;
    return String(m).padStart(2, '0') + ':' + String(r).padStart(2, '0');
  }

  function formatDate(dtStr) {
    if (!dtStr) return '';
    return String(dtStr).slice(0, 10);
  }

  async function request(url, options = {}) {
    const opts = Object.assign({ method: 'GET', credentials: 'same-origin' }, options);
    const headers = new Headers(opts.headers || {});
    const method = (opts.method || 'GET').toUpperCase();

    if (method !== 'GET' && method !== 'HEAD' && state.csrfToken) {
      headers.set('X-CSRF-Token', state.csrfToken);
    }
    if (opts.json !== undefined) {
      headers.set('Content-Type', 'application/json; charset=utf-8');
      opts.body = JSON.stringify(opts.json);
      delete opts.json;
    }
    opts.headers = headers;

    const resp = await fetch(url, opts);
    let data = null;
    try {
      data = await resp.json();
    } catch (_) {
      throw new Error(`接口响应异常 (HTTP ${resp.status})`);
    }
    if (!resp.ok || !data || data.ok === false) {
      const err = new Error((data && data.error) || `请求失败 (${resp.status})`);
      err.status = resp.status;
      err.code = data && data.code;
      throw err;
    }
    return data.data;
  }

  async function refreshAuth() {
    const data = await request('api/auth.php?action=me');
    state.csrfToken = data.csrf_token || '';
    state.authenticated = Boolean(data.authenticated);
    state.user = data.user || null;
    state.needsSetup = Boolean(data.needs_setup);
    return data;
  }

  global.BlogAPI = {
    state,
    request,
    refreshAuth,
    toast,
    escapeHtml,
    formatBytes,
    formatNumber,
    formatTime,
    formatDate,
  };
})(window);
