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

