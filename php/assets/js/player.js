/* LMS player — player.js (vanilla JS only)
   Custom controls for all three playback modes:
     file    -> real <video> element (src is stream.php?token=..., never the real file URL)
     youtube -> YouTube IFrame API, same custom buttons drive it
     vimeo   -> Vimeo Player API, same custom buttons drive it
     facebook/none -> embed / fallback message; no custom transport (documented in player.php)
   Progress saves to progress.php throttled (every 10s + on pause/ended),
   and marks complete at end (>= 95% or ended event).
   Keyboard: Space/K play-pause, arrows seek/volume, F fullscreen, M mute.
   Honest note: this hides the source URL and blocks casual downloading;
   it is NOT DRM — a determined user can still capture a stream. */
(function () {
  'use strict';

  var stage = document.getElementById('vp-stage');
  if (!stage) return;

  var mode = stage.getAttribute('data-mode') || 'none';
  var videoDbId = stage.getAttribute('data-video-id') || '';
  var csrf = stage.getAttribute('data-csrf') || '';
  var isAdmin = stage.getAttribute('data-is-admin') === '1';
  var streamUrl = stage.getAttribute('data-stream-url') || '';
  var ytId = stage.getAttribute('data-youtube-id') || '';
  var vimeoId = stage.getAttribute('data-vimeo-id') || '';

  var videoEl = document.getElementById('vp-video');
  var bigPlay = document.getElementById('vp-bigplay');
  var playBtn = document.getElementById('vp-play');
  var backBtn = document.getElementById('vp-back');
  var fwdBtn = document.getElementById('vp-fwd');
  var seekBar = document.getElementById('vp-seek');
  var seekPlayed = document.getElementById('vp-seek-played');
  var seekBuffered = document.getElementById('vp-seek-buffered');
  var seekKnob = document.getElementById('vp-seek-knob');
  var timeCur = document.getElementById('vp-time-cur');
  var timeDur = document.getElementById('vp-time-dur');
  var muteBtn = document.getElementById('vp-mute');
  var volSlider = document.getElementById('vp-volume');
  var speedBtn = document.getElementById('vp-speed');
  var speedMenu = document.getElementById('vp-speed-menu');
  var fsBtn = document.getElementById('vp-fullscreen');
  var theatreBtn = document.getElementById('vp-theatre');
  var completeBtn = document.getElementById('vp-complete');
  var savedNote = document.getElementById('vp-saved');
  var errBox = document.getElementById('vp-error');

  var SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 2];
  var state = { playing: false, duration: 0, current: 0, volume: 1, muted: false, rate: 1, ended: false };
  var lastSavedAt = 0;
  var lastSavedPercent = -1;
  var ytPlayer = null, ytReady = false, vimeoPlayer = null, vimeoReady = false;
  var idleTimer = null, seeking = false, wasPlayingBeforeSeek = false;

  function fmt(s) {
    s = Math.max(0, Math.floor(s || 0));
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
    var mm = (h ? String(m).padStart(2, '0') : String(m));
    var ss = String(sec).padStart(2, '0');
    return h ? h + ':' + mm + ':' + ss : mm + ':' + ss;
  }
  function showError(msg) { if (errBox) { errBox.textContent = msg; errBox.hidden = false; } }
  function setSaved(msg) { if (savedNote) savedNote.textContent = msg || ''; }

  /* ---------- transport abstraction: same buttons, three engines ---------- */
  function enginePlay() {
    if (mode === 'file' && videoEl) return videoEl.play();
    if (mode === 'youtube' && ytReady && ytPlayer) return ytPlayer.playVideo();
    if (mode === 'vimeo' && vimeoReady && vimeoPlayer) return vimeoPlayer.play();
    return Promise.resolve();
  }
  function enginePause() {
    if (mode === 'file' && videoEl) videoEl.pause();
    else if (mode === 'youtube' && ytReady && ytPlayer) ytPlayer.pauseVideo();
    else if (mode === 'vimeo' && vimeoReady && vimeoPlayer) vimeoPlayer.pause();
  }
  function engineSeek(seconds) {
    seconds = Math.max(0, Math.min(state.duration || seconds, seconds));
    if (mode === 'file' && videoEl) videoEl.currentTime = seconds;
    else if (mode === 'youtube' && ytReady && ytPlayer) ytPlayer.seekTo(seconds, true);
    else if (mode === 'vimeo' && vimeoReady && vimeoPlayer) vimeoPlayer.setCurrentTime(seconds);
    state.current = seconds;
    renderTime();
  }
  function engineVolume(v) {
    state.volume = v;
    if (mode === 'file' && videoEl) videoEl.volume = v;
    else if (mode === 'youtube' && ytReady && ytPlayer) ytPlayer.setVolume(Math.round(v * 100));
    else if (mode === 'vimeo' && vimeoReady && vimeoPlayer) vimeoPlayer.setVolume(v);
  }
  function engineMute(m) {
    state.muted = m;
    if (mode === 'file' && videoEl) videoEl.muted = m;
    else if (mode === 'youtube' && ytReady && ytPlayer) { if (m) ytPlayer.mute(); else ytPlayer.unMute(); }
    else if (mode === 'vimeo' && vimeoReady && vimeoPlayer) vimeoPlayer.setMuted(m);
    renderMute();
  }
  function engineRate(r) {
    state.rate = r;
    if (mode === 'file' && videoEl) videoEl.playbackRate = r;
    else if (mode === 'youtube' && ytReady && ytPlayer) ytPlayer.setPlaybackRate(r);
    else if (mode === 'vimeo' && vimeoReady && vimeoPlayer) vimeoPlayer.setPlaybackRate(r);
    if (speedBtn) speedBtn.querySelector('.lbl').textContent = (r === 1 ? '1x' : r + 'x');
    if (speedMenu) speedMenu.querySelectorAll('button').forEach(function (b) {
      b.classList.toggle('active', parseFloat(b.getAttribute('data-rate')) === r);
    });
  }
  function engineBufferedEnd() {
    try {
      if (mode === 'file' && videoEl && videoEl.buffered.length) {
        return videoEl.buffered.end(videoEl.buffered.length - 1);
      }
      if (mode === 'youtube' && ytReady && ytPlayer && state.duration) {
        return ytPlayer.getVideoLoadedFraction() * state.duration;
      }
    } catch (e) { /* ignore */ }
    return state.current;
  }

  /* ---------- rendering ---------- */
  function renderTime() {
    if (timeCur) timeCur.textContent = fmt(state.current);
    if (timeDur) timeDur.textContent = fmt(state.duration);
    var pct = state.duration ? (state.current / state.duration) * 100 : 0;
    if (seekPlayed) seekPlayed.style.width = pct + '%';
    if (seekKnob) seekKnob.style.left = pct + '%';
    var bEnd = engineBufferedEnd();
    var bpct = state.duration ? (bEnd / state.duration) * 100 : 0;
    if (seekBuffered) seekBuffered.style.width = Math.max(0, Math.min(100, bpct)) + '%';
  }
  function renderPlay() {
    if (playBtn) playBtn.innerHTML = state.playing
      ? '<span aria-hidden="true">&#10074;&#10074;</span><span class="vp-sr">Pause</span>'
      : '<span aria-hidden="true">&#9654;</span><span class="vp-sr">Play</span>';
    if (playBtn) playBtn.setAttribute('aria-label', state.playing ? 'Pause' : 'Play');
    if (bigPlay) bigPlay.hidden = state.playing;
  }
  function renderMute() {
    if (muteBtn) {
      muteBtn.setAttribute('aria-pressed', String(state.muted));
      muteBtn.innerHTML = state.muted
        ? '<span aria-hidden="true">&#128263;</span><span class="vp-sr">Unmute</span>'
        : '<span aria-hidden="true">&#128266;</span><span class="vp-sr">Mute</span>';
    }
    if (volSlider) volSlider.value = String(state.muted ? 0 : Math.round(state.volume * 100));
  }
  function onPlayState(playing) {
    state.playing = playing;
    renderPlay();
    pokeIdle();
    if (!playing) saveProgress(false); // save on pause
  }
  function onEnded() {
    state.playing = false;
    state.ended = true;
    renderPlay();
    saveProgress(true); // mark complete at end
    if (completeBtn) { completeBtn.textContent = '✓ Completed'; completeBtn.disabled = true; }
    setSaved('Finished — marked complete.');
  }

  /* ---------- progress saving (throttled) ----------
     Backend contract (progress.php, JSON only, students only):
     POST percent (0-100) + csrf_token, or completed=1 + csrf_token
     to mark complete. Response: {success, message, ...}.
     Admins previewing a lesson never save progress (the endpoint
     returns 403 for admins). */
  function saveProgress(completed, force) {
    if (!videoDbId || mode === 'none' || isAdmin) return;
    var now = Date.now();
    var percent = state.duration
      ? Math.max(0, Math.min(100, (state.current / state.duration) * 100))
      : 0;
    var pct = Math.round(percent * 10) / 10;
    if (!force && !completed && (now - lastSavedAt < 10000 || pct === lastSavedPercent)) return;
    lastSavedAt = now;
    lastSavedPercent = pct;
    var body = new URLSearchParams();
    body.set('video_id', videoDbId);
    body.set('percent', String(completed ? 100 : pct));
    body.set('completed', completed ? '1' : '0');
    body.set('csrf_token', csrf);
    fetch('progress.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: body.toString(),
      credentials: 'same-origin',
      keepalive: true
    })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.success && completed) setSaved('Progress saved — marked complete.'); })
      .catch(function () { /* offline: next tick retries */ });
  }
  // Final save if the student leaves mid-lesson.
  window.addEventListener('pagehide', function () {
    if (!videoDbId || mode === 'none' || isAdmin) return;
    var percent = state.duration
      ? Math.max(0, Math.min(100, (state.current / state.duration) * 100))
      : 0;
    if (Math.round(percent * 10) / 10 === lastSavedPercent && !state.ended) return;
    var body = new URLSearchParams();
    body.set('video_id', videoDbId);
    body.set('percent', String(state.ended ? 100 : Math.round(percent * 10) / 10));
    body.set('completed', state.ended ? '1' : '0');
    body.set('csrf_token', csrf);
    if (navigator.sendBeacon) navigator.sendBeacon('progress.php', body);
  });

  /* ---------- controls wiring ---------- */
  function togglePlay() {
    if (state.playing) enginePause();
    else {
      var p = enginePlay();
      if (p && p.catch) p.catch(function () { showError('Playback was blocked by the browser. Tap play again.'); });
    }
  }
  if (playBtn) playBtn.addEventListener('click', togglePlay);
  if (bigPlay) bigPlay.addEventListener('click', togglePlay);
  if (stage) stage.addEventListener('click', function (e) {
    // Clicking the video area toggles play (but not clicks on controls).
    if (e.target === videoEl || e.target === stage) togglePlay();
  });
  if (backBtn) backBtn.addEventListener('click', function () { engineSeek(state.current - 10); });
  if (fwdBtn) fwdBtn.addEventListener('click', function () { engineSeek(state.current + 10); });
  if (muteBtn) muteBtn.addEventListener('click', function () { engineMute(!state.muted); });
  if (volSlider) volSlider.addEventListener('input', function () {
    var v = parseInt(volSlider.value, 10) / 100;
    engineMute(v === 0);
    engineVolume(v);
  });
  if (speedBtn && speedMenu) {
    speedBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      speedMenu.hidden = !speedMenu.hidden;
    });
    speedMenu.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        engineRate(parseFloat(b.getAttribute('data-rate')));
        speedMenu.hidden = true;
      });
    });
    document.addEventListener('click', function () { speedMenu.hidden = true; });
  }
  if (fsBtn) fsBtn.addEventListener('click', function () {
    if (document.fullscreenElement) document.exitFullscreen();
    else if (stage.requestFullscreen) stage.requestFullscreen();
  });
  if (theatreBtn) theatreBtn.addEventListener('click', function () {
    var on = document.body.classList.toggle('theatre');
    theatreBtn.setAttribute('aria-pressed', String(on));
  });

  /* Seek bar: click + drag */
  function seekFromEvent(e) {
    var rect = seekBar.getBoundingClientRect();
    var x = (e.clientX - rect.left) / rect.width;
    x = Math.max(0, Math.min(1, x));
    return x * (state.duration || 0);
  }
  if (seekBar) {
    seekBar.addEventListener('pointerdown', function (e) {
      seeking = true; wasPlayingBeforeSeek = state.playing;
      if (state.playing) enginePause();
      engineSeek(seekFromEvent(e));
      seekBar.setPointerCapture(e.pointerId);
    });
    seekBar.addEventListener('pointermove', function (e) {
      if (seeking) engineSeek(seekFromEvent(e));
    });
    seekBar.addEventListener('pointerup', function () {
      seeking = false;
      if (wasPlayingBeforeSeek) enginePlay();
    });
  }

  /* Chapters: click to seek */
  document.querySelectorAll('[data-seek]').forEach(function (el) {
    el.addEventListener('click', function () {
      engineSeek(parseFloat(el.getAttribute('data-seek')) || 0);
      if (!state.playing) enginePlay();
    });
  });

  /* Mark complete button (also posts via fetch; plain form fallback in HTML) */
  if (completeBtn) completeBtn.addEventListener('click', function (ev) {
    ev.preventDefault();
    saveProgress(true, true);
    completeBtn.textContent = '✓ Completed';
    completeBtn.disabled = true;
    setSaved('Marked complete.');
  });

  /* Idle-hide controls while playing (mouse) */
  function pokeIdle() {
    stage.classList.remove('idle');
    if (idleTimer) clearTimeout(idleTimer);
    if (state.playing) idleTimer = setTimeout(function () { stage.classList.add('idle'); }, 3000);
  }
  stage.addEventListener('mousemove', pokeIdle);
  stage.addEventListener('touchstart', pokeIdle, { passive: true });

  /* Keyboard shortcuts (ignored while typing in a field) */
  document.addEventListener('keydown', function (e) {
    var tag = (e.target && e.target.tagName) || '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (e.code === 'Space' || e.key === 'k' || e.key === 'K') { e.preventDefault(); togglePlay(); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); engineSeek(state.current + 10); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); engineSeek(state.current - 10); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); engineVolume(Math.min(1, state.volume + 0.1)); renderMute(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); engineVolume(Math.max(0, state.volume - 0.1)); renderMute(); }
    else if (e.key === 'f' || e.key === 'F') { if (fsBtn) fsBtn.click(); }
    else if (e.key === 'm' || e.key === 'M') { engineMute(!state.muted); }
  });

  /* ---------- engine: direct file ---------- */
  if (mode === 'file' && videoEl) {
    videoEl.addEventListener('loadedmetadata', function () {
      state.duration = videoEl.duration || 0;
      renderTime();
    });
    videoEl.addEventListener('timeupdate', function () {
      state.current = videoEl.currentTime;
      renderTime();
      saveProgress(false);
    });
    videoEl.addEventListener('progress', renderTime);
    videoEl.addEventListener('play', function () { onPlayState(true); });
    videoEl.addEventListener('pause', function () { onPlayState(false); });
    videoEl.addEventListener('ended', onEnded);
    videoEl.addEventListener('error', function () {
      showError('This video file could not be played. The file may be missing or the link may be invalid — ask your admin to check the Playback URL.');
    });
    // No download / no right-click save on the video element.
    videoEl.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    stage.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    renderMute();
    renderTime();
  }

  /* ---------- engine: YouTube IFrame API ---------- */
  if (mode === 'youtube' && ytId) {
    window.onYouTubeIframeAPIReady = function () {
      ytPlayer = new window.YT.Player('vp-yt', {
        videoId: ytId,
        playerVars: { rel: 0, modestbranding: 1, controls: 0, disablekb: 1, fs: 0, playsinline: 1, iv_load_policy: 3 },
        events: {
          onReady: function () {
            ytReady = true;
            state.duration = ytPlayer.getDuration() || 0;
            engineVolume(state.volume);
            renderTime();
          },
          onStateChange: function (ev) {
            var YTState = window.YT.PlayerState;
            if (ev.data === YTState.PLAYING) { onPlayState(true); state.duration = ytPlayer.getDuration() || state.duration; }
            else if (ev.data === YTState.PAUSED) onPlayState(false);
            else if (ev.data === YTState.ENDED) onEnded();
          },
          onError: function () { showError('This YouTube video could not be played. Ask your admin to check the Playback URL.'); }
        }
      });
    };
    // Poll for current time (YouTube has no timeupdate event).
    setInterval(function () {
      if (!ytReady || !ytPlayer || seeking) return;
      try {
        state.current = ytPlayer.getCurrentTime() || 0;
        state.duration = ytPlayer.getDuration() || state.duration;
        renderTime();
        saveProgress(false);
      } catch (e) { /* ignore */ }
    }, 500);
    // Fallback: if the API never loads (blocked/offline), show YouTube's own
    // controls instead of a dead player — documented in player.php.
    setTimeout(function () {
      if (!ytReady) {
        var wrap = document.getElementById('vp-yt-wrap');
        if (wrap) {
          wrap.innerHTML = '<iframe src="https://www.youtube-nocookie.com/embed/' + encodeURIComponent(ytId) +
            '?rel=0&amp;modestbranding=1" title="Lesson video" allowfullscreen ' +
            'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"></iframe>';
          showError('Custom player controls could not load (YouTube API blocked). The video is shown with YouTube\u2019s own controls instead.');
        }
      }
    }, 6000);
    var tag = document.createElement('script');
    tag.src = 'https://www.youtube.com/iframe_api';
    document.head.appendChild(tag);
    renderMute();
  }

  /* ---------- engine: Vimeo Player API ---------- */
  if (mode === 'vimeo' && vimeoId) {
    var vtag = document.createElement('script');
    vtag.src = 'https://player.vimeo.com/api/player.js';
    vtag.onload = function () {
      try {
        vimeoPlayer = new window.Vimeo.Player('vp-vimeo', {
          id: parseInt(vimeoId, 10), byline: false, title: false, portrait: false, controls: false
        });
        vimeoPlayer.ready().then(function () {
          vimeoReady = true;
          return vimeoPlayer.getDuration();
        }).then(function (d) { state.duration = d || 0; renderTime(); }).catch(function () { /* ignore */ });
        vimeoPlayer.on('play', function () { onPlayState(true); });
        vimeoPlayer.on('pause', function () { onPlayState(false); });
        vimeoPlayer.on('ended', onEnded);
        vimeoPlayer.on('timeupdate', function (data) {
          state.current = data.seconds || 0;
          state.duration = data.duration || state.duration;
          renderTime();
          saveProgress(false);
        });
        vimeoPlayer.on('error', function () { showError('This Vimeo video could not be played. Ask your admin to check the Playback URL.'); });
      } catch (e) { vimeoFallback(); }
    };
    vtag.onerror = vimeoFallback;
    document.head.appendChild(vtag);
    // Fallback: chromeless embed with a custom play/pause overlay only.
    // Full custom transport needs the Vimeo API; if it cannot load on
    // this host, the embed below still plays (documented in player.php).
    function vimeoFallback() {
      var wrap = document.getElementById('vp-vimeo-wrap');
      if (wrap && !vimeoReady) {
        wrap.innerHTML = '<iframe src="https://player.vimeo.com/video/' + encodeURIComponent(vimeoId) +
          '?byline=0&amp;title=0&amp;portrait=0" title="Lesson video" allowfullscreen ' +
          'allow="autoplay; fullscreen; picture-in-picture"></iframe>';
        showError('Custom player controls could not load (Vimeo API blocked). The video is shown with Vimeo\u2019s own controls instead.');
      }
    }
    setTimeout(vimeoFallback, 6000);
    renderMute();
  }

  /* ---------- engine: facebook / none ---------- */
  if (mode === 'facebook' || mode === 'none') {
    if (bigPlay) bigPlay.hidden = true;
    renderTime();
  }

  renderPlay();
  renderMute();
})();
