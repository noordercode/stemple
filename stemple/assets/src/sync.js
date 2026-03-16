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

