<?php
/**
 * Stemple – Anomaly alerts.
 *
 * Runs once daily via WP-Cron. Scans yesterday's logs for the three locked
 * security patterns and dispatches email + optional webhook on each first-
 * time-seen anomaly. Dedup state is a single `stemple_alert_dedup`
 * option, pruned to a rolling 14-day window each run.
 *
 * Sync is holy — this file touches no player code, no JS, no schema.
 * Read-only over the logs table + writes a small dedup option + sends
 * notifications. The cron self-disables if logging or alerts are off.
 *
 * @package Stemple
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Stemple_Alerts {

	const CRON_HOOK      = 'stemple_detect_anomalies';
	const DEDUP_OPT      = 'stemple_alert_dedup';
	const DEDUP_TTL_DAYS = 14;

	const TYPE_SESSION_SHARING = 'session_sharing';
	const TYPE_UNAUTHORIZED    = 'unauthorized';
	const TYPE_ANOMALOUS_SEEK  = 'anomalous_seek';

	/* ---------------------------------------------------------- */
	/*  Cron lifecycle                                              */
	/* ---------------------------------------------------------- */

	/**
	 * Register the cron hook + ensure the daily run is scheduled.
	 * Called from Stemple_Plugin's constructor alongside the existing
	 * prune_logs and rotate_salt hooks.
	 *
	 * The 03:00 site-local time picks an off-peak slot that doesn't pile
	 * on top of the midnight salt rotation.
	 */
	public static function bootstrap(): void {
		add_action( self::CRON_HOOK, [ self::class, 'run' ] );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$tz   = wp_timezone();
			$next = new DateTimeImmutable( 'tomorrow 03:00', $tz );
			wp_schedule_event( $next->getTimestamp(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Cron entry point. Static so `add_action` doesn't have to wrangle
	 * an instance — internal state lives in options, not the object.
	 */
	public static function run(): void {
		( new self() )->detect_and_dispatch();
	}

	/* ---------------------------------------------------------- */
	/*  Detection + dispatch                                        */
	/* ---------------------------------------------------------- */

	public function detect_and_dispatch(): void {
		$opts = get_option( Stemple_Plugin::OPT, [] );

		// Hard kill switches — both must be on to scan + dispatch.
		if ( empty( $opts['logging_enabled'] ) ) return;
		if ( empty( $opts['alerts_enabled'] ) )  return;

		// Degenerate config: no channels configured at all → don't even scan.
		// (Writing dedup rows in this state would suppress real alerts later
		// when the admin adds a recipient.)
		$recipients = $this->valid_recipients( $opts['alert_recipients'] ?? [] );
		$webhook    = trim( (string) ( $opts['alert_webhook_url'] ?? '' ) );
		if ( empty( $recipients ) && $webhook === '' ) return;

		$yesterday = $this->yesterday();
		$anomalies = $this->collect_anomalies( $yesterday );
		if ( empty( $anomalies ) ) {
			$this->prune_dedup();
			return;
		}

		$dedup = $this->load_dedup();
		$date  = $yesterday->format( 'Y-m-d' );
		$now   = current_time( 'mysql' );

		foreach ( $anomalies as $a ) {
			$key = $this->dedup_key( $a['type'], $a['player_id'], $a['subject'], $date );
			if ( isset( $dedup[ $key ] ) ) continue;

			$this->dispatch( $a, $yesterday, $recipients, $webhook );
			$dedup[ $key ] = $now;
		}

		$this->prune_dedup( $dedup );
	}

	/**
	 * Walk all players for the per-player detections, then one global pass
	 * for anomalous seeking. Returns a flat list of anomaly records:
	 *
	 *   [ 'type' => string, 'player_id' => int, 'subject' => string,
	 *     'count' => int, 'detail' => array ]
	 *
	 * `subject` is the dedup-stable identifier: user_id for auth'd subjects,
	 * full visitor_hash for anonymous (only anomalous_seeking can produce
	 * anonymous subjects).
	 */
	private function collect_anomalies( DateTimeInterface $on ): array {
		$share_threshold = (int) apply_filters( 'stemple_session_sharing_threshold', 3 );
		$seek_threshold  = (int) apply_filters( 'stemple_anomalous_seek_threshold', 20 );

		$out     = [];
		$players = Stemple_CPT::get_all();

		foreach ( $players as $p ) {
			$pid = (int) $p['id'];

			foreach ( Stemple_Logger::detect_session_sharing( $pid, $share_threshold, $on ) as $row ) {
				$out[] = [
					'type'      => self::TYPE_SESSION_SHARING,
					'player_id' => $pid,
					'subject'   => (string) (int) $row['user_id'],
					'count'     => (int) $row['network_count'],
					'detail'    => $row,
				];
			}

			foreach ( Stemple_Logger::detect_unauthorized_access( $pid, $on ) as $row ) {
				$out[] = [
					'type'      => self::TYPE_UNAUTHORIZED,
					'player_id' => $pid,
					'subject'   => (string) (int) $row['user_id'],
					'count'     => (int) $row['event_count'],
					'detail'    => $row,
				];
			}
		}

		foreach ( Stemple_Logger::detect_anomalous_seeking( $seek_threshold, $on ) as $row ) {
			$subject = ! empty( $row['user_id'] )
				? (string) (int) $row['user_id']
				: (string) ( $row['visitor_hash'] ?? '' );
			if ( $subject === '' ) continue; // no identifier — can't dedup, skip

			$out[] = [
				'type'      => self::TYPE_ANOMALOUS_SEEK,
				'player_id' => (int) $row['player_id'],
				'subject'   => $subject,
				'count'     => (int) $row['seeks_in_minute'],
				'detail'    => $row,
			];
		}

		return $out;
	}

	private function dispatch( array $anomaly, DateTimeInterface $on, array $recipients, string $webhook ): void {
		if ( ! empty( $recipients ) ) {
			$this->send_email( $recipients, $anomaly, $on );
		}
		if ( $webhook !== '' ) {
			$this->send_webhook( $webhook, $anomaly, $on );
		}
	}

	/* ---------------------------------------------------------- */
	/*  Email                                                       */
	/* ---------------------------------------------------------- */

	private function send_email( array $recipients, array $a, DateTimeInterface $on ): void {
		$type_label   = $this->type_label( $a['type'] );
		$player_title = $this->player_title( $a['player_id'] );
		$subject_text = $this->subject_text( $a );
		$count_unit   = $this->count_unit( $a['type'] );

		$subject = sprintf( '[Stemple] Anomaly: %s on %s', $type_label, $player_title );

		// Plain-text body. wp_mail's default content type is text/plain; we
		// don't set HTML headers so plain wins. Keep the body terse and
		// information-dense — admins reading this on phone Mail apps.
		$lines = [
			sprintf( 'An anomaly was detected on %s (site-local).', $on->format( 'Y-m-d' ) ),
			'',
			sprintf( 'Type:    %s', $type_label ),
			sprintf( 'Player:  %s (#%d)', $player_title, $a['player_id'] ),
			sprintf( 'Subject: %s', $subject_text ),
			sprintf( 'Volume:  %d %s', $a['count'], $count_unit ),
			'',
			'Open Logs Explorer (pre-filled — click Run to view results):',
			$this->explorer_url( $a['type'], $a['player_id'], $on ),
			'',
			'— Stemple, automated alert',
		];

		wp_mail( $recipients, $subject, implode( "\n", $lines ) );
	}

	/* ---------------------------------------------------------- */
	/*  Webhook                                                     */
	/* ---------------------------------------------------------- */

	private function send_webhook( string $url, array $a, DateTimeInterface $on ): void {
		$payload = [
			'type'         => $a['type'],
			'player_id'    => $a['player_id'],
			'subject'      => $a['subject'],
			'count'        => $a['count'],
			'detected_at'  => current_time( 'mysql' ),
			'explorer_url' => $this->explorer_url( $a['type'], $a['player_id'], $on ),
		];

		$resp = wp_remote_post( $url, [
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $payload ),
			'timeout' => 5, // seconds — cron is sequential; don't let one slow recipient stall the rest
		] );

		if ( is_wp_error( $resp ) ) {
			error_log( '[Stemple] Anomaly webhook failed: ' . $resp->get_error_message() );
		}
	}

	/* ---------------------------------------------------------- */
	/*  Dedup state                                                 */
	/* ---------------------------------------------------------- */

	/**
	 * Key shape: sha1(type|player_id|subject|date). Hashed so option storage
	 * stays compact; one-way mapping is fine since we never need to invert.
	 */
	private function dedup_key( string $type, int $player_id, string $subject, string $date ): string {
		return sha1( $type . '|' . $player_id . '|' . $subject . '|' . $date );
	}

	private function load_dedup(): array {
		$d = get_option( self::DEDUP_OPT, [] );
		return is_array( $d ) ? $d : [];
	}

	/**
	 * Drop entries older than DEDUP_TTL_DAYS and persist. Called at the end
	 * of every run regardless of whether we dispatched anything, so the
	 * option doesn't grow unbounded on installs that never fire alerts but
	 * accumulated dedup rows in the past.
	 *
	 * If `$dedup` is provided, that array is pruned and saved; otherwise
	 * the option is loaded fresh.
	 */
	private function prune_dedup( ?array $dedup = null ): void {
		$dedup ??= $this->load_dedup();
		if ( empty( $dedup ) ) return;

		$cutoff = strtotime( '-' . self::DEDUP_TTL_DAYS . ' days', strtotime( current_time( 'mysql' ) ) );
		foreach ( $dedup as $k => $ts ) {
			if ( strtotime( (string) $ts ) < $cutoff ) {
				unset( $dedup[ $k ] );
			}
		}
		update_option( self::DEDUP_OPT, $dedup, false ); // autoload=false; this option is touched once/day, not every request
	}

	/* ---------------------------------------------------------- */
	/*  Formatting + utility                                        */
	/* ---------------------------------------------------------- */

	private function yesterday(): DateTimeImmutable {
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '-1 day' );
	}

	/**
	 * @param mixed $raw Whatever the option happens to hold (array of strings
	 *                   ideally; string for legacy single-recipient configs).
	 */
	private function valid_recipients( $raw ): array {
		if ( is_string( $raw ) ) $raw = [ $raw ];
		if ( ! is_array( $raw ) ) return [];
		$emails = array_map( 'sanitize_email', $raw );
		return array_values( array_filter( $emails, fn( $e ) => $e !== '' && is_email( $e ) ) );
	}

	private function type_label( string $type ): string {
		return match ( $type ) {
			self::TYPE_SESSION_SHARING => 'session sharing',
			self::TYPE_UNAUTHORIZED    => 'unauthorized access',
			self::TYPE_ANOMALOUS_SEEK  => 'anomalous seeking',
			default                    => $type,
		};
	}

	private function count_unit( string $type ): string {
		return match ( $type ) {
			self::TYPE_SESSION_SHARING => 'distinct networks',
			self::TYPE_UNAUTHORIZED    => 'events',
			self::TYPE_ANOMALOUS_SEEK  => 'seeks/minute',
			default                    => '',
		};
	}

	private function player_title( int $player_id ): string {
		$post = get_post( $player_id );
		return $post ? $post->post_title : "(player #{$player_id})";
	}

	/**
	 * Human-readable subject for the email body. Auth'd users get name +
	 * email + ID. Anonymous subjects (only from anomalous_seeking) get
	 * a truncated hash — the full hash never appears in the email, since
	 * email content can be archived / forwarded / indexed.
	 */
	private function subject_text( array $a ): string {
		if ( $a['type'] === self::TYPE_ANOMALOUS_SEEK && empty( $a['detail']['user_id'] ) ) {
			$h = (string) ( $a['detail']['visitor_hash'] ?? '' );
			return $h !== '' ? 'anonymous visitor (hash ' . substr( $h, 0, 12 ) . '…)' : '(unknown)';
		}
		$uid = (int) $a['subject'];
		if ( $uid <= 0 ) return $a['subject'];
		$u = get_userdata( $uid );
		if ( ! $u ) return "user #{$uid}";
		return sprintf( '%s <%s> (user #%d)', $u->display_name, $u->user_email, $uid );
	}

	/**
	 * Build a Logs Explorer deep-link. Safe params only — no user_id,
	 * no visitor_hash, no subject info of any kind. Treat the URL as
	 * potentially leakable: anyone who sees the link learns nothing
	 * beyond "an admin was investigating $type on player $pid".
	 *
	 * The Explorer pre-fills the form from these GET params but does
	 * NOT auto-run the query — admin has to click Run, applying their
	 * own manage_options capability gate.
	 */
	private function explorer_url( string $type, int $player_id, DateTimeInterface $on ): string {
		$explorer_type = match ( $type ) {
			self::TYPE_SESSION_SHARING => 'session_sharing',
			self::TYPE_UNAUTHORIZED    => 'unauthorized',
			self::TYPE_ANOMALOUS_SEEK  => 'anomalous_seeking',
			default                    => '',
		};

		$args = [
			'page'          => 'stemple-logs',
			'st_query_type' => $explorer_type,
		];

		// Player context is benign for the two per-player types (player IDs
		// are already part of public-facing [stemple id=N] shortcodes).
		// The seek query is scanned globally; the email body names the
		// player but the link doesn't carry it.
		if ( $type !== self::TYPE_ANOMALOUS_SEEK ) {
			$args['player_id'] = $player_id;
		}
		// Session sharing is the only Explorer query that uses the `on` field.
		if ( $type === self::TYPE_SESSION_SHARING ) {
			$args['on'] = $on->format( 'Y-m-d' );
		}

		return admin_url( 'admin.php?' . http_build_query( $args ) );
	}
}
