# Stemple Changelog

## 1.0.0

First stable public release. Stemple is a sync-locked, multi-stem review player for WordPress, matured through the 0.x line and now production-ready.

Highlights of the 1.0 feature set:

- **Sync-locked playback** — one video plus up to six audio stems held in tight sync (±30 ms), with an all-or-nothing prebuffer gate: if any track can't sustain playback, everything pauses rather than drift. A per-stem PI controller continuously corrects drift; a halt overlay with Retry covers genuine network failure.
- **Stem mixing** — per-stem mute/solo (click / Shift-click), volume faders, reset; keyboard shortcuts for play, seek, fullscreen, pin-controls, and per-stem toggle/solo.
- **Access groups** — restrict players to named groups of WordPress users, with an in-place branded login gate for logged-out visitors.
- **Privacy-compliant logging** — opt-in event logging with pseudonymized identities (daily-rotating hashes, no raw IP/UA), automatic pruning, and a Logs Explorer admin page with six forensic queries + CSV export.
- **Anomaly alerts** — opt-in daily cron that flags session-sharing, unauthorized access, and anomalous seeking via email/webhook.
- **Modular, dependency-free build** — the player runtime is assembled from small source modules by a zero-dependency Node script.

### Changed since 0.8.9
- Version stamped 1.0.0; the installer carries a single clean schema (no historical migration steps).
- UI font is the system stack (no external font requests).

## 0.8.9
- Player JavaScript split into editable source modules (`assets/src/`) concatenated by `bin/build-js.js`; no behavior change.
- Removed the optional web-font system — players make no third-party font requests.
- Fixed keyboard focus being lost after closing the help modal, after scrubbing through the buffer gate, and after closing the debug overlay (all now route through one focus-restore helper).
- Rebuilt the debug overlay to update in place rather than re-render every tick; added a × close button.

## 0.8.7
- **Logs Explorer** admin page: six forensic queries (distinct viewers, engagement, concurrency, unauthorized access, session sharing, anomalous seeking) with per-query CSV export.
- **Anomaly alerts**: daily detection cron with email + optional webhook dispatch, deduped per subject/day.
- Dropped the last legacy logging columns; logging schema is fully pseudonymized.

## 0.8.6
- In-place branded access gate (login card rendered in the page) replacing the bare login redirect.
- Responsive max-width container (per-player and per-shortcode override).

## 0.8.5
- Sync hardening: prebuffer gate rebuilt around the browser's native `HAVE_ENOUGH_DATA` readiness signal; parallel stem preloading; halt overlay with Retry; online/offline recovery. Sync is mandatory — no playback bypass.

## 0.8.4
- Privacy-compliant logging schema (pseudonymized user/visitor/network hashes, coarse browser/OS buckets, daily salt rotation). Logging is opt-in. Access Groups fixes.

## 0.8.2
- Player manager admin UI (custom post type), settings page, hidden debug overlay.

## 0.8.0
- Access Groups: restrict players to named groups of WordPress users.

## 0.7.0
- Keyboard shortcuts, help modal, per-stem volume faders, persistence of stem state.

## 0.5.0
- Sync-locked multi-stem player: one video + multiple audio stems with drift correction and a clean, controls-off-the-picture frame.
