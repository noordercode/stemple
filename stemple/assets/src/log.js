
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

