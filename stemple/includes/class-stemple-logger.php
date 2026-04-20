<?php
if (!defined('ABSPATH')) { exit; }

class Stemple_Logger {
	/** @var Stemple_Plugin */
	private $core;

	public function __construct($core){ $this->core = $core; }

	/* ---------------------------------------------------------- */
	/*  AJAX log endpoint (authenticated only as of v0.8.4)        */
	/* ---------------------------------------------------------- */

	public function ajax_log(){
		check_ajax_referer('stemple_log', 'nonce');
		$opts = get_option(Stemple_Plugin::OPT, []);
		if (empty($opts['logging_enabled'])) wp_send_json_success(['skipped' => true]);

		$player = sanitize_text_field($_POST['player'] ?? '');
		$event  = sanitize_text_field($_POST['event']  ?? '');
		$meta   = wp_unslash($_POST['meta'] ?? '');
		if (!$player || !$event) wp_send_json_error(['err' => 'bad_args'], 400);

		$ok = self::record((int) $player, $event, $meta);
		if ($ok) wp_send_json_success(['ok' => true]);
		wp_send_json_error(['err' => 'insert_failed'], 500);
	}

	/**
	 * Insert a log row directly. Shared between the JS-driven `ajax_log()` path
	 * and any server-side caller (e.g. `Stemple_Access::gate_page()` for
	 * `access_gated` events). Respects the same logging_enabled toggle and the
	 * v0.8.4 Tier 3+ pseudonymization rules used by the AJAX path.
	 *
	 * @param int          $player_id  Player CPT ID this event belongs to.
	 * @param string       $event      Event name (e.g. 'access_gated', 'play').
	 * @param string|array $meta       Optional metadata. Array → wp_json_encode'd.
	 * @return bool                    True on insert success, false otherwise.
	 */
	public static function record(int $player_id, string $event, $meta = ''): bool {
		$opts = get_option(Stemple_Plugin::OPT, []);
		if (empty($opts['logging_enabled'])) return false;
		if (!$player_id || !$event) return false;

		// Array → JSON. String passes through. Anything else → empty string.
		// The AJAX path delivers pre-stringified JSON; PHP-side callers can
		// pass an associative array and have it encoded here.
		if (is_array($meta)) $meta = wp_json_encode($meta);
		if (!is_string($meta)) $meta = '';

		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;

		$user_id = get_current_user_id() ?: null;
		$ip      = $_SERVER['REMOTE_ADDR']     ?? '';
		$ua_raw  = $_SERVER['HTTP_USER_AGENT'] ?? '';

		// Auth'd: log user_id, skip visitor_hash (we know who they are).
		// Anonymous: visitor_hash carries pseudonymous identity. Either way,
		// network_hash captures coarse locality for session-sharing detection.
		// Read the salt once here — record() is the hottest path in the plugin
		// (every play/pause/seek/toggle), and both hash helpers used to fetch
		// the same option independently. Passing it down keeps each helper's
		// null-on-missing-salt behavior while halving the option reads.
		$salt         = get_option('stemple_log_salt');
		$visitor_hash = $user_id ? null : self::compute_visitor_hash($ip, $ua_raw, $salt);
		$network_hash = self::compute_network_hash($ip, $salt);
		$ua_parsed    = self::parse_ua($ua_raw);

		$inserted = $wpdb->insert($table, [
			'created_at'     => current_time('mysql'),
			'player_id'      => $player_id,
			'event'          => $event,
			'meta'           => $meta,
			'user_id'        => $user_id,
			'visitor_hash'   => $visitor_hash,
			'network_hash'   => $network_hash,
			'browser_family' => $ua_parsed['browser_family'],
			'browser_major'  => $ua_parsed['browser_major'],
			'os_family'      => $ua_parsed['os_family'],
			// No raw IP or user-agent is stored — only pseudonymized hashes and
			// coarse browser/OS buckets (see the schema in class-stemple-installer.php).
		], ['%s','%d','%s','%s','%d','%s','%s','%s','%s','%s']);

		return $inserted !== false;
	}

	/* ---------------------------------------------------------- */
	/*  Cron: prune + salt rotation                                */
	/* ---------------------------------------------------------- */

	public function prune_old_logs(){
		$opts = get_option(Stemple_Plugin::OPT, []);
		$days = max(1, intval($opts['retention_days'] ?? 90));
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$wpdb->query($wpdb->prepare(
			"DELETE FROM $table WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
			$days
		));
	}

	/**
	 * Daily-rotated salt for visitor_hash + network_hash. Once the salt rotates,
	 * yesterday's hashes can no longer be linked to today's — pseudonymous tracking
	 * is bounded to a 24h window by design (Plausible/Fathom posture).
	 */
	public static function rotate_salt(){
		update_option('stemple_log_salt', wp_generate_password(64, true, true));
		update_option('stemple_log_salt_rotated_at', current_time('mysql'));
	}

	/* ---------------------------------------------------------- */
	/*  Pseudonymization helpers                                   */
	/* ---------------------------------------------------------- */

	private static function compute_visitor_hash(string $ip, string $ua, ?string $salt): ?string {
		if (!$ip || !$salt) return null;
		return hash('sha256', $salt . '|' . $ip . '|' . $ua);
	}

	/**
	 * Hash a coarse subnet (IPv4 /24, IPv6 /48) so multiple devices on the same
	 * residential ISP share one network_hash. Detects "user_id seen from N
	 * different networks today" without retaining per-device IP.
	 */
	private static function compute_network_hash(string $ip, ?string $salt): ?string {
		if (!$ip || !$salt) return null;

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$parts  = explode('.', $ip);
			$subnet = $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0';
		} elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$bin    = inet_pton($ip);
			$subnet = inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
		} else {
			return null;
		}
		// 'net' infix prevents domain collision with visitor_hash even if
		// $subnet happened to equal an (ip, ua) pair.
		return hash('sha256', $salt . '|net|' . $subnet);
	}

	/**
	 * Reduce a raw UA string to coarse buckets (Chrome / Safari / Firefox / Edge / Opera / Other,
	 * + numeric major version + Windows / macOS / iOS / Android / Linux / Other). Browser
	 * minor / patch / build are deliberately discarded.
	 */
	private static function parse_ua(string $ua): array {
		if (!$ua) return ['browser_family' => 'Other', 'browser_major' => '', 'os_family' => 'Other'];

		// Order matters: Edge / OPR before Chrome (those UAs all contain "Chrome").
		$browser_family = 'Other'; $browser_major = '';
		if      (preg_match('/Edg\/(\d+)/', $ua, $m))                       { $browser_family = 'Edge';    $browser_major = $m[1]; }
		elseif  (preg_match('/OPR\/(\d+)/', $ua, $m))                       { $browser_family = 'Opera';   $browser_major = $m[1]; }
		elseif  (preg_match('/Firefox\/(\d+)/', $ua, $m))                   { $browser_family = 'Firefox'; $browser_major = $m[1]; }
		elseif  (preg_match('/Chrome\/(\d+)/', $ua, $m))                    { $browser_family = 'Chrome';  $browser_major = $m[1]; }
		elseif  (preg_match('/Version\/(\d+).*Safari/', $ua, $m))           { $browser_family = 'Safari';  $browser_major = $m[1]; }

		$os_family = 'Other';
		if      (strpos($ua, 'Windows') !== false)                                       $os_family = 'Windows';
		elseif  (strpos($ua, 'iPhone')  !== false || strpos($ua, 'iPad') !== false)      $os_family = 'iOS';
		elseif  (strpos($ua, 'Android') !== false)                                       $os_family = 'Android';
		elseif  (strpos($ua, 'Mac OS X') !== false)                                      $os_family = 'macOS';
		elseif  (strpos($ua, 'Linux') !== false)                                         $os_family = 'Linux';

		return compact('browser_family', 'browser_major', 'os_family');
	}

	/* ---------------------------------------------------------- */
	/*  Forensic query helpers (v0.8.7)                            */
	/* ---------------------------------------------------------- */
	//
	// Six reusable read-only queries — no side effects. The Logs Explorer
	// admin page and the anomaly-detection cron both consume these.
	//
	// DateTimeInterface arguments are interpreted as site-local wall-clock
	// time, matching the DATETIME column's storage convention (set via
	// current_time('mysql') on every insert). Callers passing UTC datetimes
	// will see boundary mismatches near midnight in non-UTC time zones.

	/**
	 * Distinct viewers (auth'd + anonymous) of a player in a date range.
	 *
	 * Auth'd viewers are keyed by user_id; anonymous by visitor_hash (daily-
	 * rotating pseudonym, so the same anonymous person appears as a different
	 * viewer across day boundaries by design). One row per
	 * (user_id, visitor_hash) pair.
	 *
	 * @param int               $player_id  Player CPT post ID.
	 * @param DateTimeInterface $since      Lower bound, inclusive (site-local).
	 * @param DateTimeInterface $until      Upper bound, inclusive (site-local).
	 * @return array<int, array{user_id:?int, visitor_hash:?string, first_seen:string, last_seen:string, event_count:int}>
	 */
	public static function find_distinct_viewers(int $player_id, DateTimeInterface $since, DateTimeInterface $until): array {
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT user_id, visitor_hash,
			        MIN(created_at) AS first_seen,
			        MAX(created_at) AS last_seen,
			        COUNT(*) AS event_count
			 FROM `$table`
			 WHERE player_id = %d
			   AND created_at >= %s
			   AND created_at <= %s
			 GROUP BY user_id, visitor_hash
			 ORDER BY first_seen DESC",
			$player_id,
			$since->format('Y-m-d H:i:s'),
			$until->format('Y-m-d H:i:s')
		), ARRAY_A);
		return $rows ?: [];
	}

	/**
	 * Full playback timeline for one authenticated user on one player.
	 *
	 * Filtered to playback-relevant events so noise (e.g. access_gated, ready)
	 * doesn't drown the timeline. Callers wanting the full event stream should
	 * query the table directly — this helper exists for the engagement view in
	 * the Logs Explorer.
	 *
	 * @return array<int, array{created_at:string, event:string, meta:?string}>
	 */
	public static function user_engagement(int $user_id, int $player_id): array {
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT created_at, event, meta
			 FROM `$table`
			 WHERE user_id = %d AND player_id = %d
			   AND event IN ('play', 'pause', 'seek', 'ready', 'ended')
			 ORDER BY created_at ASC",
			$user_id, $player_id
		), ARRAY_A);
		return $rows ?: [];
	}

	/**
	 * Distinct-viewer count (concurrency probe) for a player within a window.
	 *
	 * Counts only 'play' events so we measure who actually started playback,
	 * not who merely loaded the page. COALESCE(user_id, visitor_hash) unifies
	 * the auth and anonymous identity keys — MySQL coerces the BIGINT and
	 * CHAR(64) columns to a common type for the COUNT DISTINCT comparison.
	 *
	 * @return int  Count of distinct viewers (0 if none).
	 */
	public static function concurrency_window(int $player_id, DateTimeInterface $start, DateTimeInterface $end): int {
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$count = $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(DISTINCT COALESCE(user_id, visitor_hash))
			 FROM `$table`
			 WHERE player_id = %d
			   AND created_at >= %s
			   AND created_at <= %s
			   AND event = 'play'",
			$player_id,
			$start->format('Y-m-d H:i:s'),
			$end->format('Y-m-d H:i:s')
		));
		return (int) ($count ?? 0);
	}

	/**
	 * Auth'd users who accessed a player but aren't in any of its access
	 * groups. Returns [] for a public player (no `_st_access_groups`) since
	 * "unauthorized" has no meaning without restriction.
	 *
	 * Group membership lives in post meta (`_st_access_groups` on the player,
	 * `_st_members` on each group), so the auth-list intersection runs in PHP
	 * after the DB returns the candidate user_ids. Mirrors the data shape
	 * Stemple_Access::can_access() walks.
	 *
	 * @param DateTimeInterface|null $on  If non-null, scope to events on that
	 *                                    calendar day (site-local). Null = all-time.
	 * @return array<int, array{user_id:int, event_count:int, distinct_networks:int, first_seen:string, last_seen:string}>
	 */
	public static function detect_unauthorized_access(int $player_id, ?DateTimeInterface $on = null): array {
		$groups = array_filter(array_map('intval', get_post_meta($player_id, '_st_access_groups', true) ?: []));
		if (empty($groups)) return []; // Public player → nothing to flag

		$authorized = [];
		foreach ($groups as $group_id) {
			$members = array_filter(array_map('intval', get_post_meta($group_id, '_st_members', true) ?: []));
			foreach ($members as $uid) {
				$authorized[$uid] = true;
			}
		}

		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;

		if ($on) {
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT user_id,
				        COUNT(*) AS event_count,
				        COUNT(DISTINCT network_hash) AS distinct_networks,
				        MIN(created_at) AS first_seen,
				        MAX(created_at) AS last_seen
				 FROM `$table`
				 WHERE player_id = %d AND user_id IS NOT NULL
				   AND DATE(created_at) = %s
				 GROUP BY user_id",
				$player_id, $on->format('Y-m-d')
			), ARRAY_A);
		} else {
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT user_id,
				        COUNT(*) AS event_count,
				        COUNT(DISTINCT network_hash) AS distinct_networks,
				        MIN(created_at) AS first_seen,
				        MAX(created_at) AS last_seen
				 FROM `$table`
				 WHERE player_id = %d AND user_id IS NOT NULL
				 GROUP BY user_id",
				$player_id
			), ARRAY_A);
		}
		if (!$rows) return [];

		return array_values(array_filter(
			$rows,
			fn($r) => ! isset($authorized[(int) $r['user_id']])
		));
	}

	/**
	 * Auth'd users seen from `$threshold`+ distinct /24 subnets on a single
	 * day — signal of credential sharing or VPN-hopping. Default 3 covers
	 * home + studio + mobile cellular as the legit ceiling; tighter callers
	 * can lower, looser callers can raise.
	 *
	 * @param DateTimeInterface|null $on  Day to inspect; null = today (site-local).
	 * @return array<int, array{user_id:int, network_count:int, event_count:int}>
	 */
	public static function detect_session_sharing(int $player_id, int $threshold = 3, ?DateTimeInterface $on = null): array {
		$threshold = max(1, $threshold);
		$date      = $on ? $on->format('Y-m-d') : current_time('Y-m-d');
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$rows  = $wpdb->get_results($wpdb->prepare(
			"SELECT user_id,
			        COUNT(DISTINCT network_hash) AS network_count,
			        COUNT(*) AS event_count
			 FROM `$table`
			 WHERE player_id = %d
			   AND user_id IS NOT NULL
			   AND DATE(created_at) = %s
			 GROUP BY user_id
			 HAVING network_count >= %d
			 ORDER BY network_count DESC",
			$player_id, $date, $threshold
		), ARRAY_A);
		return $rows ?: [];
	}

	/**
	 * Seek bursts: any (player, viewer) pair exceeding `$threshold` seeks
	 * within a single calendar minute. Default 20 = one seek every ~3 seconds
	 * sustained for a minute, excessive even for review-context scrubbing.
	 *
	 * Group key includes visitor_hash so anonymous viewers don't all collapse
	 * onto a single user_id=NULL bucket. The minute bucket is calendar-aligned
	 * via FLOOR(UNIX_TIMESTAMP / 60); a burst straddling a minute boundary
	 * will show up as two smaller buckets rather than one large one. Good
	 * enough for the daily-cron use case.
	 *
	 * @param DateTimeInterface|null $on  If non-null, scope to seeks on that
	 *                                    calendar day (site-local). Null = all-time.
	 * @return array<int, array{player_id:int, user_id:?int, visitor_hash:?string, seeks_in_minute:int, window_start:string}>
	 */
	public static function detect_anomalous_seeking(int $threshold = 20, ?DateTimeInterface $on = null): array {
		$threshold = max(1, $threshold);
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		if ($on) {
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT player_id,
				        user_id,
				        visitor_hash,
				        COUNT(*) AS seeks_in_minute,
				        MIN(created_at) AS window_start
				 FROM `$table`
				 WHERE event = 'seek'
				   AND DATE(created_at) = %s
				 GROUP BY player_id, user_id, visitor_hash, FLOOR(UNIX_TIMESTAMP(created_at) / 60)
				 HAVING seeks_in_minute > %d
				 ORDER BY seeks_in_minute DESC",
				$on->format('Y-m-d'), $threshold
			), ARRAY_A);
		} else {
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT player_id,
				        user_id,
				        visitor_hash,
				        COUNT(*) AS seeks_in_minute,
				        MIN(created_at) AS window_start
				 FROM `$table`
				 WHERE event = 'seek'
				 GROUP BY player_id, user_id, visitor_hash, FLOOR(UNIX_TIMESTAMP(created_at) / 60)
				 HAVING seeks_in_minute > %d
				 ORDER BY seeks_in_minute DESC",
				$threshold
			), ARRAY_A);
		}
		return $rows ?: [];
	}
}
