=== Stemple ===
Contributors: stanvandenbaar
Tags: video, audio, player, review, stems
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync-locked review player: one video plus up to six switchable audio stems, held in tight sync. Built for film, TV, and audio client review.

== Description ==

Stemple plays one video alongside up to six audio stems (dialogue, music, effects, …) and keeps them locked in sync within ~30 ms of picture. Reviewers toggle stems on and off, solo them, and ride per-stem faders while playback continues — exploring a soundtrack's layers without any technical knowledge.

It's built for client review in film, TV, and audio post-production: deliver an explorable mix instead of a stack of static files.

**Sync is the contract.** Stemple uses an all-or-nothing prebuffer gate — if any track can't sustain playback, everything pauses rather than drift out of sync. A per-stem controller continuously corrects drift; on genuine network trouble the player shows a halt overlay with a Retry button instead of playing broken.

= Features =

* One video + up to six audio stems, locked in sync
* Per-stem mute / solo (click, Shift-click) and volume faders
* Clean video frame — controls never overlay the picture; auto-hide on idle in fullscreen
* Keyboard shortcuts: Space, arrows (seek), F (fullscreen), L (pin controls), 1–6 (toggle stems), Shift+1–6 (solo)
* Access groups — restrict players to named groups of WordPress users, with an in-place branded login gate
* Privacy-compliant, opt-in event logging (pseudonymized — no raw IP or user-agent stored; daily-rotating hashes)
* Logs Explorer with six forensic queries and CSV export
* Opt-in anomaly alerts (session sharing, unauthorized access, anomalous seeking) via email or webhook
* No third-party requests — no external fonts, no phone-home

== Installation ==

1. Upload the `stemple` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate **Stemple** through the **Plugins** menu in WordPress.
3. Go to **Stemple → Players → Add New**, set a video and audio stems, and copy the generated `[stemple id="…"]` shortcode into any page or post.

= Requirements =

* WordPress 6.4 or later
* PHP 8.1 or later
* Sustained bandwidth roughly equal to the sum of all track bitrates (tested floor ~5 Mbps for 1080p + 3–6 stems)

== Frequently Asked Questions ==

= Does it stream from the WordPress Media Library? =

Yes. Same-origin media (the Media Library) works with no extra configuration. CDN/cloud-hosted media needs CORS headers (`Access-Control-Allow-Origin`, `Accept-Ranges: bytes`).

= What happens on a slow connection? =

Playback won't start until every track has enough buffer, and it pauses if any track stalls — desync is never shown. After 60 seconds of failure the player shows a "connection too slow" halt overlay with a Retry button.

= Does Stemple track visitors? =

Only if you enable logging (it's off by default). When on, it stores no raw IP or user-agent — only daily-rotating pseudonymous hashes that can't be linked across days, plus coarse browser/OS buckets. There are no third-party requests.

= How many stems can a player have? =

Up to six audio stems per video.

== Screenshots ==

1. The player: clean video frame with the stem dock below.
2. Stems soloed and faders mid-mix.
3. Fullscreen with controls auto-hidden.
4. The Players admin editor.
5. The Logs Explorer.

== Changelog ==

= 1.0.0 =
First stable public release: sync-locked multi-stem player, access groups, privacy-compliant logging with a Logs Explorer, opt-in anomaly alerts, and a dependency-free build. See CHANGELOG.md for the full history.
