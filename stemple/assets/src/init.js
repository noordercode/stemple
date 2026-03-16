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
