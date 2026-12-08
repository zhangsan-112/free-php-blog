/* ==========================================================================
   Persistent SPA Floating Music Console + LRC Sync Lyrics + Spectrum Bars
   跨页面切换不断音；支持 Web Audio API 真实频谱 + 跨域自动降级模拟节拍频谱
   ========================================================================== */
(function (global) {
  'use strict';

  const FAV_STORAGE_KEY = 'cyber_blog_music_favs_v1';
  const PLAYER_STATE_KEY = 'cyber_blog_player_state_v1';
  const audio = document.getElementById('global-audio');
  let tracks = [];
  let currentIndex = -1;
  let activeExternalTrack = null;
  let activeExternalQueue = []; // 当前外部队列（搜歌结果 / 收藏夹 / 酷狗云歌单）
  let activeExternalIdx = -1;
  let playMode = 'loop'; // loop | single | shuffle
  let parsedLyrics = [];
  let activeLyricIdx = -1;
  let kgSearchResults = [];
  let kgPlaylists = [];
  let kgActivePlaylistTracks = [];
  let kgSelectedPlId = '__local_favs__';
  let kgSearchDebounce = 0;
  let lastPersistTs = 0;
  let spectrumRaf = 0;
  const COLLAPSED_KEY = 'cyber_blog_player_collapsed_v1';

  function loadPlayerState() {
    try {
      const raw = localStorage.getItem(PLAYER_STATE_KEY);
      const obj = raw ? JSON.parse(raw) : null;
      return obj && typeof obj === 'object' ? obj : null;
    } catch (_) {
      return null;
    }
  }

  function savePlayerState(force = false) {
    if (!audio) return;
    const now = Date.now();
    if (!force && now - lastPersistTs < 1500) return;
    lastPersistTs = now;
    try {
      const cur = getActiveTrack();
      const payload = {
        trackId: !activeExternalTrack && cur && cur.id ? Number(cur.id) : 0,
        audioUrl: cur ? String(cur.audio_url || '') : '',
        externalTrack: activeExternalTrack
          ? {
              hash: activeExternalTrack.hash || '',
              album_id: String(activeExternalTrack.album_id || '0'),
              album_audio_id: Number(activeExternalTrack.album_audio_id || 0),
              title: activeExternalTrack.title || '',
              artist: activeExternalTrack.artist || '',
              cover: activeExternalTrack.cover_url || activeExternalTrack.cover || '',
              duration: Number(activeExternalTrack.duration_sec || activeExternalTrack.duration || 0),
              is_vip: Boolean(activeExternalTrack.is_vip),
            }
          : null,
        currentTime: Number(audio.currentTime || 0),
        isPlaying: !audio.paused,
        volume: Number(audio.volume),
        playMode,
      };
      localStorage.setItem(PLAYER_STATE_KEY, JSON.stringify(payload));
    } catch (_) {}
  }

  function seekAfterLoad(targetSec) {
    if (!audio || !(targetSec > 0)) return;
    const applySeek = () => {
      try {
        if (!audio.duration || targetSec < audio.duration) {
          audio.currentTime = targetSec;
        }
      } catch (_) {}
    };
    if (audio.readyState >= 1) {
      applySeek();
    } else {
      audio.addEventListener('loadedmetadata', applySeek, { once: true });
    }
  }

  function loadLocalFavs() {
    try {
      const raw = localStorage.getItem(FAV_STORAGE_KEY);
      const arr = raw ? JSON.parse(raw) : [];
      return Array.isArray(arr) ? arr : [];
    } catch (_) {
      return [];
    }
  }

  function saveLocalFavs(list) {
    try {
      localStorage.setItem(FAV_STORAGE_KEY, JSON.stringify(list.slice(0, 200)));
    } catch (_) {}
  }

  function isTrackFavorited(song) {
    if (!song) return false;
    const h = String(song.hash || extractHashFromMarker(song.audio_url)).toLowerCase();
    if (!h) return false;
    return loadLocalFavs().some((f) => String(f.hash || '').toLowerCase() === h);
  }

  function extractHashFromMarker(url) {
    const m = String(url || '').match(/^kugou:\/\/([a-f0-9]{32})/i);
    return m ? m[1].toLowerCase() : '';
  }

  async function toggleFavoriteSong(song) {
    if (!song) return;
    const hash = String(song.hash || extractHashFromMarker(song.audio_url)).toLowerCase();
    if (!hash) {
      BlogAPI.toast('当前曲目为本地/外链曲目，已在站内歌单中');
      return;
    }

    const favs = loadLocalFavs();
    const existIdx = favs.findIndex((f) => String(f.hash || '').toLowerCase() === hash);
    if (existIdx >= 0) {
      favs.splice(existIdx, 1);
      saveLocalFavs(favs);
      BlogAPI.toast(`已取消收藏《${song.title}》`);
    } else {
      const cleanSong = {
        hash,
        album_id: String(song.album_id || '0'),
        album_audio_id: Number(song.album_audio_id || 0),
        title: song.title || '未知歌曲',
        artist: song.artist || 'Unknown',
        album: song.album || '',
        cover: song.cover || song.cover_url || '',
        duration: Number(song.duration || song.duration_sec || 0),
        is_vip: Boolean(song.is_vip),
      };
      favs.unshift(cleanSong);
      saveLocalFavs(favs);

      // 若当前浏览器已登录管理员，同步写入站内数据库歌单并尝试同步酷狗「我喜欢」
      try {
        const auth = await BlogAPI.refreshAuth();
        if (auth.authenticated) {
          const res = await BlogAPI.request('api/kugou.php?action=collect', {
            method: 'POST',
            json: Object.assign({ target: 'both' }, cleanSong),
          });
          if (res.site_saved) {
            const mData = await BlogAPI.request('api/music.php');
            tracks = mData.items || tracks;
          }
          BlogAPI.toast(
            res.kugou_saved
              ? `已收藏《${cleanSong.title}》并同步至站内歌单与酷狗「我喜欢」`
              : `已收藏《${cleanSong.title}》并保存至博客站内歌单`
          );
        } else {
          BlogAPI.toast(`已收藏《${cleanSong.title}》至本地收藏夹`);
        }
      } catch (_) {
        BlogAPI.toast(`已收藏《${cleanSong.title}》至本地收藏夹`);
      }
    }

    updateFavButtonUI();
    renderSearchResultsUI();
    renderFavsPaneUI();
    renderPlaylistDOM();
  }

  function updateFavButtonUI() {
    const btn = document.getElementById('btn-fav-current');
    if (!btn) return;
    const cur = getActiveTrack();
    const isFav = isTrackFavorited(cur);
    btn.innerHTML = isFav ? '&#9829;' : '&#9825;';
    btn.classList.toggle('active', isFav);
    btn.style.color = isFav ? '#FF4D79' : '';
  }

  // Web Audio API 频谱状态
  let audioCtx = null;
  let analyser = null;
  let freqData = null;
  let webAudioReady = false;
  let spectrumPhase = 0;

  /**
   * 标准 LRC 歌词解析器，支持 [mm:ss.xx] 与单行多时间戳 [00:12.00][01:02.50]歌词
   */
  function parseLrc(lrcText) {
    const raw = String(lrcText || '').trim();
    if (!raw) return [];
    const lines = raw.split(/\r?\n/);
    const result = [];
    const tagRe = /\[(\d{1,3}):(\d{2})(?:\.(\d{1,3}))?\]/g;

    for (const line of lines) {
      let match;
      const times = [];
      tagRe.lastIndex = 0;
      while ((match = tagRe.exec(line)) !== null) {
        const min = parseInt(match[1], 10);
        const sec = parseInt(match[2], 10);
        const msStr = match[3] || '0';
        const frac = parseInt(msStr.padEnd(3, '0').slice(0, 3), 10) / 1000;
        times.push(min * 60 + sec + frac);
      }
      const text = line.replace(tagRe, '').trim();
      if (times.length && text) {
        for (const t of times) {
          result.push({ time: t, text });
        }
      }
    }
    result.sort((a, b) => a.time - b.time);
    return result;
  }

  function initWebAudio() {
    if (webAudioReady || !audio) return;
    try {
      const AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return;
      audioCtx = new AC();
      const source = audioCtx.createMediaElementSource(audio);
      analyser = audioCtx.createAnalyser();
      analyser.fftSize = 64;
      source.connect(analyser);
      analyser.connect(audioCtx.destination);
      freqData = new Uint8Array(analyser.frequencyBinCount);
      webAudioReady = true;
    } catch (_) {
      // 跨域外链音频被 CORS 限制时静默降级为模拟节拍频谱，保证正常播放
      webAudioReady = false;
    }
  }

  function renderCoverHtml(url) {
    if (url) {
      return `<img src="${BlogAPI.escapeHtml(url)}" alt="cover">`;
    }
    return '<span style="font-size:20px;color:var(--accent);">&#9835;</span>';
  }

  function getActiveTrack() {
    return activeExternalTrack || tracks[currentIndex] || null;
  }

  function updateTrackUI() {
    const track = getActiveTrack();
    const miniTitle = document.getElementById('mini-title');
    const miniArtist = document.getElementById('mini-artist');
    const miniCover = document.getElementById('mini-cover');
    const bigTitle = document.getElementById('big-title');
    const bigArtist = document.getElementById('big-artist');
    const bigCover = document.getElementById('big-cover');

    if (!track) {
      if (miniTitle) miniTitle.textContent = '暂无曲目';
      if (miniArtist) miniArtist.textContent = '点击右侧放大镜可搜索酷狗概念版曲库';
      if (bigTitle) bigTitle.textContent = '暂无曲目';
      if (bigArtist) bigArtist.textContent = '支持酷狗概念版搜歌、本地上传或外部直链';
      return;
    }

    if (miniTitle) miniTitle.textContent = track.title;
    if (miniArtist) miniArtist.textContent = track.artist || 'Unknown';
    if (miniCover) miniCover.innerHTML = renderCoverHtml(track.cover_url || track.cover || '');
    if (bigTitle) bigTitle.textContent = track.title;
    if (bigArtist) bigArtist.textContent = track.artist || 'Unknown';
    if (bigCover) bigCover.innerHTML = renderCoverHtml(track.cover_url || track.cover || '');

    parsedLyrics = parseLrc(track.lrc_content);
    activeLyricIdx = -1;
    renderLyricsDOM();
    renderPlaylistDOM();
    updateFavButtonUI();
  }

  function renderPlaylistDOM() {
    const tabLocal = document.getElementById('tab-local-playlist');
    const listEl = document.getElementById('playlist-scroll');
    if (tabLocal) tabLocal.textContent = `站内歌单 (${tracks.length})`;
    if (!listEl) return;

    if (!tracks.length) {
      listEl.innerHTML = '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:16px;text-align:center;">歌单为空，可切换到右侧「酷狗搜歌」直接搜索播放</div>';
      return;
    }

    listEl.innerHTML = tracks
      .map((t, i) => {
        const active = !activeExternalTrack && i === currentIndex ? 'active' : '';
        const num = String(i + 1).padStart(2, '0');
        const dur = t.duration_sec ? BlogAPI.formatTime(t.duration_sec) : '--:--';
        const isKg = String(t.audio_url || '').startsWith('kugou://');
        return `
          <div class="playlist-row ${active}" data-index="${i}">
            <span class="mono" style="opacity:0.75;">${num}</span>
            <div style="min-width:0;">
              <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:${active ? 700 : 500};">
                ${isKg ? '<span class="mono" style="color:var(--cyan);font-size:10px;margin-right:4px;">[KG]</span>' : ''}
                ${BlogAPI.escapeHtml(t.title)} - <span style="opacity:0.72;">${BlogAPI.escapeHtml(t.artist || '')}</span>
              </div>
            </div>
            <span class="mono" style="font-size:11.5px;opacity:0.75;">${dur}</span>
          </div>
        `;
      })
      .join('');

    listEl.querySelectorAll('.playlist-row').forEach((row) => {
      row.addEventListener('click', () => selectTrack(Number(row.dataset.index), true));
    });
  }

  function renderLyricsDOM() {
    const vp = document.getElementById('lyrics-viewport');
    if (!vp) return;
    if (!parsedLyrics.length) {
      vp.innerHTML = '<div class="lyric-line active">纯音乐 / 暂无同步 .lrc 歌词</div>';
      return;
    }
    vp.innerHTML = parsedLyrics
      .map((l, idx) => `<div class="lyric-line" data-lrc-idx="${idx}">${BlogAPI.escapeHtml(l.text)}</div>`)
      .join('');
  }

  function syncLyrics(currentTime) {
    if (!parsedLyrics.length) return;
    let idx = -1;
    for (let i = 0; i < parsedLyrics.length; i++) {
      if (currentTime + 0.15 >= parsedLyrics[i].time) {
        idx = i;
      } else {
        break;
      }
    }
    if (idx === activeLyricIdx) return;
    activeLyricIdx = idx;

    const vp = document.getElementById('lyrics-viewport');
    if (!vp) return;
    const nodes = vp.querySelectorAll('.lyric-line');
    nodes.forEach((n, i) => n.classList.toggle('active', i === idx));
    if (idx >= 0 && nodes[idx]) {
      const targetTop = nodes[idx].offsetTop - vp.clientHeight / 2 + nodes[idx].clientHeight / 2;
      vp.scrollTo({ top: Math.max(0, targetTop), behavior: 'smooth' });
    }
  }

  function updatePlayButtonState() {
    const playing = audio && !audio.paused;
    const icon = playing ? '&#10074;&#10074;' : '&#9654;';
    const b1 = document.getElementById('btn-play');
    const b2 = document.getElementById('btn-big-play');
    const c1 = document.getElementById('mini-cover');
    const c2 = document.getElementById('big-cover');
    if (b1) b1.innerHTML = icon;
    if (b2) b2.innerHTML = icon;
    if (c1) c1.classList.toggle('spinning', playing);
    if (c2) c2.classList.toggle('spinning', playing);
  }

  function parseKugouMarker(marker) {
    const raw = String(marker || '').slice('kugou://'.length);
    const [hash, qs] = raw.split('?');
    const sp = new URLSearchParams(qs || '');
    return {
      hash: hash || '',
      album_id: sp.get('album_id') || '0',
      album_audio_id: sp.get('album_audio_id') || '0',
    };
  }

  async function loadAndPlayUrl(rawUrl, trackObj, autoPlay, resumeTime = 0, fromRestore = false) {
    if (!audio) return;
    let finalUrl = String(rawUrl || '');

    if (finalUrl.startsWith('kugou://')) {
      if (!autoPlay) {
        audio.removeAttribute('src');
        audio.dataset.pendingKgMarker = finalUrl;
        if (resumeTime > 0) {
          audio.dataset.pendingResumeTime = String(resumeTime);
        } else {
          delete audio.dataset.pendingResumeTime;
        }
        return;
      }
      const meta = parseKugouMarker(finalUrl);
      if (!fromRestore) {
        BlogAPI.toast(`正在解析酷狗概念版音源《${trackObj.title}》...`);
      }
      const qs = new URLSearchParams({
        action: 'play_url',
        hash: meta.hash,
        album_id: meta.album_id,
        album_audio_id: meta.album_audio_id,
        keyword: `${trackObj.artist || ''} - ${trackObj.title || ''}`,
        duration: String(trackObj.duration_sec || 0),
      });
      const res = await BlogAPI.request('api/kugou.php?' + qs.toString());
      finalUrl = res.audio_url;
      if (res.lrc_content) {
        trackObj.lrc_content = res.lrc_content;
        parsedLyrics = parseLrc(res.lrc_content);
        activeLyricIdx = -1;
        renderLyricsDOM();
      }
      delete audio.dataset.pendingKgMarker;
      delete audio.dataset.pendingResumeTime;
    } else {
      delete audio.dataset.pendingKgMarker;
      delete audio.dataset.pendingResumeTime;
    }

    const isLocalSameOrigin = finalUrl.startsWith('uploads/') || finalUrl.startsWith('/');
    if (isLocalSameOrigin) {
      audio.crossOrigin = 'anonymous';
    } else {
      audio.removeAttribute('crossorigin');
    }

    audio.src = finalUrl;
    audio.load();
    if (resumeTime > 0) {
      seekAfterLoad(resumeTime);
    }
    if (autoPlay) {
      const previewAudio = document.getElementById('admin-preview-audio');
      if (previewAudio && !previewAudio.paused) previewAudio.pause();
      if (isLocalSameOrigin) {
        initWebAudio();
        if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
      }
      audio.play().catch((err) => {
        if (fromRestore) {
          BlogAPI.toast('已同步上次播放曲目，点击 ▶ 继续播放');
        } else {
          BlogAPI.toast('音频播放受阻：' + (err.message || '请点击播放'), true);
        }
      });
    }
  }

  async function selectTrack(index, autoPlay = false, opts = {}) {
    if (!tracks.length) return;
    activeExternalTrack = null;
    currentIndex = (index + tracks.length) % tracks.length;
    const track = tracks[currentIndex];
    const resumeTime = Number(opts.resumeTime || 0);
    const fromRestore = Boolean(opts.fromRestore);
    updateTrackUI();
    if (!fromRestore) savePlayerState(true);
    try {
      await loadAndPlayUrl(track.audio_url, track, autoPlay, resumeTime, fromRestore);
    } catch (err) {
      BlogAPI.toast(err.message || '解析酷狗音源失败', true);
    }
  }

  async function playKugouTrack(song, queue = null, qIdx = -1, opts = {}) {
    const marker = `kugou://${song.hash}?album_id=${encodeURIComponent(song.album_id || '0')}&album_audio_id=${encodeURIComponent(song.album_audio_id || 0)}`;
    if (Array.isArray(queue) && queue.length) {
      activeExternalQueue = queue;
      activeExternalIdx = qIdx >= 0 ? qIdx : queue.findIndex((x) => x.hash === song.hash);
    }
    activeExternalTrack = {
      hash: song.hash,
      album_id: song.album_id || '0',
      album_audio_id: song.album_audio_id || 0,
      title: song.title,
      artist: song.artist,
      cover_url: song.cover || song.cover_url || '',
      audio_url: marker,
      lrc_content: '',
      duration_sec: song.duration || song.duration_sec || 0,
      is_vip: Boolean(song.is_vip),
    };
    const autoPlay = opts.autoPlay !== undefined ? Boolean(opts.autoPlay) : true;
    const resumeTime = Number(opts.resumeTime || 0);
    const fromRestore = Boolean(opts.fromRestore);
    updateTrackUI();
    if (!fromRestore) savePlayerState(true);
    try {
      await loadAndPlayUrl(marker, activeExternalTrack, autoPlay, resumeTime, fromRestore);
    } catch (err) {
      BlogAPI.toast(err.message || '该歌曲暂时无法播放', true);
    }
  }

  async function togglePlay() {
    if (!audio) return;
    const curTrack = getActiveTrack();
    if (!curTrack) {
      if (tracks.length) {
        await selectTrack(0, true);
      } else {
        openKgSearchTab();
        BlogAPI.toast('歌单为空，可直接在「酷狗搜歌」搜索播放');
      }
      return;
    }
    if (audio.dataset.pendingKgMarker) {
      const pendingResume = Number(audio.dataset.pendingResumeTime || 0);
      try {
        await loadAndPlayUrl(audio.dataset.pendingKgMarker, curTrack, true, pendingResume, false);
      } catch (err) {
        BlogAPI.toast(err.message || '解析播放源失败', true);
      }
      return;
    }
    if (audio.paused) {
      const previewAudio = document.getElementById('admin-preview-audio');
      if (previewAudio && !previewAudio.paused) previewAudio.pause();
      if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
      audio.play().catch(() => BlogAPI.toast('无法播放当前曲目，请检查音频地址或重试', true));
    } else {
      audio.pause();
    }
  }

  function nextTrack() {
    if (activeExternalTrack && activeExternalQueue.length > 0) {
      let nextIdx = (activeExternalIdx + 1) % activeExternalQueue.length;
      if (playMode === 'shuffle' && activeExternalQueue.length > 1) {
        while (nextIdx === activeExternalIdx) nextIdx = Math.floor(Math.random() * activeExternalQueue.length);
      }
      playKugouTrack(activeExternalQueue[nextIdx], activeExternalQueue, nextIdx);
      return;
    }
    if (!tracks.length) return;
    if (playMode === 'shuffle' && tracks.length > 1) {
      let rnd = currentIndex;
      while (rnd === currentIndex) rnd = Math.floor(Math.random() * tracks.length);
      selectTrack(rnd, true);
    } else {
      selectTrack(currentIndex + 1, true);
    }
  }

  function prevTrack() {
    if (activeExternalTrack && activeExternalQueue.length > 0) {
      const prevIdx = (activeExternalIdx - 1 + activeExternalQueue.length) % activeExternalQueue.length;
      playKugouTrack(activeExternalQueue[prevIdx], activeExternalQueue, prevIdx);
      return;
    }
    if (!tracks.length) return;
    selectTrack(currentIndex - 1, true);
  }

  function drawSpectrumLoop() {
    spectrumRaf = 0;
    const miniCanvas = document.getElementById('mini-spectrum');
    const bigCanvas = document.getElementById('big-spectrum');
    const playing = audio && !audio.paused;
    if (playing) {
      spectrumPhase += 0.14;
    }

    let realValues = null;
    if (playing && webAudioReady && analyser && freqData) {
      analyser.getByteFrequencyData(freqData);
      const sum = freqData.reduce((a, b) => a + b, 0);
      if (sum > 10) realValues = freqData;
    }

    const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#00FF66';

    const paintCanvas = (canvas, barCount, segmented) => {
      if (!canvas) return;
      const ctx = canvas.getContext('2d');
      if (!ctx) return;
      const w = canvas.width;
      const h = canvas.height;
      ctx.clearRect(0, 0, w, h);

      const gap = segmented ? 4 : 3;
      const bw = Math.max(2, (w - gap * (barCount - 1)) / barCount);

      for (let i = 0; i < barCount; i++) {
        let ratio = 0.08;
        if (playing) {
          if (realValues) {
            ratio = Math.max(0.1, realValues[i % realValues.length] / 255);
          } else {
            // 逼真节拍频谱模拟（无真实音频信号或跨域受限时无缝启用）
            const wave =
              Math.sin(spectrumPhase + i * 0.55) * 0.35 +
              Math.cos(spectrumPhase * 1.7 - i * 0.3) * 0.25 +
              0.42;
            ratio = Math.max(0.12, Math.min(0.95, wave));
          }
        } else {
          ratio = 0.14 + (i % 3) * 0.04;
        }

        const bh = Math.max(3, ratio * h);
        const x = i * (bw + gap);
        ctx.fillStyle = accent;

        if (segmented) {
          const segH = 4;
          const segGap = 2;
          const segs = Math.max(1, Math.floor(bh / (segH + segGap)));
          for (let s = 0; s < segs; s++) {
            ctx.globalAlpha = 0.45 + (s / Math.max(1, segs)) * 0.55;
            ctx.fillRect(x, h - (s + 1) * (segH + segGap), bw, segH);
          }
          ctx.globalAlpha = 1;
        } else {
          ctx.fillRect(x, h - bh, bw, bh);
        }
      }
    };

    paintCanvas(miniCanvas, 12, false);
    paintCanvas(bigCanvas, 28, true);
    if (playing && !document.hidden) {
      spectrumRaf = requestAnimationFrame(drawSpectrumLoop);
    }
  }

  function startSpectrumLoop() {
    if (!spectrumRaf) {
      drawSpectrumLoop();
    }
  }

  function bindEvents() {
    if (!audio) return;

    const modal = document.getElementById('music-modal');
    const toggleModal = (open) => {
      if (modal) modal.classList.toggle('open', open);
    };

    const bindClick = (id, fn) => {
      const el = document.getElementById(id);
      if (el) el.addEventListener('click', fn);
    };

    const miniPlayer = document.getElementById('mini-player');
    const collapseBtn = document.getElementById('btn-collapse-player');
    const applyCollapsed = (collapsed) => {
      if (!miniPlayer || !collapseBtn) return;
      miniPlayer.classList.toggle('is-collapsed', collapsed);
      collapseBtn.innerHTML = collapsed ? '&#9652;' : '&#9662;';
      collapseBtn.title = collapsed ? '展开迷你播放器' : '收起迷你播放器';
    };
    if (collapseBtn && miniPlayer) {
      let isCol = false;
      try {
        isCol = localStorage.getItem(COLLAPSED_KEY) === '1';
      } catch (_) {}
      applyCollapsed(isCol);
      collapseBtn.addEventListener('click', () => {
        const next = !miniPlayer.classList.contains('is-collapsed');
        applyCollapsed(next);
        try {
          localStorage.setItem(COLLAPSED_KEY, next ? '1' : '0');
        } catch (_) {}
      });
    }

    bindClick('btn-play', togglePlay);
    bindClick('btn-big-play', togglePlay);
    bindClick('btn-next', nextTrack);
    bindClick('btn-big-next', nextTrack);
    bindClick('btn-prev', prevTrack);
    bindClick('btn-big-prev', prevTrack);
    bindClick('btn-expand-player', () => toggleModal(true));
    bindClick('btn-toggle-music-modal', () => toggleModal(true));
    bindClick('btn-close-music-modal', () => toggleModal(false));
    bindClick('btn-open-kg-search', openKgSearchTab);
    bindClick('btn-fav-current', () => {
      const cur = getActiveTrack();
      if (!cur) {
        BlogAPI.toast('当前没有正在播放的歌曲');
        return;
      }
      toggleFavoriteSong(cur);
    });

    const tabLocal = document.getElementById('tab-local-playlist');
    const tabKg = document.getElementById('tab-kg-search');
    const tabFavs = document.getElementById('tab-kg-favs');
    const localPane = document.getElementById('playlist-scroll');
    const kgPane = document.getElementById('kg-search-pane');
    const favsPane = document.getElementById('kg-favs-pane');

    const switchTab = (which) => {
      if (!tabLocal || !tabKg || !tabFavs || !localPane || !kgPane || !favsPane) return;
      tabLocal.classList.toggle('active', which === 'local');
      tabKg.classList.toggle('active', which === 'search');
      tabFavs.classList.toggle('active', which === 'favs');
      localPane.style.display = which === 'local' ? 'flex' : 'none';
      kgPane.style.display = which === 'search' ? 'flex' : 'none';
      favsPane.style.display = which === 'favs' ? 'flex' : 'none';

      if (which === 'search') {
        refreshKugouStatus();
        const inp = document.getElementById('kg-search-input');
        if (inp) inp.focus();
      } else if (which === 'favs') {
        loadFavsAndKugouPlaylists();
      }
    };

    if (tabLocal) tabLocal.addEventListener('click', () => switchTab('local'));
    if (tabKg) tabKg.addEventListener('click', () => switchTab('search'));
    if (tabFavs) tabFavs.addEventListener('click', () => switchTab('favs'));

    const runKgSearch = async () => {
      const inp = document.getElementById('kg-search-input');
      const resBox = document.getElementById('kg-search-results');
      if (!inp || !resBox) return;
      const q = inp.value.trim();
      if (!q) return;
      resBox.innerHTML = '<div class="mono" style="font-size:12px;color:var(--cyan);padding:14px;text-align:center;">SEARCHING_KUGOU_LITE...</div>';
      try {
        const data = await BlogAPI.request('api/kugou.php?action=search&num=15&q=' + encodeURIComponent(q));
        kgSearchResults = data.items || [];
        renderSearchResultsUI();
      } catch (err) {
        resBox.innerHTML = `<div class="mono" style="font-size:12px;color:var(--danger);padding:12px;">${BlogAPI.escapeHtml(err.message)}</div>`;
      }
    };

    bindClick('btn-kg-search', runKgSearch);
    const kgInp = document.getElementById('kg-search-input');
    if (kgInp) {
      kgInp.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          clearTimeout(kgSearchDebounce);
          runKgSearch();
        }
      });
      // 前端 550ms 防抖防刷保护
      kgInp.addEventListener('input', () => {
        clearTimeout(kgSearchDebounce);
        if (kgInp.value.trim().length >= 2) {
          kgSearchDebounce = setTimeout(runKgSearch, 550);
        }
      });
    }

    if (modal) {
      modal.addEventListener('click', (e) => {
        if (e.target === modal) toggleModal(false);
      });
    }

    const saved = loadPlayerState();
    const modeLabels = { loop: '列表循环', single: '单曲循环', shuffle: '随机播放' };
    if (saved && saved.playMode && modeLabels[saved.playMode]) {
      playMode = saved.playMode;
    }

    const modeBtn = document.getElementById('btn-mode');
    if (modeBtn) {
      modeBtn.title = modeLabels[playMode] || '列表循环';
      modeBtn.addEventListener('click', () => {
        const order = ['loop', 'single', 'shuffle'];
        playMode = order[(order.indexOf(playMode) + 1) % order.length];
        modeBtn.title = modeLabels[playMode];
        savePlayerState(true);
        BlogAPI.toast('播放模式：' + modeLabels[playMode]);
      });
    }

    const vol = document.getElementById('volume-slider');
    if (vol) {
      if (saved && typeof saved.volume === 'number' && !isNaN(saved.volume)) {
        const clamped = Math.max(0, Math.min(1, saved.volume));
        vol.value = String(clamped);
        audio.volume = clamped;
      } else {
        audio.volume = Number(vol.value);
      }
      vol.addEventListener('input', () => {
        audio.volume = Number(vol.value);
        savePlayerState(true);
      });
    }

    const bindSeek = (barId) => {
      const bar = document.getElementById(barId);
      if (!bar) return;
      bar.addEventListener('click', (e) => {
        if (!audio.duration || !isFinite(audio.duration)) return;
        const rect = bar.getBoundingClientRect();
        const ratio = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
        audio.currentTime = ratio * audio.duration;
        savePlayerState(true);
      });
    };
    bindSeek('mini-seek-bar');
    bindSeek('big-seek-bar');

    audio.addEventListener('play', () => {
      updatePlayButtonState();
      startSpectrumLoop();
      savePlayerState(true);
    });
    audio.addEventListener('pause', () => {
      updatePlayButtonState();
      drawSpectrumLoop();
      savePlayerState(true);
    });
    audio.addEventListener('ended', () => {
      if (playMode === 'single') {
        audio.currentTime = 0;
        audio.play().catch(() => {});
      } else {
        nextTrack();
      }
    });

    audio.addEventListener('timeupdate', () => {
      const cur = audio.currentTime || 0;
      const dur = audio.duration && isFinite(audio.duration) ? audio.duration : 0;
      const pct = dur > 0 ? Math.min(100, (cur / dur) * 100) : 0;
      const f1 = document.getElementById('mini-seek-fill');
      const f2 = document.getElementById('big-seek-fill');
      const t1 = document.getElementById('mini-time');
      const t2 = document.getElementById('big-time');
      if (f1) f1.style.width = pct + '%';
      if (f2) f2.style.width = pct + '%';
      const label = `${BlogAPI.formatTime(cur)} / ${BlogAPI.formatTime(dur)}`;
      if (t1) t1.textContent = label;
      if (t2) t2.textContent = label;
      syncLyrics(cur);
      savePlayerState(false);
    });

    window.addEventListener('pagehide', () => savePlayerState(true));
    window.addEventListener('beforeunload', () => savePlayerState(true));
  }

  function renderSearchResultsUI() {
    const resBox = document.getElementById('kg-search-results');
    if (!resBox) return;
    if (!kgSearchResults.length) {
      resBox.innerHTML = '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:14px;text-align:center;">未搜索到相关歌曲，请更换关键词</div>';
      return;
    }
    resBox.innerHTML = kgSearchResults
      .map((s, idx) => {
        const fav = isTrackFavorited(s);
        return `
          <div class="playlist-row" data-kg-idx="${idx}" style="grid-template-columns:24px minmax(0,1fr) auto auto;">
            <span class="mono" style="color:var(--accent);">&#9654;</span>
            <div style="min-width:0;">
              <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600;">
                ${s.is_vip ? '<span class="mono" style="color:var(--warning);font-size:10px;margin-right:4px;">[VIP]</span>' : ''}
                ${BlogAPI.escapeHtml(s.title)}
              </div>
              <div style="font-size:11px;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                ${BlogAPI.escapeHtml(s.artist)}${s.album ? ' · ' + BlogAPI.escapeHtml(s.album) : ''}
              </div>
            </div>
            <span class="mono" style="font-size:11px;opacity:0.75;">${s.duration ? BlogAPI.formatTime(s.duration) : '--:--'}</span>
            <button type="button" class="fav-star-btn ${fav ? 'is-fav' : ''}" data-kg-fav="${idx}" title="${fav ? '取消收藏' : '收藏歌曲'}">${fav ? '&#9829;' : '&#9825;'}</button>
          </div>`;
      })
      .join('');

    resBox.querySelectorAll('[data-kg-idx]').forEach((row) => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('[data-kg-fav]')) return;
        const idx = Number(row.dataset.kgIdx);
        const song = kgSearchResults[idx];
        if (song) playKugouTrack(song, kgSearchResults, idx);
      });
    });

    resBox.querySelectorAll('[data-kg-fav]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const song = kgSearchResults[Number(btn.dataset.kgFav)];
        if (song) toggleFavoriteSong(song);
      });
    });
  }

  async function loadFavsAndKugouPlaylists() {
    const strip = document.getElementById('kg-pl-strip');
    const listBox = document.getElementById('kg-favs-list');
    if (!strip || !listBox) return;

    try {
      const plRes = await BlogAPI.request('api/kugou.php?action=playlists');
      kgPlaylists = plRes.connected ? (plRes.items || []) : [];
    } catch (_) {
      kgPlaylists = [];
    }

    const favCount = loadLocalFavs().length;
    const chips = [
      `<button type="button" class="kg-pl-chip ${kgSelectedPlId === '__local_favs__' ? 'active' : ''}" data-pl-gid="__local_favs__">&#9829; 我的红心收藏 (${favCount})</button>`,
      ...kgPlaylists.map(
        (pl) =>
          `<button type="button" class="kg-pl-chip ${kgSelectedPlId === pl.global_collection_id ? 'active' : ''}" data-pl-gid="${BlogAPI.escapeHtml(
            pl.global_collection_id
          )}">${pl.is_fav ? '&#9829; ' : ''}${BlogAPI.escapeHtml(pl.name)} (${pl.count})</button>`
      ),
    ];
    strip.innerHTML = chips.join('');

    strip.querySelectorAll('.kg-pl-chip').forEach((chip) => {
      chip.addEventListener('click', async () => {
        kgSelectedPlId = chip.dataset.plGid;
        strip.querySelectorAll('.kg-pl-chip').forEach((c) => c.classList.toggle('active', c === chip));
        if (kgSelectedPlId === '__local_favs__') {
          renderFavsPaneUI();
        } else {
          listBox.innerHTML = '<div class="mono" style="font-size:12px;color:var(--cyan);padding:14px;text-align:center;">正在加载酷狗歌单曲目...</div>';
          try {
            const tr = await BlogAPI.request('api/kugou.php?action=playlist_tracks&id=' + encodeURIComponent(kgSelectedPlId));
            kgActivePlaylistTracks = tr.items || [];
            renderFavsPaneUI();
          } catch (err) {
            listBox.innerHTML = `<div class="mono" style="font-size:12px;color:var(--danger);padding:12px;">${BlogAPI.escapeHtml(err.message)}</div>`;
          }
        }
      });
    });

    renderFavsPaneUI();
  }

  function renderFavsPaneUI() {
    const listBox = document.getElementById('kg-favs-list');
    if (!listBox) return;
    const isLocalFav = kgSelectedPlId === '__local_favs__';
    const songs = isLocalFav ? loadLocalFavs() : kgActivePlaylistTracks;

    // 同步更新本地红心数量标签
    const localChip = document.querySelector('#kg-pl-strip [data-pl-gid="__local_favs__"]');
    if (localChip) localChip.innerHTML = `&#9829; 我的红心收藏 (${loadLocalFavs().length})`;

    if (!songs.length) {
      listBox.innerHTML = isLocalFav
        ? '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:16px;text-align:center;">暂无红心收藏，可在「酷狗搜歌」点击 &#9825; 收藏歌曲</div>'
        : '<div class="mono" style="font-size:12px;color:var(--text-muted);padding:16px;text-align:center;">该歌单暂无曲目</div>';
      return;
    }

    listBox.innerHTML = songs
      .map((s, idx) => {
        const fav = isTrackFavorited(s);
        return `
          <div class="playlist-row" data-fav-idx="${idx}" style="grid-template-columns:26px minmax(0,1fr) auto auto;">
            <span class="mono" style="opacity:0.75;">${String(idx + 1).padStart(2, '0')}</span>
            <div style="min-width:0;">
              <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600;">${BlogAPI.escapeHtml(s.title)}</div>
              <div style="font-size:11px;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${BlogAPI.escapeHtml(s.artist)}</div>
            </div>
            <span class="mono" style="font-size:11px;opacity:0.75;">${s.duration ? BlogAPI.formatTime(s.duration) : '--:--'}</span>
            <button type="button" class="fav-star-btn ${fav ? 'is-fav' : ''}" data-fav-toggle="${idx}" title="${fav ? '取消收藏' : '收藏'}">${fav ? '&#9829;' : '&#9825;'}</button>
          </div>`;
      })
      .join('');

    listBox.querySelectorAll('[data-fav-idx]').forEach((row) => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('[data-fav-toggle]')) return;
        const idx = Number(row.dataset.favIdx);
        if (songs[idx]) playKugouTrack(songs[idx], songs, idx);
      });
    });

    listBox.querySelectorAll('[data-fav-toggle]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const s = songs[Number(btn.dataset.favToggle)];
        if (s) toggleFavoriteSong(s);
      });
    });
  }

  function openKgSearchTab() {
    const modal = document.getElementById('music-modal');
    if (modal) modal.classList.add('open');
    const tabKg = document.getElementById('tab-kg-search');
    if (tabKg) tabKg.click();
  }

  async function refreshKugouStatus() {
    const hint = document.getElementById('kg-status-hint');
    if (!hint) return;
    try {
      const st = await BlogAPI.request('api/kugou.php?action=status');
      const g = st.guard || {};
      if (g.circuit_active) {
        hint.innerHTML = `<span style="color:var(--danger);">● 防封号熔断冷却中</span>（剩余约 ${Math.ceil((g.circuit_remain_sec || 60) / 60)} 分钟）`;
      } else if (st.connected) {
        hint.innerHTML = `<span style="color:var(--accent);">● KUGOU_LITE</span> 已绑定 ${BlogAPI.escapeHtml(st.nickname || st.userid_masked)} · 防封号限流/缓存已开启`;
      } else {
        hint.innerHTML = `<span style="color:var(--cyan);">○ 游客安全搜歌模式</span>（完整曲目可在后台 [04] 扫码绑定酷狗概念版）`;
      }
    } catch (_) {
      hint.textContent = '酷狗音乐服务暂不可用';
    }
  }

  async function reloadTracks() {
    try {
      const cur = !activeExternalTrack && tracks[currentIndex] ? tracks[currentIndex] : null;
      const data = await BlogAPI.request('api/music.php');
      tracks = data.items || [];
      if (cur) {
        const nextIdx = tracks.findIndex((t) => Number(t.id) === Number(cur.id) || t.audio_url === cur.audio_url);
        currentIndex = nextIdx >= 0 ? nextIdx : tracks.length ? 0 : -1;
      } else if (!activeExternalTrack && currentIndex < 0 && tracks.length) {
        currentIndex = 0;
      }
      updateTrackUI();
    } catch (_) {}
  }

  async function init() {
    bindEvents();
    drawSpectrumLoop();
    const saved = loadPlayerState();
    try {
      const data = await BlogAPI.request('api/music.php');
      tracks = data.items || [];
      if (saved && saved.externalTrack && saved.externalTrack.hash) {
        await playKugouTrack(saved.externalTrack, [saved.externalTrack], 0, {
          autoPlay: Boolean(saved.isPlaying),
          resumeTime: Number(saved.currentTime || 0),
          fromRestore: true,
        });
      } else if (tracks.length > 0) {
        let idx = 0;
        let matched = false;
        if (saved && (saved.trackId || saved.audioUrl)) {
          const found = tracks.findIndex(
            (t) => (saved.trackId && Number(t.id) === Number(saved.trackId)) || (saved.audioUrl && t.audio_url === saved.audioUrl)
          );
          if (found >= 0) {
            idx = found;
            matched = true;
          }
        }
        await selectTrack(idx, matched && Boolean(saved && saved.isPlaying), {
          resumeTime: matched ? Number(saved.currentTime || 0) : 0,
          fromRestore: true,
        });
      } else {
        updateTrackUI();
      }
    } catch (_) {
      updateTrackUI();
    }
  }

  global.CyberPlayer = {
    init,
    reloadTracks,
    pause: () => {
      if (audio && !audio.paused) audio.pause();
    },
    parseLrc,
    selectTrack,
    playKugouTrack,
    togglePlay,
  };
})(window);
