/* ==========================================================================
   Zero-Dependency Secure Markdown Renderer + TOC Extractor + Syntax Highlight
   支持：标题/目录提取、发光引用块、数据表格、嵌入式代码块(语言+复制)、列表、图片、行内代码
   ========================================================================== */
(function (global) {
  'use strict';

  function esc(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function safeUrl(raw) {
    const u = String(raw || '').trim();
    if (/^(https?:\/\/|uploads\/|\/|#)/i.test(u)) return esc(u);
    return '#';
  }

  function highlightCode(code) {
    const tokenRe = /(\/\/[^\n]*|#[^\n]*)|("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')|\b(def|return|import|from|class|for|in|if|else|elif|while|break|const|let|var|function|async|await|try|catch|public|private|static|new|echo|SELECT|FROM|WHERE|INSERT|INTO|VALUES|CREATE|TABLE)\b|\b(\d+(?:\.\d+)?)\b/g;
    let out = '';
    let last = 0;
    const raw = String(code ?? '');
    let m;
    while ((m = tokenRe.exec(raw)) !== null) {
      if (m.index > last) out += esc(raw.slice(last, m.index));
      if (m[1]) out += `<span class="tok-cm">${esc(m[1])}</span>`;
      else if (m[2]) out += `<span class="tok-str">${esc(m[2])}</span>`;
      else if (m[3]) out += `<span class="tok-kw">${esc(m[3])}</span>`;
      else if (m[4]) out += `<span class="tok-num">${esc(m[4])}</span>`;
      last = m.index + m[0].length;
    }
    if (last < raw.length) out += esc(raw.slice(last));
    return out;
  }

  function renderInline(text) {
    let out = esc(text);
    // 行内代码先占位保护
    const inlineCodes = [];
    out = out.replace(/`([^`]+)`/g, (_, c) => {
      const idx = inlineCodes.length;
      inlineCodes.push(`<code>${c}</code>`);
      return `\u0000IC${idx}\u0000`;
    });

    // 图片 ![alt](url)
    out = out.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (_, alt, url) => {
      return `<img src="${safeUrl(url)}" alt="${alt}" loading="lazy">`;
    });
    // 链接 [label](url)
    out = out.replace(/\[([^\]]+)\]\(([^)]+)\)/g, (_, label, url) => {
      const href = safeUrl(url);
      const ext = /^https?:\/\//i.test(url) ? ' target="_blank" rel="noopener noreferrer"' : '';
      return `<a href="${href}"${ext}>${label}</a>`;
    });
    // 粗体 / 斜体 / 删除线
    out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    out = out.replace(/~~([^~]+)~~/g, '<del>$1</del>');

    out = out.replace(/\u0000IC(\d+)\u0000/g, (_, idx) => inlineCodes[Number(idx)] || '');
    return out;
  }

  function render(mdText) {
    const src = String(mdText || '').replace(/\r\n?/g, '\n');
    const lines = src.split('\n');
    const toc = [];
    const out = [];
    let i = 0;
    let headingCounter = 0;

    while (i < lines.length) {
      const line = lines[i];

      // 1. 围栏代码块 ```lang
      const fence = line.match(/^```([a-zA-Z0-9_+-]*)\s*$/);
      if (fence) {
        const lang = fence[1] || 'text';
        const buf = [];
        i++;
        while (i < lines.length && !/^```\s*$/.test(lines[i])) {
          buf.push(lines[i]);
          i++;
        }
        i++; // skip closing ```
        const rawCode = buf.join('\n');
        const encoded = btoa(unescape(encodeURIComponent(rawCode)));
        out.push(
          `<div class="md-code-window">` +
            `<div class="md-code-header">` +
              `<span class="md-code-lang">&gt;_ ${esc(lang)}</span>` +
              `<button type="button" class="md-code-copy" data-code-b64="${encoded}">复制</button>` +
            `</div>` +
            `<pre><code>${highlightCode(rawCode, lang)}</code></pre>` +
          `</div>`
        );
        continue;
      }

      // 2. 空行
      if (/^\s*$/.test(line)) {
        i++;
        continue;
      }

      // 3. 标题 #..####
      const hMatch = line.match(/^(#{1,4})\s+(.+)$/);
      if (hMatch) {
        const level = hMatch[1].length;
        const rawTitle = hMatch[2].trim();
        headingCounter++;
        const id = 'sec-' + headingCounter;
        if (level >= 2 && level <= 3) {
          toc.push({ id, level, text: rawTitle });
        }
        out.push(`<h${level} id="${id}">${renderInline(rawTitle)}</h${level}>`);
        i++;
        continue;
      }

      // 4. 分割线
      if (/^(\-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
        out.push('<hr style="border:none;border-top:1px solid var(--border-subtle);margin:20px 0;">');
        i++;
        continue;
      }

      // 5. 引用块 >
      if (/^>\s?/.test(line)) {
        const qLines = [];
        while (i < lines.length && /^>\s?/.test(lines[i])) {
          qLines.push(lines[i].replace(/^>\s?/, ''));
          i++;
        }
        const qHtml = qLines.map((l) => `<p>${renderInline(l)}</p>`).join('');
        out.push(`<blockquote>${qHtml}</blockquote>`);
        continue;
      }

      // 6. 表格 | a | b |
      if (line.includes('|') && i + 1 < lines.length && /^\s*\|?[\s:-]+\|[\s|:-]*$/.test(lines[i + 1])) {
        const parseCells = (rowStr) =>
          rowStr.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
        const headers = parseCells(line);
        i += 2; // skip header & separator
        const rows = [];
        while (i < lines.length && lines[i].includes('|') && !/^\s*$/.test(lines[i])) {
          rows.push(parseCells(lines[i]));
          i++;
        }
        const thead = `<thead><tr>${headers.map((h) => `<th>${renderInline(h)}</th>`).join('')}</tr></thead>`;
        const tbody = `<tbody>${rows
          .map((r) => `<tr>${r.map((c) => `<td>${renderInline(c)}</td>`).join('')}</tr>`)
          .join('')}</tbody>`;
        out.push(`<div class="md-table-wrap"><table>${thead}${tbody}</table></div>`);
        continue;
      }

      // 7. 无序 / 有序列表
      if (/^\s*[-*+]\s+/.test(line)) {
        const items = [];
        while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
          items.push(`<li>${renderInline(lines[i].replace(/^\s*[-*+]\s+/, ''))}</li>`);
          i++;
        }
        out.push(`<ul>${items.join('')}</ul>`);
        continue;
      }
      if (/^\s*\d+\.\s+/.test(line)) {
        const items = [];
        while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
          items.push(`<li>${renderInline(lines[i].replace(/^\s*\d+\.\s+/, ''))}</li>`);
          i++;
        }
        out.push(`<ol>${items.join('')}</ol>`);
        continue;
      }

      // 8. 普通段落
      const pLines = [];
      while (
        i < lines.length &&
        !/^\s*$/.test(lines[i]) &&
        !/^(#{1,4}\s|```|>\s?|\s*[-*+]\s+|\s*\d+\.\s+)/.test(lines[i])
      ) {
        pLines.push(lines[i]);
        i++;
      }
      out.push(`<p>${renderInline(pLines.join(' '))}</p>`);
    }

    return { html: out.join('\n'), toc };
  }

  function bindCopyButtons(container) {
    if (!container) return;
    container.querySelectorAll('.md-code-copy').forEach((btn) => {
      if (btn.dataset.bound) return;
      btn.dataset.bound = '1';
      btn.addEventListener('click', async () => {
        try {
          const code = decodeURIComponent(escape(atob(btn.dataset.codeB64 || '')));
          await navigator.clipboard.writeText(code);
          btn.textContent = '已复制 ✓';
          setTimeout(() => (btn.textContent = '复制'), 1600);
        } catch (_) {
          if (global.BlogAPI) global.BlogAPI.toast('复制失败，请手动选中复制', true);
        }
      });
    });
  }

  global.CyberMarkdown = { render, bindCopyButtons };
})(window);
