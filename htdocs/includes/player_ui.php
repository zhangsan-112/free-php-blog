  <!-- 底部悬浮迷你音频条（前后台共享，跨页自动续播不断档） -->
  <div class="hud-card mini-player" id="mini-player">
    <div class="mini-track" id="btn-expand-player" title="点击展开双栏歌词与歌单控制台">
      <div class="mini-cover" id="mini-cover">&#9835;</div>
      <div style="min-width:0;">
        <div class="mini-title" id="mini-title">暂无曲目</div>
        <div class="mini-artist" id="mini-artist">点击右侧放大镜可搜索酷狗概念版曲库</div>
      </div>
    </div>

    <div class="player-controls">
      <button class="hud-icon-btn" id="btn-prev" title="上一首" aria-label="上一首">&#9198;</button>
      <button class="play-main-btn" id="btn-play" title="播放/暂停" aria-label="播放暂停">&#9654;</button>
      <button class="hud-icon-btn" id="btn-next" title="下一首" aria-label="下一首">&#9197;</button>
    </div>

    <div class="mini-progress-wrap">
      <div class="seek-bar" id="mini-seek-bar">
        <div class="seek-fill" id="mini-seek-fill"></div>
      </div>
      <span class="time-label" id="mini-time">00:00 / 00:00</span>
    </div>

    <canvas class="mini-spectrum" id="mini-spectrum" width="84" height="30"></canvas>

    <div class="mini-actions" style="display:flex;align-items:center;gap:6px;">
      <button class="hud-icon-btn" id="btn-fav-current" title="收藏当前歌曲" aria-label="收藏">&#9825;</button>
      <button class="hud-icon-btn" id="btn-open-kg-search" title="酷狗概念版搜歌" aria-label="搜歌">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
      </button>
      <button class="hud-icon-btn" id="btn-toggle-music-modal" title="展开歌词控制台" aria-label="展开音乐控制台">&#8599;</button>
      <button class="hud-icon-btn" id="btn-collapse-player" title="收起/展开迷你播放器" aria-label="收起播放器">&#9662;</button>
    </div>
  </div>

  <!-- 展开的双栏音乐控制台（MUSIC_PLAYER + LOCAL_PLAYLIST + KUGOU_SEARCH + SYNC_LYRICS） -->
  <div class="music-modal" id="music-modal" role="dialog" aria-modal="true" aria-label="音乐控制台">
    <div class="hud-card music-console">
      <div class="music-col-left">
        <div style="display:flex;align-items:center;justify-content:space-between;">
          <span class="mono" style="font-size:13px;color:var(--accent);font-weight:700;">MUSIC_PLAYER // 正在播放</span>
          <button class="btn btn-icon" id="btn-close-music-modal" aria-label="关闭">&times;</button>
        </div>

        <div class="music-now-card">
          <div class="music-big-cover" id="big-cover">&#9835;</div>
          <div style="flex:1;min-width:0;">
            <div style="font-size:18px;font-weight:800;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" id="big-title">暂无曲目</div>
            <div style="font-size:13px;color:var(--text-secondary);margin-bottom:12px;" id="big-artist">支持酷狗概念版搜歌、本地上传或外部直链</div>
            <div class="mini-progress-wrap" style="margin-bottom:12px;">
              <div class="seek-bar" id="big-seek-bar"><div class="seek-fill" id="big-seek-fill"></div></div>
              <span class="time-label" id="big-time">00:00 / 00:00</span>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
              <div class="player-controls">
                <button class="hud-icon-btn" id="btn-mode" title="切换播放模式">&#128257;</button>
                <button class="hud-icon-btn" id="btn-big-prev" title="上一首">&#9198;</button>
                <button class="play-main-btn" id="btn-big-play" title="播放/暂停">&#9654;</button>
                <button class="hud-icon-btn" id="btn-big-next" title="下一首">&#9197;</button>
              </div>
              <input type="range" id="volume-slider" min="0" max="1" step="0.02" value="0.8" style="width:82px;accent-color:var(--accent);" title="音量">
            </div>
          </div>
        </div>

        <div class="music-tab-bar">
          <button type="button" class="music-tab-btn active" id="tab-local-playlist">站内歌单 (0)</button>
          <button type="button" class="music-tab-btn" id="tab-kg-search">酷狗搜歌</button>
          <button type="button" class="music-tab-btn" id="tab-kg-favs">歌单 &amp; 收藏</button>
        </div>

        <div class="playlist-scroll" id="playlist-scroll"></div>

        <div class="kg-search-pane" id="kg-search-pane" style="display:none;">
          <div style="display:flex;gap:8px;margin-bottom:8px;">
            <input type="search" id="kg-search-input" class="input-field mono" style="padding:7px 10px;font-size:12.5px;" placeholder="搜索酷狗概念版歌名 / 歌手...">
            <button type="button" class="btn btn-primary" id="btn-kg-search" style="padding:6px 12px;font-size:12px;">搜索</button>
          </div>
          <div class="mono" id="kg-status-hint" style="font-size:11px;color:var(--text-muted);margin-bottom:8px;">正在检测酷狗概念版连接与防封号状态...</div>
          <div class="playlist-scroll" id="kg-search-results" style="max-height:200px;">
            <div class="mono" style="font-size:12px;color:var(--text-muted);padding:14px;text-align:center;">输入歌名或歌手即可搜索酷狗曲库，点播并点击 ♡ 收藏</div>
          </div>
        </div>

        <div class="kg-search-pane" id="kg-favs-pane" style="display:none;">
          <div class="kg-pl-strip" id="kg-pl-strip"></div>
          <div class="playlist-scroll" id="kg-favs-list" style="max-height:210px;">
            <div class="mono" style="font-size:12px;color:var(--text-muted);padding:14px;text-align:center;">暂无收藏曲目，可在「酷狗搜歌」点击 ♡ 收藏</div>
          </div>
        </div>
      </div>

      <div class="music-col-right">
        <div class="mono" style="font-size:13px;color:var(--cyan);font-weight:700;">SYNC_LYRICS // 实时滚动歌词</div>
        <div class="lyrics-viewport" id="lyrics-viewport">
          <div class="lyric-line active">暂无同步歌词，可在后台为曲目上传 .lrc 文件</div>
        </div>
        <canvas class="big-spectrum" id="big-spectrum" width="420" height="76"></canvas>
      </div>
    </div>
  </div>

  <audio id="global-audio" preload="metadata"></audio>
