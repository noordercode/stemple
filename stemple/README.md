# Stemple

Interactive stem player for WordPress. One video, up to 6 audio stems, all in perfect sync. Built for client review — directors, producers, and editors can explore a soundtrack's layers without any technical knowledge.

- Clean video frame — no controls overlaid on the picture
- Lit/unlit toggle buttons per stem (click = mute/unmute, Shift+click = solo)
- Per-stem volume faders
- All-or-nothing sync: if any media buffers, everything pauses — desync is never shown
- Keyboard shortcuts: Space (play/pause), arrows (seek ±2s), F (fullscreen), L (pin controls), 1–6 (toggle stems), Shift+1–6 (solo)
- Optional persistence (remembers stem state per browser)
- Access groups: restrict players to named groups of WordPress users
- Privacy-compliant event logging with a forensic Logs Explorer + CSV export

---

## Requirements

- WordPress 6.4+
- PHP 8.1+

## Installation

1. Upload the `stemple/` folder to `wp-content/plugins/` (or install the ZIP via **Plugins → Add New → Upload**).
2. Activate **Stemple** in WordPress Admin → Plugins.

---

## Usage

### Admin panel (recommended)

Go to **Stemple → Players → Add New** in the WordPress admin. Use the editor to:

- Set a title, video URL, poster image
- Add up to 6 audio stems with labels (Browse from Media Library or paste a URL)
- Configure playback options (autoplay, loop, preload, persist, logging)
- Override the player **Max width (px)** under Appearance — leave blank for the 1280px default; the player centers in narrower containers and shrinks on small screens regardless of this value
- Copy the generated shortcode and paste it into any page or post

Players are stored as a custom post type — create, edit, and delete from the admin list.

### Manual shortcode

```
[stemple id="123"]
```

Or with inline attributes (bypasses a saved player):

```
[stemple id="my-player"
  video="https://example.com/video.mp4"
  poster="https://example.com/poster.jpg"
  stem1="https://example.com/dx.mp3" stem1_label="DX"
  stem2="https://example.com/fx.mp3" stem2_label="FX"
  stem3="https://example.com/mx.mp3" stem3_label="MX"
  autoplay="false" loop="false" preload="metadata"
  persist="true" logging="true"]
```

---

## Media recommendations

- **Video**: MP4 H.264 High@4.1, CFR, 4–12 Mbps (1080p), `-movflags +faststart`
- **Audio stems**: MP3 at 192 kbps, CBR, 48 kHz, stereo (WAV works but watch bandwidth)
- **CORS** (if serving from a CDN/cloud): `Access-Control-Allow-Origin`, `Accept-Ranges: bytes`

---

## Network requirements

Stemple streams the video and every audio stem in parallel and keeps them in tight sync. The player needs sustained bandwidth roughly equal to the sum of every track's bitrate. **Tested floor: ~5 Mbps** with a moderately-encoded 1080p video + 3–6 audio stems at 192 kbps each.

- 1080p H.264 @ 4–6 Mbps + 6 stems @ 192 kbps ≈ 5–7 Mbps total — works
- 1080p H.264 @ 8–12 Mbps + 6 stems ≈ 10–13 Mbps — comfortable
- Below ~5 Mbps with full-bitrate content: the player halts after 60 seconds with a "Connection too slow" message rather than play out of sync.

For viewers on slower connections, encode at lower bitrates or reduce stem count. The pre-roll buffer floor is configurable per player (Players → Edit → Playback Options → Buffer floor; default 1s). The browser's own `HAVE_ENOUGH_DATA` readiness signal is the primary gate; this is a defensive minimum on top.

---

## Settings

**Stemple → Settings** in the admin:

- **Logging** — enable/disable event logging globally, set the log retention period (days), export logs per player as CSV
- **Anomaly Alerts** — enable/disable the daily detection cron, set email recipients (defaults to the site admin), optional webhook URL for machine-readable dispatch
- **Appearance** — global accent color
- **Support URL** — link surfaced in the player's help modal

See [`ADMIN-GUIDE.md`](../docs/ADMIN-GUIDE.md) for a walkthrough of all four admin pages (Players, Access Groups, Settings, Logs Explorer).

---

## Logging and privacy

Stemple can log player events to help diagnose playback issues, track engagement, and detect unauthorized sharing. **Logging is off by default** and uses a privacy-compliant pseudonymization schema.

### Enabling

**Stemple → Settings → Logging → Enable logging.** Once enabled, the player emits events to the `admin-ajax.php` endpoint — authenticated calls only (anonymous logging is not accepted, which eliminates DoS surface on the logs table).

### What gets stored per event

The `wp_stemple_logs` table captures, for each event:

| Column | What it contains |
|---|---|
| `created_at` | Site-local timestamp of the event |
| `player_id` | The `stemple_player` post ID the event came from |
| `event` | One of: `play`, `pause`, `seek`, `ready`, `ended`, `halt`, `halt_retry`, `online`, `offline`, `solo`, `toggle`, `reset`, `pin`, `access_gated` |
| `meta` | JSON payload (e.g. `{t: 12.345}` for play/pause/seek timestamp) |
| `user_id` | WordPress user ID for authenticated viewers; `NULL` for anonymous |
| `visitor_hash` | SHA-256 of `(daily_salt + IP + user-agent)` for anonymous visitors; `NULL` for authenticated |
| `network_hash` | SHA-256 of `(daily_salt + IP /24 subnet)` — coarse locality, enables session-sharing detection without retaining per-device IP |
| `browser_family` | Chrome / Safari / Firefox / Edge / Opera / Other |
| `browser_major` | Major version number only (e.g. `138`) |
| `os_family` | Windows / macOS / iOS / Android / Linux / Other |

Raw IP and full user-agent strings are **never persisted** — they feed the hash inputs and are then discarded.

### Salt rotation (the daily reset)

A WP-Cron job rotates the hashing salt at midnight server time. After rotation, the previous day's `visitor_hash` and `network_hash` values can no longer be linked to today's — pseudonymous tracking is bounded to a 24-hour window by design. Same posture as Plausible Analytics, Fathom, and similar privacy-first tools.

### Retention

Logs are retained for **90 days by default** (configurable in Settings → Logging) and pruned automatically by a daily WP-Cron job.

### Anomaly alerts (opt-in)

A daily detection cron (03:00 site-local) scans the previous day's logs for three patterns and dispatches first-time-seen anomalies via email and/or webhook:

- **Session sharing** — one authenticated user accessing from 3+ distinct subnets in a day (configurable threshold)
- **Unauthorized access** — authenticated users hitting a gated player without being in any of its access groups
- **Anomalous seeking** — seek bursts exceeding 20/minute, suggesting screen-recording behavior

Repeats within the day are deduped on a `(type, player, subject, day)` key over a rolling 14-day window. Configure under **Settings → Anomaly Alerts**.

### Forensic queries

For ad-hoc investigations (attribution, engagement, concurrency, leak detection), use the **Stemple → Logs** admin page — six pre-built queries with per-result CSV export. See [`ADMIN-GUIDE.md`](../docs/ADMIN-GUIDE.md) for the full walkthrough.

---

## Building from source

The player runtime (`assets/dist/stemple.js`) is concatenated from the modules in `assets/src/` by a zero-dependency Node script:

```
npm run build
```

No build is required to run the plugin — the `dist/` files are committed. The build is only needed when editing the `assets/src/` modules.

---

## License

GPL v2 or later — see [LICENSE](LICENSE) for the full text. Copyright © Stan van den Baar. You are free to use, study, modify, and redistribute Stemple under the terms of the GPL.
