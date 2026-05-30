# Admin guide

Practical walkthrough of the four Stemple admin pages. Audience: site administrators configuring Stemple for the first time, or returning to set up a new player / access group / alert.

For developers wanting to extend the plugin, see [`ARCHITECTURE.md`](ARCHITECTURE.md). Stemple is licensed GPL v2 or later — see the [`LICENSE`](../stemple/LICENSE) file.

## 1. Players

**Stemple → Players** lists every player you've configured. Each player is one client review or delivery: a single video file synced to up to six audio stems.

### Creating a new player

Click **Add New**. Required:

- **Title** — internal identifier; appears in the chrome bar when the player renders.
- **Video (MP4)** — URL to the video file. The **Browse** button opens the WordPress Media Library; uploads land in `wp-content/uploads/`. MP4 with H.264 video + AAC audio is the most compatible across browsers.
- **Poster image** — shown before playback begins. Same Browse flow.
- **Audio stems** — up to six. Each stem has a URL (Browse from Media Library) and a short label (e.g. `DX`, `MX`, `FX`). The labels become the toggle button text in the player dock.

Optional, under **Appearance**:

- **Accent color override** — overrides the global accent color (Settings → Appearance) for this player only. Leave blank to inherit. Click the colored swatch to open the WordPress color picker.
- **Max width (px)** — caps the player's rendered width. Default 1280 px (clean 720p display size for 1080p sources). Range 320–4096. The player still shrinks on narrower viewports and centers in wider containers.

Optional, under **Access**:

- **Access groups** — checkbox list of any groups you've created (see section 2). Empty = publicly accessible. One or more checked = restricted; logged-out visitors see the in-place login gate (v0.8.6), logged-in non-members see a 403.

Optional, under **Playback Options**:

- **Autoplay** — start playback as soon as the page loads (subject to browser autoplay policies; usually requires a prior user gesture).
- **Loop** — restart playback at the end.
- **Preload** — `metadata` (default; just enough to know duration), `auto` (browser decides), or `none`. Stems always preload `auto` regardless (since v0.8.5).
- **Persist UI state** — remember mute/solo/volume + pin state in the visitor's browser (`localStorage`). Default on.
- **Logging** — emit per-event log rows for this player (subject to the global Settings → Logging toggle). Default on.
- **Buffer floor (seconds)** — minimum forward buffer required before playback starts. Default 1.0. Raise only if you see stutter on first play; the browser's own readiness signal is the primary gate and this is a defensive floor.

### Using a player on a page

Save the player. The list view shows a `[stemple id="N"]` shortcode for each one — copy it into any post, page, or Gutenberg HTML block. Slug-based syntax also works: `[stemple slug="my-player-slug"]`.

Override attributes inline if needed:

- `[stemple id="N" max_width="960"]` — override the per-player max width
- `[stemple id="N" accent="#ff5500"]` — override the accent color
- `[stemple id="N" prebuffer="2.5"]` — override the buffer floor

Inline attributes win over the CPT settings, which win over the global Settings, which win over the CSS defaults.

### Duplicating a player

The Duplicate link in the row actions copies all settings + stems to a new draft titled `Copy of [original]`. Useful for cut-N variants where only the video file changes.

## 2. Access Groups

**Stemple → Access Groups** controls who can view restricted players.

### Creating a group

Click **Add New**. Give it a name (e.g. `Nordic Edit Suite`, `Project Falcon`). Then check the WordPress users who should have access — the form lists every registered WP user with display name + email.

Save the group. It now appears in the Access Groups checkbox list when editing any player.

### How access works

- **Public player** (no groups assigned) — anyone can view, including logged-out visitors.
- **Restricted player** (one or more groups assigned) — only WP users who are members of *at least one* assigned group can view. The check is union-based, not intersection.
- **Logged-out visitor on a restricted player** — sees the in-place branded gate card with a login form (v0.8.6). After login, they're redirected back to the player page.
- **Logged-in non-member** — sees a `wp_die()` 403 page. No redirect loop.

Both denial paths emit an `access_gated` event to the logs table (subject to logging being enabled).

### Removing a member or group

Unchecking a user from a group removes their access immediately on next page load — Stemple doesn't cache per-request access decisions across requests. Deleting an entire group removes its assignment from every player it was attached to.

## 3. Settings

**Stemple → Settings** controls global defaults and the logging subsystem.

### Appearance

- **Accent color** — used wherever the player surfaces its brand color (buttons, scrubber, focus ring, lit-state toggles). Per-player override available in the Player editor. Default `#F1CA3C`.
- **Support URL** — surfaces as a "Support" link in the player's help modal footer. Leave blank to hide the link.

### Logging

- **Enable logging** — global on/off switch. Off by default since v0.8.4.
- **Log retention (days)** — pruned automatically by a daily WP-Cron. Default 90.
- **Salt last rotated** — read-only timestamp of the last salt rotation. The hashing salt rotates daily at midnight server time, bounding pseudonymous tracking to a 24-hour window.

Below the form, a bulk **Logs / CSV Export** lets you download every row for one player ID. For targeted forensic queries (distinct viewers, unauthorized access, anomalous seeking, etc.) use the Logs Explorer page instead.

### Anomaly Alerts (v0.8.7)

- **Enable alerts** — toggles the daily detection cron. Default on, but the cron self-disables if global logging is off.
- **Email recipients** — one address per line. Seeded with the WordPress admin email on first install; freely editable thereafter (the admin email can be removed; additional addresses can be added). Empty list = no email dispatch (legitimate for webhook-only deployments).
- **Webhook URL** — optional. If set, each anomaly POSTs JSON `{ type, player_id, subject, count, detected_at, explorer_url }` to that endpoint. Generic payload — provider-specific dialects (Slack, Discord, Teams) need a translator like Zapier / Make.com / n8n / a custom handler in front.

## 4. Logs Explorer

**Stemple → Logs** (v0.8.7) runs targeted forensic queries over the privacy-compliant log table without writing SQL.

### Filters at the top

- **Query** — dropdown picking one of six query types.
- **Player** — restrict the query to a single player (required for five of the six queries; ignored for *Anomalous seeking* which is global).
- **Date range** (since / until) — used by *Distinct viewers* and *Concurrency window*. Defaults to the last 7 days.
- **On date** — single day, used by *Session sharing*. Defaults to today.
- **User ID** — used only by *User engagement timeline*. Look up user IDs via the WordPress **Users** admin page.
- **Thresholds** — *Session-sharing networks/day* (default 3) and *Anomalous seeks/minute* (default 20).

### Query types

| Query | What it shows |
|---|---|
| **Distinct viewers in date range** | Every (user_id, visitor_hash) pair that hit the player in the window, with first/last seen + total event count. Mixes authenticated and anonymous viewers. |
| **User engagement timeline** | Chronological playback events (play, pause, seek, ready, ended) for one authenticated user on one player. |
| **Concurrency window (count of distinct viewers)** | How many distinct viewers were *playing* (event = `play`) during the window. Single integer result. |
| **Unauthorized access** | Authenticated users who hit a restricted player without being in any of its access groups. Empty for properly-gated players. |
| **Session sharing (N+ networks/day)** | Authenticated users seen from N or more distinct /24 subnets on the chosen day. Default N=3; raise to reduce noise from mobile-roaming users. |
| **Anomalous seeking (seek bursts > N/minute)** | (Player, viewer) pairs exceeding N seeks within a single calendar minute — typically suggests screen-recording behavior. Default N=20 (one seek every ~3 seconds sustained). |

### Results + export

Click **Run query** to render results as a server-rendered table. Hashes display truncated to a 12-character prefix (full value in the cell's `title` attribute on hover). User IDs link to the WP user edit page; player IDs link to the Stemple player editor.

Click **Download CSV** to stream the same query result to a CSV file with the full untruncated values.

### Email deep-links

Anomaly alert emails contain a deep-link back to the Logs Explorer with the query type + player + date pre-filled. The form is populated but **not auto-run** — click **Run query** to see results. User IDs and visitor hashes are never included in the URL (treated as potentially leakable), so the email body carries the subject context for the admin to scan for.

## Common workflows

- **First-time setup**: create one Access Group with your team → add yourself + clients → create a Player with video + stems → assign the group → enable Logging in Settings → enable Anomaly Alerts → paste the shortcode into a private WordPress page.
- **Per-cut review**: duplicate an existing player → swap video + stem URLs to the new cut → reuse the same access group → ship the new page URL.
- **Investigating a suspected leak**: Logs Explorer → *Session sharing* on the player in question → review the offending user_id's network count → cross-reference *User engagement timeline* for that user_id to see their session pattern.

## Common gotchas

- **Stems out of sync** — almost always a re-encode issue. Re-export stems from your DAW at exactly the same sample rate and length as the video's audio track. Stemple holds ±30 ms via the prebuffer gate + PI controller, but it can't compensate for stems that started at different timeline positions.
- **"Connection issue" message during playback** — slow or unstable network. The halt overlay's 60-second timeout is intentional. Raise the per-player buffer floor in Playback Options if the timeout fires too readily on your hosting.
- **Email alerts not arriving** — check `wp_mail` is configured (many hosts require SMTP plugin for outbound mail). Test via a one-off `wp_mail()` call in `wp eval`. Webhook dispatch is independent and unaffected.
- **Per-player accent override doesn't show** — check the global Settings color hasn't been left blank; the player needs *some* color to fall back to.
