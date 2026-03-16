/* Stemple player runtime — generated from assets/src/*.js by bin/build-js.js. Do not edit directly; edit the sources and run `npm run build`. */
(function(){
  const READY_TIMEOUT_MS = 3000;
  const TOGGLE_FADE_MS   = 23;

  // Prebuffer gate — universal: any time playback starts from a position, the
  // browser's HAVE_ENOUGH_DATA (readyState=4) signal must hold on every media
  // element + a small defensive buffer floor on the slowest stream. Applies to
  // first play, resume from any pause, and any seek.
  //
  // v0.8.5: replaced the previous 5-second time-based threshold (over-conservative,
  // arbitrary) with browser-native readyState. Field-tested floor on 5 Mbps:
  // ~500 KB accumulated buffer is enough for sync — translates to <1s on
  // any individual stream, hence the 0.5s default safety margin.
  const PREBUFFER_SECONDS_DEFAULT = 1.0;     // small defensive floor; readyState is primary
  const PREBUFFER_SYNC_TOLERANCE  = 0.030;   // 30ms stem-vs-video alignment
  const PREBUFFER_POLL_MS         = 100;
  // Escalating UI milestones (v0.8.5) — replaces the v0.8.3-0.8.4 "Play anyway"
  // override. Sync is the contract; bypass is not offered.
  const PREBUFFER_STATUS_LOADING_AT = 15000;  // 15s → informational notice
  const PREBUFFER_STATUS_WARNING_AT = 30000;  // 30s → warning + countdown
  const PREBUFFER_HALT_TIMEOUT      = 60000;  // 60s → halt overlay with retry

  // ------------------------------
  // Batched logger (debounced)
  // ------------------------------
  const Log = (function(){
    const BATCH_MS = 400;
    const MAX_BATCH = 20;
    const MAX_META_LEN = 5000;
    let queue = [];
    let timer = null;
    let inited = false;

    function canLog(){
      return !!(window.StempleCfg && StempleCfg.loggingEnabled && StempleCfg.ajax && StempleCfg.nonce);
    }

    function schedule(){
      if (timer) return;
      timer = setTimeout(flush, BATCH_MS);
    }

    function enqueue(playerId, event, meta){
      if (!canLog()) return;
      queue.push({ ts: Date.now(), player: playerId, event, meta: meta||{} });
      if (queue.length >= MAX_BATCH) flush(); else schedule();
    }

    function _payload(){
      if (!canLog() || !StempleCfg.ajax || !StempleCfg.nonce) return null;
      const body = new URLSearchParams();
      body.set('action', 'stemple_log');
      body.set('nonce', StempleCfg.nonce);
      const first = queue[0];
      body.set('player', first ? String(first.player) : 'unknown');
      body.set('event', 'batch');
      let metaStr = JSON.stringify(queue);
      if (metaStr.length > MAX_META_LEN) {
        metaStr = metaStr.slice(0, MAX_META_LEN);
      }
      body.set('meta', metaStr);
      return body;
    }

    function toBeaconBlob(body){
      const str = body instanceof URLSearchParams ? body.toString() : String(body||'');
      return new Blob([str], { type: 'application/x-www-form-urlencoded;charset=UTF-8' });
    }

    async function postWithRetry(url, bodyStr, attempts = 2){
      for (let i = 0; i <= attempts; i++){
        try {
          const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: bodyStr
          });
          if (res.ok) return true;
        } catch(e) {}
        const backoff = 150 * Math.pow(2, i);
        await new Promise(r=> setTimeout(r, backoff));
      }
      return false;
    }

    async function flush(){
      if (!canLog() || queue.length === 0) { clearTimeout(timer); timer = null; return; }
      const body = _payload();
      if (!body) { queue = []; return; }
      const url = StempleCfg.ajax;
      const toSend = queue;
      queue = [];
      clearTimeout(timer); timer = null;

      let delivered = false;
      try {
        if (document.visibilityState === 'hidden' && navigator.sendBeacon){
          const ok = navigator.sendBeacon(url, toBeaconBlob(body));
          if (ok) delivered = true;
        }
        if (!delivered){
          const ok = await postWithRetry(url, body.toString());
          delivered = ok;
        }
      } catch(e) {}

      if (!delivered){
        queue = toSend.concat(queue).slice(-MAX_BATCH);
      }
    }

    function flushNow(){ flush(); }

    function initOnce(){
      if (inited) return; inited = true;
      const onHide = ()=> flushNow();
      document.addEventListener('visibilitychange', onHide, { once:false });
      window.addEventListener('pagehide', onHide, { once:false });
      window.addEventListener('beforeunload', onHide, { once:false });
    }

    initOnce();
    return Object.freeze({ log: enqueue, flush: flushNow });
  })();

  // ------------------------------
  // Helpers
  // ------------------------------
  function byClass(el, cls){ return Array.from(el.getElementsByClassName(cls)); }

  // Per-player flag: was keyboard focus inside this player's controls at the
  // moment we disabled them? Disabling the focused element (e.g. the scrub
  // input mid-drag while a seek routes through the prebuffer gate) makes the
  // browser drop focus to <body> — outside root — so the root keydown
  // listener goes deaf and shortcuts die until the user re-clicks. We restore
  // focus on re-enable, but ONLY when it had been inside the player: that way
  // the initial ready-gate on page load never steals focus to the player.
  const _stFocusWasInRoot = new WeakMap();
  const _stControls = new WeakMap();

  // Return keyboard focus to the player root when it has fallen to <body> or
  // outside the player — e.g. after a focused control was hidden (help modal
  // close, debug panel close) or disabled (scrub seek through the gate). The
  // root carries tabindex=0, so it can hold focus and keep the root keydown
  // listener (the keyboard shortcuts) live. Guarded: never yanks focus the
  // user deliberately moved to another element inside the player or elsewhere.
  function reclaimFocus(root){
    const ae = document.activeElement;
    if (!ae || ae === document.body || !root.contains(ae)){
      try { root.focus({ preventScroll: true }); } catch(e){ root.focus(); }
    }
  }

  function disableControls(root, disabled){
    if (disabled){
      const ae = document.activeElement;
      _stFocusWasInRoot.set(root, !!ae && ae !== root && root.contains(ae));
    }
    root.classList.toggle('st-disabled', !!disabled);
    // Cache the control list per player. The set is fixed at render time (all
    // buttons/inputs come from the shortcode HTML), so a static NodeList
    // captured once stays correct — and we skip re-walking the DOM on every
    // gate/seek/online-recovery cycle, which can fire several times per seek.
    // The only dynamically-created control, the halt-overlay Retry button, is
    // excluded below regardless of whether it's in the cached list.
    let controls = _stControls.get(root);
    if (!controls){
      controls = root.querySelectorAll('button, input, select, textarea');
      _stControls.set(root, controls);
    }
    controls.forEach(el=>{
      // The halt overlay's Retry button is created on demand and managed by haltPlayer;
      // it should remain clickable when the rest of the player is disabled.
      if (el.classList.contains('st-halt-retry')) return;
      el.disabled = !!disabled;
      if (disabled) el.setAttribute('aria-disabled','true'); else el.removeAttribute('aria-disabled');
    });
    // On re-enable, restore focus only if it had been inside the player when
    // we disabled (the WeakMap flag) — so the page-load ready-gate never
    // steals focus. reclaimFocus then no-ops unless focus actually fell off.
    if (!disabled && _stFocusWasInRoot.get(root)){
      _stFocusWasInRoot.set(root, false);
      reclaimFocus(root);
    }
  }

  function createOverlay(root){
    const overlay = document.createElement('div');
    overlay.className = 'st-overlay';
    overlay.innerHTML = '<div class="st-spinner" aria-live="polite">Preparing\u2026</div>';
    root.appendChild(overlay);
    return overlay;
  }

  function waitCanPlay(media){
    return new Promise(res=>{
      if ((media.readyState||0) >= 3) return res();
      const oncp = ()=>{ media.removeEventListener('canplaythrough', oncp); res(); };
      media.addEventListener('canplaythrough', oncp, {once:true});
      media.addEventListener('canplay', oncp, {once:true});
    });
  }

  // ------------------------------
  // Prebuffer helpers (v0.8.3)
  // ------------------------------
  function bufferedAheadOf(media, t){
    try{
      const tr = media.buffered;
      if (!tr || tr.length === 0) return 0;
      for (let i = 0; i < tr.length; i++){
        if (tr.start(i) <= t + 0.01 && t <= tr.end(i)){
          return Math.max(0, tr.end(i) - t);
        }
      }
    }catch(e){}
    return 0;
  }

  function alignStems(video, audios){
    const t = video.currentTime || 0;
    audios.forEach(a => { try { a.currentTime = t; } catch(e){} });
  }

  function checkSyncAligned(video, audios, tolerance){
    const t = video.currentTime || 0;
    return audios.every(a => Math.abs((a.currentTime||0) - t) <= tolerance);
  }

  /**
   * Pre-roll buffer + sync gate. Resolves when:
   *   (a) every media element reports readyState >= HAVE_ENOUGH_DATA (4), AND
   *   (b) the slowest stream has ≥ opts.seconds of defensive buffer floor, AND
   *   (c) stems are hard-aligned to video within PREBUFFER_SYNC_TOLERANCE.
   *
   * Hard halt at 60s: caller's onTimeout shows the halt overlay (no bypass).
   * Drives the play-button fill ring via --st-prebuffer-progress.
   */
  function prebufferGate(video, audios, root, opts){
    opts = opts || {};
    const seconds = (opts.seconds >= 0) ? opts.seconds : PREBUFFER_SECONDS_DEFAULT;
    const log = (typeof opts.log === 'function') ? opts.log : function(){};
    const onTimeout = (typeof opts.onTimeout === 'function') ? opts.onTimeout : null;
    const abortSignal = opts.signal || null;

    return new Promise(resolve=>{
      const started = performance.now();
      let resolved = false;
      let aligned = false;
      let timedOut = false;
      let pollHandle = null;
      let t15Handle = null, t30Handle = null, haltHandle = null, countdownHandle = null;

      const statusEl = root.querySelector('.st-prebuffer-status-text');
      function setStatusText(msg){ if (statusEl) statusEl.textContent = msg; }

      function finish(){
        if (resolved) return;
        resolved = true;
        if (pollHandle){ clearInterval(pollHandle); pollHandle = null; }
        if (t15Handle){ clearTimeout(t15Handle); t15Handle = null; }
        if (t30Handle){ clearTimeout(t30Handle); t30Handle = null; }
        if (haltHandle){ clearTimeout(haltHandle); haltHandle = null; }
        if (countdownHandle){ clearInterval(countdownHandle); countdownHandle = null; }
        root.classList.remove('st-prebuffering', 'st-status-loading', 'st-status-warning');
        root.style.removeProperty('--st-prebuffer-progress');
        setStatusText('');
        resolve({ timedOut });
      }

      // External abort (e.g. haltPlayer triggered by a media error event while
      // this gate was still polling). Stops the gate cleanly.
      if (abortSignal) {
        if (abortSignal.aborted) { timedOut = true; finish(); return; }
        abortSignal.addEventListener('abort', () => {
          if (!resolved) { timedOut = true; finish(); }
        }, { once: true });
      }

      log('prebuffer_start', { seconds });
      root.classList.add('st-prebuffering');
      root.style.setProperty('--st-prebuffer-progress', '0');

      // ── Escalating UI: three stages of feedback before the 60s halt.
      // Sync is the contract — no bypass is offered. Users see progress; if
      // it's truly stuck after 60s, halt overlay surfaces with [Retry].
      // 0-15s: silent ring fill (already shown).
      t15Handle = setTimeout(() => {
        if (resolved) return;
        root.classList.add('st-status-loading');
        setStatusText('Loading — slower than expected');
      }, PREBUFFER_STATUS_LOADING_AT);

      // 15-30s informational; 30-60s warning + countdown
      t30Handle = setTimeout(() => {
        if (resolved) return;
        root.classList.remove('st-status-loading');
        root.classList.add('st-status-warning');
        const updateCountdown = () => {
          if (resolved) return;
          const remaining = Math.max(0, Math.ceil((PREBUFFER_HALT_TIMEOUT - (performance.now() - started)) / 1000));
          setStatusText('Connection issue — ' + remaining + 's before timeout');
        };
        updateCountdown();
        countdownHandle = setInterval(updateCountdown, 1000);
      }, PREBUFFER_STATUS_WARNING_AT);

      // Hard halt at 60s — caller's onTimeout shows halt overlay
      haltHandle = setTimeout(() => {
        if (resolved) return;
        timedOut = true;
        log('prebuffer_timeout', {
          elapsed_ms: Math.round(performance.now() - started),
          seconds,
        });
        if (onTimeout) {
          onTimeout({
            title: 'Connection too slow',
            detail: 'Could not start playback within 60 seconds. ' +
                    'This player needs roughly 5 Mbps of stable bandwidth ' +
                    'to stream video + ' + audios.length + ' audio track' +
                    (audios.length === 1 ? '' : 's') + ' in sync. ' +
                    'Try a faster connection or contact support.',
          });
        }
        finish();
      }, PREBUFFER_HALT_TIMEOUT);

      // Kick preload — explicitly set 'auto' on JS side too (HTML attribute is the
      // primary mechanism via the shortcode template). Belt-and-suspenders.
      try{ video.preload = 'auto'; }catch(e){}
      audios.forEach(a=>{ try{ a.preload = 'auto'; }catch(e){} });

      const tick = ()=>{
        if (resolved) return;
        const t = video.currentTime || 0;

        // Primary signal: HTMLMediaElement.readyState >= HAVE_ENOUGH_DATA (4) on
        // every element. This is the browser's own "I can sustain playback"
        // assessment — same value that fires `canplaythrough`. Replaces the prior
        // arbitrary "5 seconds buffered" gate (over-conservative; field-tested
        // floor is closer to 0.5s).
        const totalMedia = 1 + audios.length;
        let countEnough = ((video.readyState||0) >= 4) ? 1 : 0;
        audios.forEach(a => { if ((a.readyState||0) >= 4) countEnough++; });
        const allEnough = countEnough === totalMedia;

        // Defensive minimum-buffer floor on the slowest stream. `seconds` is the
        // configurable per-player floor (default 0.5s, min 0.5, can be 0 to disable).
        // Empirical observation on 5 Mbps connections: ~500 KB total accumulated
        // is enough for sync to hold, which translates to <1s of audio buffer.
        const videoBuf = bufferedAheadOf(video, t);
        const stemBufs = audios.map(a => bufferedAheadOf(a, t));
        const minBuf = audios.length ? Math.min(videoBuf, ...stemBufs) : videoBuf;
        const bufOk = (seconds <= 0) || (minBuf >= seconds);

        // Progress ring drives off readyState count — honest indicator of
        // "how many streams are ready" rather than "how much buffer is loaded".
        const progress = totalMedia > 0 ? countEnough / totalMedia : 1;
        root.style.setProperty('--st-prebuffer-progress', String(progress));

        if (!allEnough || !bufOk) return;

        // Gate satisfied. Align once, verify on next tick.
        if (!aligned){
          alignStems(video, audios);
          aligned = true;
          return; // give the readback a tick to settle
        }
        // Wait for stem seeks to actually complete. HTMLMediaElement.currentTime
        // returns the *target* position (not the actual playback position) while
        // a seek is in progress — so checkSyncAligned can erroneously pass
        // before the seek lands, and starting playback before seeks complete
        // leaves stems playing from wherever the seek ultimately resolved
        // (often hundreds of ms off the target on long mp3 files).
        if (audios.some(a => a.seeking)) return;
        if (!checkSyncAligned(video, audios, PREBUFFER_SYNC_TOLERANCE)){
          // Drift slipped during align — retry
          alignStems(video, audios);
          return;
        }
        log('prebuffer_complete', {
          elapsed_ms: Math.round(performance.now() - started),
          seconds,
        });
        finish();
      };

      tick(); // immediate so a fast network resolves without a poll delay
      if (!resolved) pollHandle = setInterval(tick, PREBUFFER_POLL_MS);
    });
  }

  function readyGate(video, audios, shouldWarmStart){
    try{ video.preload = 'auto'; video.load(); }catch(e){}
    audios.forEach(a=>{ try{ a.preload = 'auto'; a.load(); }catch(e){} });

    const waitAll = Promise.all([waitCanPlay(video), ...audios.map(waitCanPlay)]);
    const timeout = new Promise(res=> setTimeout(res, READY_TIMEOUT_MS));
    return Promise.race([waitAll, timeout]).then(()=>{
      if (typeof shouldWarmStart === 'function' && shouldWarmStart()){
        audios.forEach(a=>{ try{ a.play().then(()=>a.pause()).catch(()=>{}); }catch(e){} });
      }
    });
  }

  function formatTime(s){
    if (!isFinite(s) || s < 0) return '0:00';
    const m = Math.floor(s / 60);
    const sec = Math.floor(s % 60);
    return m + ':' + (sec < 10 ? '0' : '') + sec;
  }

  // ------------------------------
  // Central ramp scheduler
  // ------------------------------
  const RAMP = new WeakMap();
  const ACTIVE = new Set();
  let RAF_ID = null;

  function startRampLoop(){
    if (RAF_ID) return;
    const tick = (now)=>{
      if (ACTIVE.size === 0){ RAF_ID = null; return; }
      ACTIVE.forEach(audio=>{
        const st = RAMP.get(audio);
        if (!st){ ACTIVE.delete(audio); return; }
        const t = Math.min(1, (now - st.start) / st.dur);
        const vol = Math.max(0, Math.min(1, st.from + (st.target - st.from) * t));
        audio.volume = vol;
        if (t >= 1){
          audio.volume = st.target;
          ACTIVE.delete(audio);
          RAMP.delete(audio);
        }
      });
      RAF_ID = requestAnimationFrame(tick);
    };
    RAF_ID = requestAnimationFrame(tick);
  }

  function rampVolume(audio, from, to, ms){
    const target = Math.max(0, Math.min(1, to));
    const dur = Math.max(1, ms|0);
    const now = performance.now();
    const startFrom = Number.isFinite(from) ? from : audio.volume;
    RAMP.set(audio, { from: startFrom, target, start: now, dur });
    ACTIVE.add(audio);
    startRampLoop();
  }

  // ------------------------------
  // Adaptive sync controller
  // ------------------------------
  function clamp(v, lo, hi){ return Math.max(lo, Math.min(hi, v)); }

  function deriveAdaptiveGains(video, root){
    const attr = (n, d)=> (root.getAttribute('data-'+n) ?? d);
    const dur = isFinite(video.duration) && video.duration > 0 ? video.duration : null;

    let kP = 0.45, kI = 0.15, dead = 0.015, integClamp = 0.02, resnap = 0.30;

    if (dur){
      const longness = dur / (dur + 600);
      kP = clamp(0.50 - 0.20*longness, 0.28, 0.50);
      kI = clamp(0.08 + 0.20*longness, 0.08, 0.18);
      dead = clamp(0.010 + 0.025*longness, 0.010, 0.030);
      resnap = clamp(0.30 + 0.20*longness, 0.30, 0.50);
      integClamp = 0.02;
    }

    kP = Number(attr('kp', kP)) || kP;
    kI = Number(attr('ki', kI)) || kI;
    dead = Number(attr('dead', dead)) || dead;
    resnap = Number(attr('resnap', resnap)) || resnap;
    integClamp = Number(attr('integclamp', integClamp)) || integClamp;

    return { kP, kI, dead, resnap, integClamp };
  }

  // ------------------------------
  // Player init
  // ------------------------------
  function init(root){
    const id = root.dataset.id;
    const persist = root.dataset.persist === '1';
    const logging = root.dataset.logging === '1';
    const prebufferSeconds = (() => {
      const v = Number(root.dataset.prebuffer);
      return (Number.isFinite(v) && v >= 0) ? v : PREBUFFER_SECONDS_DEFAULT;
    })();

    const video = root.querySelector('video.st-video');
    const audios = byClass(root, 'st-stem');
    const toggles = root.querySelectorAll('.st-toggle');
    const stemFaders = root.querySelectorAll('.st-stem-fader');
    const playBtn = root.querySelector('.st-play');
    const scrub = root.querySelector('.st-scrub');
    const progress = root.querySelector('.st-progress');
    const elapsed = root.querySelector('.st-time--elapsed');
    const remaining = root.querySelector('.st-time--remaining');
    const fsBtn = root.querySelector('.st-fullscreen');
    const pinBtn = root.querySelector('.st-pin');
    const resetBtn = root.querySelector('.st-reset');

    // State model:
    //  - stems[]: per-stem { on, vol } — all stems start ON
    //  - pinControls: when true, the idle auto-hide is suppressed (controls
    //    stay visible regardless of pointer inactivity). Toggled via L key
    //    or the .st-pin dock button. Persists alongside stem state.
    const state = { stems: audios.map(()=>({ on: true, vol: 1 })), pinControls: false };
    const key = 'stemple:'+id;

    function save(){ if (!persist) return; try { localStorage.setItem(key, JSON.stringify(state)); } catch(e){} }

    function load(){
      try{
        const s = JSON.parse(localStorage.getItem(key)||'');
        if (s && Array.isArray(s.stems)){
          s.stems.forEach((st, i)=>{
            if (i < state.stems.length){
              state.stems[i].on = st.on !== undefined ? !!st.on : true;
              state.stems[i].vol = Number.isFinite(st.vol) ? st.vol : 1;
            }
          });
        }
        if (s && typeof s.pinControls === 'boolean'){
          state.pinControls = s.pinControls;
        }
      }catch(e){}
    }
    load();

    // Compute effective volume for a stem
    function stemVol(i){ return state.stems[i].on ? state.stems[i].vol : 0; }

    // Apply all stem volumes instantly
    function applyAllVolumes(){ audios.forEach((a, i)=>{ a.volume = stemVol(i); }); }

    // User gesture tracking
    let userGestured = false;
    const markGesture = ()=>{ userGestured = true; };
    root.addEventListener('pointerdown', markGesture, { once:true });
    root.addEventListener('keydown', markGesture, { once:true });
    video.addEventListener('play', markGesture, { once:true });

    // Ready overlay
    const overlay = createOverlay(root);
    disableControls(root, true);

    // Prebuffer DOM — fill ring around play button + escalating status line.
    // Sync is the contract; no bypass is offered. The status line surfaces
    // informational text at 15s, warning + countdown at 30s, halt at 60s.
    // Created whenever the gate could run (prebufferSeconds >= 0). With
    // prebufferSeconds === 0 the buffer floor is disabled but the readyState
    // gate still runs — and still benefits from a visible progress ring.
    if (playBtn && prebufferSeconds >= 0){
      const ring = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      ring.setAttribute('class', 'st-prebuffer-ring');
      ring.setAttribute('viewBox', '0 0 36 36');
      ring.setAttribute('aria-hidden', 'true');
      ring.innerHTML =
        '<circle class="st-prebuffer-ring-bg" cx="18" cy="18" r="16"/>' +
        '<circle class="st-prebuffer-ring-fg" cx="18" cy="18" r="16"/>';
      playBtn.appendChild(ring); // decorative — no interactive children inside button

      const dock = root.querySelector('.st-dock');
      if (dock){
        const status = document.createElement('div');
        status.className = 'st-prebuffer-status';
        status.setAttribute('aria-live', 'polite');
        status.innerHTML = '<span class="st-prebuffer-status-text"></span>';
        dock.parentNode.insertBefore(status, dock); // sits just above the dock
      }
    }

    // Apply initial state to UI
    audios.forEach((a, i)=>{ a.volume = stemVol(i); });
    toggles.forEach((btn, i)=>{
      btn.setAttribute('aria-pressed', String(!!state.stems[i].on));
      btn.classList.toggle('is-on', !!state.stems[i].on);
    });
    stemFaders.forEach((fader, i)=>{ if (i < state.stems.length) fader.value = state.stems[i].vol; });

    // ------ Sync controller (per-stem integrators) ------
    // Rule: if ANY media element stalls, EVERYTHING freezes.
    // A brief pause is acceptable; desync is not.
    let ctl = deriveAdaptiveGains(video, root);
    const stemInteg = audios.map(()=> 0);
    let prevTs = performance.now();
    let wasStalled = false;

    function smoothSync(){
      const now = performance.now();
      const dt = (now - prevTs) / 1000;
      prevTs = now;

      // Check ALL media readiness — video and every stem
      const videoReady = (video.readyState||0) >= 2;
      const allStemsReady = audios.every(a => (a.readyState||0) >= 2);
      const stalled = !videoReady || !allStemsReady;

      if (stalled){
        if (!wasStalled){
          wasStalled = true;
          root.classList.add('st-buffering');
          // Freeze video — keep sync loop alive via interval to detect recovery
          video.pause();
          audios.forEach(a=>{ if (!a.paused) a.pause(); });
          stopSync();
          syncHandle = setInterval(smoothSync, 80);
        }
        // Decay all integrators during stall
        stemInteg.forEach((v, idx)=>{
          const k = Math.min(1, dt * 3);
          stemInteg[idx] += (0 - stemInteg[idx]) * k;
        });
        return;
      }

      // Recovered from stall.
      //
      // Sync is the contract: route through the prebufferGate before resuming
      // rather than trusting smoothSync's HAVE_CURRENT_DATA (~200ms of data)
      // signal. After a real stall (network blip, wifi drop, mobile handoff),
      // buffers may have drained — readyState >= 4 is the only honest signal
      // that playback can sustain.
      if (wasStalled){
        wasStalled = false;
        root.classList.remove('st-buffering');

        if (userPlaying && prebufferSeconds >= 0 && !gateInFlight){
          stopSync();
          disableControls(root, true);
          runPrebufferGate().then(result => {
            if (result && result.timedOut) return; // halt overlay shown
            disableControls(root, false);
            video.play().catch(()=>{});
          });
          return;
        }

        // Hard-align stems regardless — the controller should restart from a
        // clean position whether or not we're calling play() here.
        const t = video.currentTime || 0;
        audios.forEach((a, idx)=>{
          a.currentTime = t;
          a.playbackRate = 1.0;
          stemInteg[idx] = 0;
        });

        if (gateInFlight){
          // A gate is already running and owns the resume decision. Don't race
          // it with our own video.play(); the gate's .then() will handle it.
          return;
        }

        // Gate is intentionally disabled (prebufferSeconds < 0) — the user
        // opted out, so resume immediately if they're actively playing.
        if (userPlaying){
          stopSync();
          video.play().catch(()=>{});
        }
        return;
      }

      const t = video.currentTime || 0;

      audios.forEach((a, idx)=>{
        const drift = (a.currentTime||0) - t;
        const adrift = Math.abs(drift);

        if (adrift > ctl.resnap){
          a.currentTime = t;
          a.playbackRate = 1.0;
          stemInteg[idx] = 0;
        } else {
          const err = adrift < ctl.dead ? 0 : drift;
          stemInteg[idx] = clamp(stemInteg[idx] + err * dt, -ctl.integClamp, ctl.integClamp);
          let nudge = -(ctl.kP * err + ctl.kI * stemInteg[idx]);
          nudge = clamp(nudge, -0.01, 0.01);
          a.playbackRate = 1.0 + nudge;
        }

        if (video.paused && !a.paused) a.pause();
        if (!video.paused && a.paused) a.play().catch(()=>{});
      });
    }

    function onMeta(){
      ctl = deriveAdaptiveGains(video, root);
      prevTs = performance.now();
    }
    if (!isFinite(video.duration) || video.duration <= 0){
      video.addEventListener('loadedmetadata', onMeta, { once:true });
    }

    let syncHandle = null;
    let syncActive = false;

    // Sync uses interval during stalls (rVFC won't fire when paused)
    function startSync(){
      if (syncActive || syncHandle) return;
      if (!wasStalled && 'requestVideoFrameCallback' in HTMLVideoElement.prototype && typeof video.requestVideoFrameCallback === 'function'){
        syncActive = true;
        const loop = ()=>{
          if (!syncActive) return;
          smoothSync();
          video.requestVideoFrameCallback(loop);
        };
        video.requestVideoFrameCallback(loop);
      } else {
        syncHandle = setInterval(smoothSync, 80);
      }
    }

    function stopSync(){
      if (syncActive) syncActive = false;
      if (syncHandle){ clearInterval(syncHandle); syncHandle = null; }
    }

    let userPlaying = false;         // true when user intends playback (vs stall-pause)
    let gateInFlight = false;        // prevents concurrent prebufferGate runs (rapid seeks)
    let gateAbortController = null;  // lets haltPlayer() abort an in-flight gate

    /**
     * Halt the player with a specific error overlay + Retry button.
     * Triggered by:
     *   - prebufferGate timeout at 60s (via onTimeout callback)
     *   - media `error` events (network/decode/source failures)
     * Retry re-issues .load() on every media element and re-runs the gate.
     */
    function haltPlayer(info){
      if (gateAbortController) {
        try { gateAbortController.abort(); } catch(e){}
      }
      try { video.pause(); } catch(e){}
      audios.forEach(a => { try { a.pause(); } catch(e){} });
      stopSync();
      userPlaying = false;

      let halt = root.querySelector('.st-halt');
      if (!halt){
        halt = document.createElement('div');
        halt.className = 'st-halt';
        halt.innerHTML =
          '<div class="st-halt-card">' +
            '<div class="st-halt-title"></div>' +
            '<div class="st-halt-detail"></div>' +
            '<button type="button" class="st-halt-retry">Retry</button>' +
          '</div>';
        root.appendChild(halt);
        halt.querySelector('.st-halt-retry').addEventListener('click', () => {
          // Preserve playback position across the reload — without this,
          // .load() resets every media element's currentTime to 0 and the
          // user loses their place. Restore once metadata reparsed.
          const savedTime = video.currentTime || 0;
          const restoreAndGate = () => {
            try { video.currentTime = savedTime; } catch(e){}
            audios.forEach(a => { try { a.currentTime = savedTime; } catch(e){} });
            runPrebufferGate().then(result => {
              if (result && result.timedOut) return; // halt overlay shown again
              disableControls(root, false);
            });
          };
          halt.remove();
          root.classList.remove('st-halted');
          if (logging) Log.log(id, 'halt_retry', { t: savedTime });
          disableControls(root, true);
          video.addEventListener('loadedmetadata', restoreAndGate, { once: true });
          try { video.load(); } catch(e){}
          audios.forEach(a => { try { a.load(); } catch(e){} });
        });
      }
      halt.querySelector('.st-halt-title').textContent = info.title;
      halt.querySelector('.st-halt-detail').textContent = info.detail + (info.url ? '\n' + info.url : '');
      root.classList.add('st-halted');
      if (logging) Log.log(id, 'halt', { title: info.title, detail: info.detail });
    }

    function runPrebufferGate(){
      gateInFlight = true;
      gateAbortController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
      return prebufferGate(video, audios, root, {
        seconds: prebufferSeconds,
        log: (ev, payload) => { if (logging) Log.log(id, ev, payload); },
        onTimeout: (info) => haltPlayer(info),
        signal: gateAbortController ? gateAbortController.signal : null,
      }).then(result => {
        gateInFlight = false;
        gateAbortController = null;
        return result;
      });
    }

    // Sync is the contract: every play, seek, or resume must re-verify
    // readyState + buffer floor + 30ms stem alignment via prebufferGate.
    // The only legitimate bypasses are: gate is disabled, a gate is already
    // in flight (it'll cover this position), or the halt overlay is showing.
    // No "quick path" — even with a full buffer, stems may have drifted
    // during pause and the gate's alignStems + checkSyncAligned must run.
    function shouldRegateOnResume(){
      if (prebufferSeconds < 0) return false; // negative = disabled (escape hatch)
      if (gateInFlight) return false; // an existing gate already covers this position
      if (root.classList.contains('st-halted')) return false; // halt overlay is showing
      return true;
    }

    function requestPlay(){
      if (shouldRegateOnResume()){
        disableControls(root, true);
        runPrebufferGate().then(result => {
          if (result && result.timedOut) return; // halt overlay is showing
          disableControls(root, false);
          video.play().catch(()=>{});
        });
        return;
      }
      video.play().catch(()=>{});
    }

    // ── Media error pipeline — any media failing to load halts the player
    // with a code-specific message instead of silently stalling. Codes per
    // HTML5 spec: 1 ABORTED, 2 NETWORK, 3 DECODE, 4 SRC_NOT_SUPPORTED.
    function makeMediaErrorHandler(media, label){
      return () => {
        const code = media.error && media.error.code;
        const msgs = {
          1: 'Load aborted',
          2: 'Network error — connection issue',
          3: 'Decoding error — media format issue',
          4: 'Source unavailable — check the URL',
        };
        haltPlayer({
          title: label + ' failed to load',
          detail: (msgs[code] || 'Unknown media error') + ' (code ' + code + ')',
          url: media.currentSrc || media.src,
        });
      };
    }
    video.addEventListener('error', makeMediaErrorHandler(video, 'Video'));
    audios.forEach((a, i) => a.addEventListener('error', makeMediaErrorHandler(a, 'Stem ' + (i+1))));

    // ── Connectivity recovery — when the network drops mid-playback we pause
    // gracefully, and when it returns we re-arm the prebuffer gate before
    // resuming. The browser's `offline` event fires on confirmed disconnection;
    // `online` fires on reconnection. These complement smoothSync's stall path
    // (which catches gradual buffer-drain) by handling explicit network state.
    function onOffline(){
      if (userPlaying){
        try { video.pause(); } catch(e){}
        audios.forEach(a => { try { a.pause(); } catch(e){} });
        if (logging) Log.log(id, 'offline', { t: video.currentTime });
      }
    }
    function onOnline(){
      if (logging) Log.log(id, 'online', { t: video.currentTime });
      if (userPlaying && prebufferSeconds >= 0 && !gateInFlight && !root.classList.contains('st-halted')){
        disableControls(root, true);
        runPrebufferGate().then(result => {
          if (result && result.timedOut) return; // halt overlay shown
          disableControls(root, false);
          video.play().catch(()=>{});
        });
      }
    }
    window.addEventListener('offline', onOffline);
    window.addEventListener('online', onOnline);

    // ------ Dock idle auto-hide ------
    let idleTimer = null;
    function showDock(){
      root.classList.remove('st-idle');
      clearTimeout(idleTimer);
      // pinControls suppresses the idle fade entirely — the timer never
      // arms while pinned, so chrome+dock+cursor stay visible.
      if (!video.paused && !state.pinControls){
        idleTimer = setTimeout(()=>{ root.classList.add('st-idle'); }, 3000);
      }
    }
    root.addEventListener('pointermove', showDock);
    root.addEventListener('pointerdown', showDock);

    // ------ Pin controls visible (L key + .st-pin dock button) ------
    function updatePinUI(){
      if (!pinBtn) return;
      pinBtn.setAttribute('aria-pressed', String(state.pinControls));
      pinBtn.classList.toggle('is-on', state.pinControls);
    }
    function togglePinControls(){
      state.pinControls = !state.pinControls;
      updatePinUI();
      if (state.pinControls){
        clearTimeout(idleTimer);
        root.classList.remove('st-idle');
      } else {
        showDock(); // re-engage the timer (no-op if paused)
      }
      save();
      if (logging) Log.log(id, 'pin', { on: state.pinControls });
    }
    if (pinBtn) pinBtn.addEventListener('click', togglePinControls);
    updatePinUI(); // reflect persisted state on init

    // ------ Transport wiring ------
    video.addEventListener('play', ()=>{
      userPlaying = true;
      root.classList.remove('st-awaiting-play'); // remove gray-out on first play
      // Reset PI integrators — each play session starts from a clean
      // controller state, no wind-up carrying across pause/resume.
      for (let i = 0; i < stemInteg.length; i++) stemInteg[i] = 0;
      audios.forEach(a=> a.play().catch(()=>{}));
      prevTs = performance.now();
      startSync();
      showDock();
      if (playBtn) playBtn.setAttribute('aria-pressed', 'true');
      if (logging) Log.log(id, 'play', { t: video.currentTime });
    });

    video.addEventListener('pause', ()=>{
      audios.forEach(a=> a.pause());
      if (!wasStalled){
        userPlaying = false;
        stopSync();
        if (logging) Log.log(id, 'pause', { t: video.currentTime });
      }
      prevTs = performance.now();
      if (playBtn) playBtn.setAttribute('aria-pressed', 'false');
      // Show dock when paused
      clearTimeout(idleTimer);
      root.classList.remove('st-idle');
    });

    video.addEventListener('seeking', ()=>{
      // Sync is the contract: pause stems immediately when a seek begins so
      // they do NOT keep playing through a scrub drag while video is loading
      // the new position. Stop smoothSync too — its auto-resume-paused-audios
      // branch would otherwise undo the pause. The seeked handler will route
      // through the gate before resuming playback.
      stopSync();
      audios.forEach((a, idx)=>{
        if (!a.paused) a.pause();
        a.currentTime = video.currentTime;
        a.playbackRate = 1.0;
        stemInteg[idx] = 0;
      });
      prevTs = performance.now();
    });

    video.addEventListener('seeked', ()=>{
      if (logging) Log.log(id, 'seek', { t: video.currentTime });

      // Universal sync gate: route through prebufferGate at every seek so the
      // stem alignment + readyState + buffer-floor checks all re-run at the
      // new position. shouldRegateOnResume() owns the bypass conditions.
      if (!shouldRegateOnResume()) return;

      const wasPlaying = userPlaying;
      if (wasPlaying){
        video.pause();
        audios.forEach(a => { if (!a.paused) a.pause(); });
        stopSync();
      }
      disableControls(root, true);
      runPrebufferGate().then(result => {
        if (result && result.timedOut) return; // halt overlay is showing
        disableControls(root, false);
        if (wasPlaying) video.play().catch(()=>{});
      });
    });

    // Time display + progress bar
    let scrubbing = false;
    video.addEventListener('timeupdate', ()=>{
      const cur = video.currentTime || 0;
      const dur = video.duration || 0;
      if (elapsed) elapsed.textContent = formatTime(cur);
      if (remaining) remaining.textContent = formatTime(dur - cur);
      if (progress && dur > 0) progress.style.width = ((cur / dur) * 100) + '%';
      if (scrub && dur > 0 && !scrubbing) scrub.value = cur / dur;
    });

    // Play button
    if (playBtn){
      playBtn.addEventListener('click', ()=>{
        // Respect gate-in-flight state: clicking play during a gate would
        // call video.play() directly via the requestPlay quick-path-disabled
        // logic, racing against the running gate. Sync is the contract.
        if (root.classList.contains('st-disabled')) return;
        if (video.paused) requestPlay(); else video.pause();
      });
    }

    // Timeline scrub — commit on release, not on every input event.
    //
    // Every video.currentTime assignment triggers a seek, every seek runs the
    // gate (no quick path), and the gate disables controls during its run.
    // Updating currentTime on every `input` event during a drag would chain-
    // fire gates per micro-movement, locking the scrub knob out from under
    // the user. Update visual indicators during drag (so the user sees where
    // they're going); seek video once on release.
    if (scrub){
      scrub.addEventListener('input', ()=>{
        scrubbing = true;
        const dur = video.duration || 0;
        if (dur <= 0) return;
        const t = scrub.value * dur;
        if (elapsed) elapsed.textContent = formatTime(t);
        if (remaining) remaining.textContent = formatTime(dur - t);
        if (progress) progress.style.width = ((t / dur) * 100) + '%';
      });
      scrub.addEventListener('change', ()=>{
        scrubbing = false;
        const dur = video.duration || 0;
        if (dur > 0) video.currentTime = scrub.value * dur;
      });
    }

    // Fullscreen
    if (fsBtn){
      fsBtn.addEventListener('click', ()=>{
        if (!document.fullscreenElement){
          root.requestFullscreen().catch(()=>{});
        } else {
          document.exitFullscreen().catch(()=>{});
        }
      });
    }

    // ------ Stem toggle (mute/unmute with crossfade) ------
    function updateToggleUI(i){
      const btn = toggles[i];
      if (!btn) return;
      btn.setAttribute('aria-pressed', String(!!state.stems[i].on));
      btn.classList.toggle('is-on', !!state.stems[i].on);
    }

    function toggleStem(i, forceState){
      const on = forceState !== undefined ? forceState : !state.stems[i].on;
      state.stems[i].on = on;
      updateToggleUI(i);
      rampVolume(audios[i], audios[i].volume, stemVol(i), TOGGLE_FADE_MS);
      save();
    }

    function soloStem(i){
      const isAlreadySolo = state.stems[i].on && state.stems.every((s, j)=> j === i ? s.on : !s.on);
      if (isAlreadySolo){
        // Un-solo: enable all
        state.stems.forEach((s, j)=>{
          s.on = true;
          updateToggleUI(j);
          rampVolume(audios[j], audios[j].volume, stemVol(j), TOGGLE_FADE_MS);
        });
      } else {
        // Solo: mute all except i
        state.stems.forEach((s, j)=>{
          s.on = (j === i);
          updateToggleUI(j);
          rampVolume(audios[j], audios[j].volume, stemVol(j), TOGGLE_FADE_MS);
        });
      }
      save();
      if (logging) Log.log(id, 'solo', { i, on: !isAlreadySolo });
    }

    toggles.forEach((btn, i)=>{
      btn.addEventListener('click', (e)=>{
        if (e.shiftKey){
          soloStem(i);
        } else {
          toggleStem(i);
          if (logging) Log.log(id, 'toggle', { i, on: state.stems[i].on });
        }
      });
    });

    // ------ Per-stem faders ------
    stemFaders.forEach((fader, i)=>{
      if (i >= audios.length) return;
      fader.addEventListener('input', ()=>{
        state.stems[i].vol = parseFloat(fader.value) || 0;
        if (state.stems[i].on) audios[i].volume = stemVol(i);
        save();
      });
    });

    // ------ Reset button ------
    if (resetBtn){
      resetBtn.addEventListener('click', ()=>{
        state.stems.forEach((s)=>{ s.on = true; s.vol = 1; });
        stemFaders.forEach(f=>{ f.value = 1; });
        toggles.forEach((btn, i)=> updateToggleUI(i));
        applyAllVolumes();
        if (persist) try { localStorage.removeItem(key); } catch(e){}
        if (logging) Log.log(id, 'reset', {});
      });
    }

    // ------ Keyboard shortcuts ------
    root.addEventListener('keydown', (e)=>{
      if (root.classList.contains('st-disabled')) return;

      if (e.code === 'Space'){
        e.preventDefault();
        if (video.paused) requestPlay(); else video.pause();
        return;
      }

      if (e.key === 'ArrowLeft'){ e.preventDefault(); video.currentTime = Math.max(0, (video.currentTime||0) - 2); return; }
      if (e.key === 'ArrowRight'){ e.preventDefault(); video.currentTime = Math.min(video.duration||0, (video.currentTime||0) + 2); return; }

      if (e.key === 'f' || e.key === 'F'){
        e.preventDefault();
        if (!document.fullscreenElement) root.requestFullscreen().catch(()=>{});
        else document.exitFullscreen().catch(()=>{});
        return;
      }

      // Debug overlay has no plain-key shortcut — it's a hidden diagnostic,
      // opened by Ctrl+Shift+click on the help (?) button and closed by its ×.

      if (e.key === 'l' || e.key === 'L'){
        e.preventDefault();
        togglePinControls();
        return;
      }

      // Stem keys: 1-9 for stems (dynamic, not hardcoded to 3).
      // Use e.code (physical key) instead of e.key: on Shift+1 the latter
      // reports "!" on US layouts (and varies wildly across keyboard
      // layouts), which broke Shift+digit soloing. e.code stays
      // "Digit1".."Digit9" / "Numpad1".."Numpad9" regardless of modifiers.
      const digitMatch = /^(?:Digit|Numpad)([1-9])$/.exec(e.code || '');
      if (digitMatch){
        const idx = parseInt(digitMatch[1], 10) - 1;
        if (idx < audios.length){
          e.preventDefault();
          if (e.shiftKey) soloStem(idx);
          else { toggleStem(idx); if (logging) Log.log(id, 'toggle', { i: idx, on: state.stems[idx].on }); }
        }
      }
    });

    // ------ Stats overlay ------
    let statsVisible = false;
    let statsInterval = null;

    const statsEl = document.createElement('div');
    statsEl.className = 'st-stats';
    statsEl.hidden = true;
    const mediaWell = root.querySelector('.st-media');
    if (mediaWell) mediaWell.appendChild(statsEl);

    // Debug panel is built once (buildStatsDom) and refreshed surgically
    // (updateStats writes textContent on cached cell refs). No innerHTML
    // churn: the × button, scroll position, and any text selection survive
    // the twice-a-second refresh, and per-session-constant values (browser,
    // OS, codec support, feature detection) are computed once, not re-derived
    // every tick.
    let statsBuilt = false;
    const sv = {};        // cached dynamic value-cell refs, by key
    const stemRefs = [];  // per-stem { label, v1, v2 } cell refs

    function bufAhead(media){
      try{
        const t = media.currentTime;
        for (let i = 0; i < media.buffered.length; i++){
          if (media.buffered.start(i) <= t + 0.01 && t <= media.buffered.end(i))
            return (media.buffered.end(i) - t).toFixed(1);
        }
      }catch(e){}
      return '0.0';
    }

    function readyLabel(n){ return ['no data','metadata','current data','future data','enough data'][n] || '?'; }
    function netLabel(n){ return ['empty','idle','loading','no source'][n] || '?'; }

    function codecFromEl(el){
      const src = el.querySelector('source');
      if (!src || !src.type) return '—';
      const m = src.type.match(/codecs=["']?([^"';]+)/i);
      return m ? m[1] : src.type.split('/')[1] || '—';
    }

    function buildStatsDom(){
      const mkHead = (text)=>{ const d=document.createElement('div'); d.className='st-sh'; d.textContent=text; statsEl.appendChild(d); };
      const mkRow = (label, key)=>{
        const row=document.createElement('div'); row.className='st-sr';
        const l=document.createElement('span'); l.className='st-sl'; l.textContent=label;
        const v=document.createElement('span'); v.className='st-sv';
        row.appendChild(l); row.appendChild(v); statsEl.appendChild(row);
        if (key) sv[key]=v;
        return { l, v };
      };

      // Header + permanent × close button (no innerHTML rewrites to survive now).
      const hdr=document.createElement('div'); hdr.className='st-sdebug'; hdr.textContent='DEBUG INFO';
      const closeBtn=document.createElement('button');
      closeBtn.type='button'; closeBtn.className='st-stats-close';
      closeBtn.setAttribute('aria-label','Close debug info'); closeBtn.title='Close';
      closeBtn.textContent='\u00d7';
      closeBtn.addEventListener('click', ()=>{ if (statsVisible) toggleStats(); });
      hdr.appendChild(closeBtn); statsEl.appendChild(hdr);

      mkHead('VIDEO');
      mkRow('Resolution','res');
      mkRow('Codec','codec');
      mkRow('Buffer','buf');
      mkRow('Frames','frames');
      mkRow('Ready','ready');
      mkRow('Network','net');

      if (audios.length){
        mkHead('STEMS  ('+audios.length+')');
        audios.forEach((a,i)=>{
          const r1=mkRow('','');   // label updated each tick: dot + stem label
          const r2=mkRow(' ','');  // value updated each tick: sync diagnostics
          stemRefs[i]={ label:r1.l, v1:r1.v, v2:r2.v };
        });
      }

      mkHead('BROWSER');
      mkRow('Browser','browser');
      mkRow('OS','os');
      mkRow('Language','lang');
      mkRow('Viewport','viewport');

      mkHead('CODEC SUPPORT');
      mkRow('H.264 MP4','cdcH264');
      mkRow('HEVC MP4','cdcHevc');
      mkRow('HLS','cdcHls');
      mkRow('WebM VP9','cdcWebm');
      mkRow('MP3','cdcMp3');
      mkRow('AAC','cdcAac');

      mkHead('BROWSER FEATURES');
      mkRow('rVFC','featRvfc');
      mkRow('Web Audio','featWa');
      mkRow('MSE','featMse');
      mkRow('Beacon','featBeacon');

      mkHead('TIME');
      const timeDiv=document.createElement('div'); timeDiv.className='st-st';
      statsEl.appendChild(timeDiv); sv.time=timeDiv;

      // --- Static values: per-session constants, computed once. ---
      sv.codec.textContent = codecFromEl(video);

      const ua = navigator.userAgent;
      let browser = '?';
      if      (/Edg\//.test(ua))    browser = 'Edge '   +(ua.match(/Edg\/([\d.]+)/)||['','?'])[1];
      else if (/OPR\//.test(ua))    browser = 'Opera '  +(ua.match(/OPR\/([\d.]+)/)||['','?'])[1];
      else if (/Chrome\//.test(ua)) browser = 'Chrome ' +(ua.match(/Chrome\/([\d.]+)/)||['','?'])[1];
      else if (/Firefox\//.test(ua))browser = 'Firefox '+(ua.match(/Firefox\/([\d.]+)/)||['','?'])[1];
      else if (/Version\//.test(ua)&&/Safari\//.test(ua)) browser='Safari '+(ua.match(/Version\/([\d.]+)/)||['','?'])[1];
      sv.browser.textContent = browser;

      let os = '?';
      if      (/Windows NT ([\d.]+)/.test(ua)) os='Windows '+(ua.match(/Windows NT ([\d.]+)/)||['','?'])[1];
      else if (/Mac OS X ([\d_]+)/.test(ua))   os='macOS '+(ua.match(/Mac OS X ([\d_]+)/)||['','?'])[1].replace(/_/g,'.');
      else if (/Android ([\d.]+)/.test(ua))    os='Android '+(ua.match(/Android ([\d.]+)/)||['','?'])[1];
      else if (/iPhone|iPad/.test(ua))          os='iOS';
      else if (/Linux/.test(ua))                os='Linux';
      sv.os.textContent = os;

      sv.lang.textContent = navigator.language||'\u2014';

      const vt=document.createElement('video'), at=document.createElement('audio');
      const cp=(el,t)=>{ const r=el.canPlayType(t); return r==='probably'?'\u2713':r==='maybe'?'~':'\u2717'; };
      sv.cdcH264.textContent = cp(vt,'video/mp4; codecs="avc1.42E01E"');
      sv.cdcHevc.textContent = cp(vt,'video/mp4; codecs="hvc1"');
      sv.cdcHls.textContent  = cp(vt,'application/vnd.apple.mpegurl');
      sv.cdcWebm.textContent = cp(vt,'video/webm; codecs="vp9"');
      sv.cdcMp3.textContent  = cp(at,'audio/mpeg');
      sv.cdcAac.textContent  = cp(at,'audio/mp4; codecs="mp4a.40.2"');

      sv.featRvfc.textContent   = 'requestVideoFrameCallback' in HTMLVideoElement.prototype?'\u2713':'\u2717';
      sv.featWa.textContent     = typeof AudioContext!=='undefined'||typeof webkitAudioContext!=='undefined'?'\u2713':'\u2717';
      sv.featMse.textContent    = typeof MediaSource!=='undefined'?'\u2713':'\u2717';
      sv.featBeacon.textContent = typeof navigator.sendBeacon==='function'?'\u2713':'\u2717';

      statsBuilt = true;
    }

    function updateStats(){
      if (!statsBuilt) buildStatsDom();

      const now = new Date();
      sv.time.textContent = now.getFullYear()+'-'+
        String(now.getMonth()+1).padStart(2,'0')+'-'+
        String(now.getDate()).padStart(2,'0')+'  '+
        String(now.getHours()).padStart(2,'0')+':'+
        String(now.getMinutes()).padStart(2,'0')+':'+
        String(now.getSeconds()).padStart(2,'0');

      sv.res.textContent = (video.videoWidth||'\u2014')+' \u00d7 '+(video.videoHeight||'\u2014');
      sv.buf.textContent = bufAhead(video)+'s ahead';

      let framesStr = '\u2014';
      try{
        const q = video.getVideoPlaybackQuality ? video.getVideoPlaybackQuality() : null;
        const dropped = q ? q.droppedVideoFrames : (video.webkitDroppedFrameCount|0);
        const total   = q ? q.totalVideoFrames   : (video.webkitDecodedFrameCount|0);
        framesStr = dropped+' dropped / '+total+' total';
      }catch(e){}
      sv.frames.textContent = framesStr;

      sv.ready.textContent = readyLabel(video.readyState||0);
      sv.net.textContent   = netLabel(video.networkState||0);
      sv.viewport.textContent = window.innerWidth+'\u00d7'+window.innerHeight+'  @'+String(window.devicePixelRatio||1)+'x';

      const vidTime = video.currentTime || 0;
      audios.forEach((a,i)=>{
        const ref = stemRefs[i];
        if (!ref) return;
        const btn = toggles[i];
        const lbl = (btn ? btn.textContent.trim() : 'Stem '+(i+1)).slice(0,8);
        const dot = state.stems[i].on ? '\u25cf' : '\u25cb';
        ref.label.textContent = dot+' '+lbl;
        ref.v1.textContent = readyLabel(a.readyState||0)+'  '+bufAhead(a)+'s';
        const drift = ((a.currentTime||0) - vidTime) * 1000;
        const driftStr = (drift >= 0 ? '+' : '') + drift.toFixed(0) + 'ms';
        const rateStr = (a.playbackRate || 1).toFixed(4);
        const intVal = (typeof stemInteg !== 'undefined' && stemInteg[i] != null) ? stemInteg[i] : 0;
        const intStr = (intVal >= 0 ? '+' : '') + intVal.toFixed(4);
        ref.v2.textContent = '\u0394 '+driftStr+'  rate '+rateStr+'  int '+intStr;
      });
    }

    function toggleStats(){
      statsVisible = !statsVisible;
      statsEl.hidden = !statsVisible;
      if (statsVisible){ updateStats(); statsInterval = setInterval(updateStats, 500); }
      else {
        clearInterval(statsInterval); statsInterval = null;
        // Closing via the × leaves focus on the (now-hidden) close button, so
        // focus would fall to <body> and the shortcuts go deaf. reclaimFocus
        // no-ops on the Ctrl+Shift+click close path (focus is on the help
        // button, still inside root).
        reclaimFocus(root);
      }
    }

    // ------ Help modal ------
    const helpBtn = root.querySelector('.st-help-btn');
    const helpModal = root.querySelector('.st-help-modal');
    const helpClose = root.querySelector('.st-help-close');

    function showHelp(){ if (helpModal) helpModal.hidden = false; }
    function hideHelp(){
      if (!helpModal) return;
      helpModal.hidden = true;
      // All three close paths (× button, click-outside, Escape) leave focus on
      // a descendant of the now-hidden modal, dropping it to <body> and
      // deafening the root keydown listener. reclaimFocus returns it to root.
      reclaimFocus(root);
    }

    if (helpBtn) helpBtn.addEventListener('click', (e)=>{
      if (e.ctrlKey && e.shiftKey){ e.stopPropagation(); toggleStats(); }
      else showHelp();
    });
    if (helpClose) helpClose.addEventListener('click', hideHelp);
    if (helpModal) helpModal.addEventListener('click', (e)=>{
      if (e.target === helpModal) hideHelp();
    });
    root.addEventListener('keydown', (e)=>{
      if (e.key === 'Escape' && helpModal && !helpModal.hidden){
        e.stopPropagation(); hideHelp();
      }
    });

    // ------ Remove awaiting-play gray-out on first play ------
    video.addEventListener('play', ()=>{
      root.classList.remove('st-awaiting-play');
    }, { once: true });

    // ------ Ready gate → Prebuffer gate ------
    readyGate(video, audios, ()=> userGestured).then(()=>{
      // First phase done — drop the "Preparing…" overlay so the ring is the only signal.
      overlay.remove();
      if (prebufferSeconds <= 0){
        disableControls(root, false);
        if (logging) Log.log(id, 'ready', {});
        return;
      }
      return runPrebufferGate().then(result => {
        if (result && result.timedOut) return; // halt overlay shown; do not enable controls
        disableControls(root, false);
        if (logging) Log.log(id, 'ready', { prebuffered: true });
      });
    });

    root.setAttribute('tabindex', '0');
    if (logging) Log.log(id, 'load', { version: (window.StempleCfg && StempleCfg.version) || 'unknown' });
  }

  function boot(){ document.querySelectorAll('.stemple').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
