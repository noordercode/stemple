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

