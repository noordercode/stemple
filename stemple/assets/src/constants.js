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
