# Architecture

Developer-facing overview of how Stemple is structured. Audience: anyone reading the codebase to extend it, debug it, or fork it.

For the end-user / admin perspective see [`ADMIN-GUIDE.md`](ADMIN-GUIDE.md). Stemple is licensed GPL v2 or later — see the [`LICENSE`](../stemple/LICENSE) file.

## At a glance

Stemple is a WordPress plugin. Bootstrap loads eight PHP classes from `stemple/includes/`, registers two custom post types, exposes a `[stemple id="N"]` shortcode, ships ~52 KB of player JavaScript that runs as a single IIFE, and schedules three daily WP-Cron jobs.

Server-side concerns: CPT models, admin UI, access gating, event logging, anomaly detection. Client-side concern: sync-locked playback of one video + up to six audio stems with ±30 ms picture-lock.

## Plugin structure

```
stemple/
├── stemple.php              Plugin header; loads classes; activation + deactivation hooks
├── uninstall.php               Plugin-delete cleanup (table drop, options, posts, crons)
├── LICENSE                     GPL v2 or later
├── CHANGELOG.md
├── README.md
├── assets/
│   ├── dist/
│   │   ├── stemple.js       Player runtime (~52 KB; single IIFE — modularizes in v0.8.9)
│   │   ├── stemple.css      Player styles (~25 KB)
│   │   ├── stemple-admin.js Admin-page interactivity (color picker, stem rows)
│   │   └── stemple-admin.css
│   └── img/                    Brand SVGs
└── includes/
    ├── class-stemple-plugin.php       Bootstrap; cron scheduler
    ├── class-stemple-installer.php    Activation: CREATE TABLE + defaults + upgrade() routine
    ├── class-stemple-cpt.php          stemple_player + stemple_group post types
    ├── class-stemple-shortcode.php    [stemple id="N"] parser + renderer
    ├── class-stemple-admin.php        Admin UI: Players, Access Groups, Settings, Logs Explorer
    ├── class-stemple-access.php       Access gate (in-place login card or 403)
    ├── class-stemple-logger.php       Event recording + forensic query helpers
    └── class-stemple-alerts.php       Daily anomaly detection cron + dispatch (v0.8.7)
```

## Classes — roles + entry points

| Class | Role |
|---|---|
| `Stemple_Plugin` | Constructor (called from `plugins_loaded`) wires up hooks, instantiates the other classes, schedules the three crons. Holds `const VER` (plugin version stamp) and `const OPT` (`stemple_options` key) + `const TABLE` (`stemple_logs` short name). |
| `Stemple_Installer` | `activate()` runs on plugin activation: creates `wp_stemple_logs` via `dbDelta`-style `CREATE TABLE`, seeds default options. `upgrade()` runs on every `plugins_loaded`: it re-runs the idempotent `CREATE TABLE`, ensures the hashing salt exists, and stamps the version. |
| `Stemple_CPT` | Registers `stemple_player` and `stemple_group` post types. Provides `save_player()` / `get_player()` / `delete_player()` and equivalent helpers for groups. Player meta keys are all `_st_*`. |
| `Stemple_Shortcode` | `register()` hooks `[stemple]` into WP's shortcode system. `render()` parses attributes (id/slug, accent override, max_width, prebuffer), checks access via `Stemple_Access`, looks up the player + stems, emits the HTML scaffold + enqueues assets. |
| `Stemple_Admin` | Registers four admin pages (Players, Access Groups, Logs, Settings) via `add_menu_page` + `add_submenu_page`. `admin_init` handles POST early (save/delete/duplicate) so it can redirect cleanly. Render methods are server-side PHP — minimal JS, no React/Vue. |
| `Stemple_Access` | `can_access($player_id, $user_id)` walks the player's `_st_access_groups` meta and checks membership. `gate_page()` hooks `the_content` and replaces a gated post's content with the in-place gate card (logged-out) or returns the 403 path (logged-in non-member). |
| `Stemple_Logger` | `record($player_id, $event, $meta)` is the canonical insert path (called from both AJAX and server-side). `ajax_log()` is the JS-facing endpoint. Pseudonymization helpers (`compute_visitor_hash`, `compute_network_hash`, `parse_ua`) are private statics. Six forensic query helpers (added v0.8.7) live on the same class. |
| `Stemple_Alerts` | `bootstrap()` registers `stemple_detect_anomalies` cron + schedules it daily at 03:00 site-local. `detect_and_dispatch()` walks all players, runs the three detection helpers, dedups against `stemple_alert_dedup` option, dispatches email + optional webhook on first-time-seen anomalies. |

## Custom post types

### `stemple_player`

A "player" = one video + up to six audio stems + admin/playback settings.

Key post meta (all `_st_*`):

| Meta | Type | Purpose |
|---|---|---|
| `_st_video` | URL | Video file (MP4) |
| `_st_poster` | URL | Poster image shown pre-playback |
| `_st_stems` | Serialized array of `{url, label}` pairs | Audio stems, 1–6 |
| `_st_autoplay` / `_st_loop` / `_st_preload` | Booleans / string | Playback options |
| `_st_persist` / `_st_logging` | Booleans | Per-player toggles |
| `_st_prebuffer` | Float | Buffer floor in seconds (default 1.0) |
| `_st_max_width` | Integer | Render width cap (default 1280) |
| `_st_accent_color` | Hex string | Per-player accent override |
| `_st_access_groups` | Array of group post IDs | Which access groups gate this player |

### `stemple_group`

Restriction container. Key meta:

| Meta | Type | Purpose |
|---|---|---|
| `_st_members` | Array of WordPress user IDs | Who's allowed to view players assigned to this group |

## Database schema

Single table: `{$wpdb->prefix}stemple_logs`.

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AUTO_INCREMENT | |
| `created_at` | DATETIME NOT NULL | Site-local time (via `current_time('mysql')`) |
| `player_id` | VARCHAR(191) NOT NULL | The CPT post ID this event came from (string for legacy reasons; CPT IDs are integers) |
| `event` | VARCHAR(64) NOT NULL | `play`, `pause`, `seek`, `ready`, `ended`, `halt`, `halt_retry`, `online`, `offline`, `solo`, `toggle`, `reset`, `pin`, `access_gated` |
| `meta` | JSON NULL | Event-specific (e.g. `{"t": 12.345}` for play/pause/seek) |
| `user_id` | BIGINT UNSIGNED NULL | WP user ID for auth'd viewers |
| `visitor_hash` | CHAR(64) NULL | SHA-256(salt + IP + UA) for anon visitors |
| `network_hash` | CHAR(64) NULL | SHA-256(salt + IP /24 subnet) — locality probe |
| `browser_family` | VARCHAR(32) NULL | Chrome / Safari / Firefox / Edge / Opera / Other |
| `browser_major` | VARCHAR(16) NULL | Major version only (e.g. `138`) |
| `os_family` | VARCHAR(32) NULL | Windows / macOS / iOS / Android / Linux / Other |

Indexes: PK on `id`; single-column on `player_id` and `created_at`; composite `idx_player_created (player_id, created_at)` and `idx_user_player (user_id, player_id, created_at)`.


## Cron jobs

Three scheduled hooks, all daily:

| Hook | When | Action |
|---|---|---|
| `stemple_prune_logs` | Daily (from activation time) | `Stemple_Logger::prune_old_logs()` — `DELETE` rows older than `retention_days` (default 90) |
| `stemple_rotate_salt` | Daily at midnight server time | `Stemple_Logger::rotate_salt()` — regenerates `stemple_log_salt` option; updates `stemple_log_salt_rotated_at` |
| `stemple_detect_anomalies` (v0.8.7) | Daily at 03:00 site-local | `Stemple_Alerts::run()` — scans yesterday's logs for session sharing / unauthorized access / anomalous seeking; emails + webhooks first-time-seen anomalies |

All three are cleared on plugin deactivation (`register_deactivation_hook` in `stemple.php`) and on uninstall (`uninstall.php`).

## Frontend

The shortcode renders this scaffold:

```html
<div class="stemple" id="..." data-id="..." data-persist="..." data-logging="..." data-prebuffer="...">
  <div class="st-chrome">
    <img class="st-brand" ...>
    <span class="st-chrome-title">...</span>
    <button class="st-help-btn">?</button>
  </div>
  <div class="st-help-modal" hidden>...</div>
  <div class="st-media">
    <video class="st-video" .../>
    <audio class="st-stem" data-stem-index="0" .../>
    <audio class="st-stem" data-stem-index="1" .../>
    ...
  </div>
  <div class="st-dock">
    <div class="st-transport">play • elapsed • scrubber • remaining • pin • fullscreen</div>
    <div class="st-stem-bar">
      <button class="st-toggle">DX</button><input class="st-stem-fader">
      ...
      <button class="st-reset">Reset</button>
    </div>
  </div>
</div>
```

Player JS lifecycle (`assets/dist/stemple.js`):

1. **Init** — find DOM elements, build state, attach listeners, restore from `localStorage` if `persist`.
2. **Prebuffer gate** — on first play and on every seek, wait until every media element reports `readyState >= HAVE_ENOUGH_DATA (4)` AND the buffer-floor seconds are present. Show prebuffer ring + status escalation while waiting. Hard timeout at 60s → halt overlay with Retry. (This is the "sync is holy" gate — never bypass.)
3. **smoothSync** — PI controller per stem: measures drift vs. video on every animation frame, adjusts `playbackRate` to converge. Integrators reset on every `play` event.
4. **Idle hide** — after 3s of no `pointermove`/`pointerdown` on root, add `st-idle` class. CSS fades chrome + dock + cursor. Pin toggle (L key / dock button) suppresses this.
5. **Stem toggle** — mute/unmute crossfade via `rampVolume`. Solo via Shift+digit / Shift+click — uses `e.code` (not `e.key`) for layout-independent digit detection.

Logger emits events via AJAX (`admin-ajax.php?action=stemple_log`, auth'd only) to `Stemple_Logger::ajax_log()`, which delegates to `record()`.

## Access control

`Stemple_Access::gate_page()` hooks `the_content` and runs only on the main loop in the main query (scoped via `in_the_loop() && is_main_query() && get_the_ID() === $gated_post_id` per v0.8.6) — sidebar widgets, related-posts widgets, and oEmbed contexts on the same page don't trigger the gate substitution.

Resolution order in the shortcode handler:

1. Resolve `id` attr or `slug` attr to a `stemple_player` post ID. Slug lookup uses `Stemple_CPT::get_player_id_by_slug()`.
2. Call `Stemple_Access::can_access($player_id, get_current_user_id())`. The check is union: user is allowed if they're a member of *any* assigned group.
3. If `can_access` returns false: logged-out → render the gate card (v0.8.6 in-place) instead of the player; logged-in → `wp_die()` 403.
4. Both denial paths log an `access_gated` event (rate-limited per request so a page with multiple gated players logs one row, not N).

The per-request `can_access` cache (v0.8.4) memoizes group membership lookups so a page rendering multiple players from the same group doesn't query the same `_st_members` meta N times.

## Conventions

- **Class file names** match the class: `class-stemple-<name>.php`. Loaded via the `foreach ([...]) require_once` array in `stemple.php`.
- **Post meta keys** are all `_st_*` (underscore prefix marks them private to WP's admin list views).
- **CSS class names** are all `st-*`.
- **JS** ships as a single IIFE in `assets/dist/stemple.js`, concatenated from `assets/src/{constants,log,helpers,prebuffer,ramp,sync,init}.js` by `bin/build-js.js`. The `dist/` output stays byte-stable.
- **Logging events** use snake_case names (`access_gated`, `halt_retry`).
- **Filters** for site-side tuning are prefixed `stemple_` (e.g. `stemple_session_sharing_threshold`).

## Sync is holy

The `smoothSync` PI controller gains, the `readyState >= HAVE_ENOUGH_DATA` prebuffer threshold, and the no-bypass policy on the gate are **off-limits** without explicit greenlight from the project owner. v0.8.5 explicitly removed the v0.8.3–v0.8.4 "Play anyway" 15-second override; the product contract is "sync within 30 ms of picture" and the gate enforces it. Adding observability (per-stem drift diagnostics in the debug overlay) is fine; loosening the contract is not.

## Where to look first when debugging

- **Sync drift or stutter** → `smoothSync` + `prebufferGate` in `stemple.js`; check the debug overlay (Ctrl+Shift+click the help ? button) for per-stem drift Δ, playbackRate, integrator state.
- **Access gate not firing** → `Stemple_Access::gate_page()` + the `the_content` filter scope check.
- **Logging not landing** → `wp_ajax_stemple_log` action + `Stemple_Logger::ajax_log()` (auth'd only).
- **Cron not running** → `wp_next_scheduled($hook)` + the cron hook registrations in `Stemple_Plugin::__construct()` and `Stemple_Alerts::bootstrap()`.
- **Schema migrations** → `Stemple_Installer::upgrade()` (version-gated early-exit, then idempotent table create + salt ensure + version stamp).
