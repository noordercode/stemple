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

