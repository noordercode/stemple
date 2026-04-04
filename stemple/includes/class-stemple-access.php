<?php
/**
 * Stemple – Access Groups: named groups of WP users assigned to players.
 *
 * @package Stemple
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Stemple_Access {

	const GROUP_TYPE = 'stemple_group';

	/**
	 * Set when gate_page() decides a logged-out visitor must see the gate.
	 * Stores the queried post ID so `the_content` filter can scope its swap
	 * to that exact post and ignore widget / secondary-loop content.
	 *
	 * @var int|null
	 */
	private ?int $gated_post_id = null;

	/** @var bool  Per-request flag: prevents double-logging access_gated when
	 *             multiple players on a page are all denied. */
	private bool $gate_logged = false;

	/* ---------------------------------------------------------- */
	/*  Bootstrap                                                  */
	/* ---------------------------------------------------------- */

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'gate_page' ] );
	}

	/* ---------------------------------------------------------- */
	/*  Page-level gate                                            */
	/* ---------------------------------------------------------- */

	/**
	 * On singular pages containing a [stemple id=N] OR [stemple slug="x"]
	 * shortcode, check access for every restricted player.
	 *
	 *   • Logged-in denial → wp_die(403). No redirect loop possible since the
	 *     user is already authenticated; they just aren't in the right group.
	 *
	 *   • Logged-out denial → render an in-place gate (login + register +
	 *     lost-password) via `the_content` filter, instead of redirecting to
	 *     bare wp-login.php. The visitor keeps page context (theme chrome,
	 *     post title) and gets a register option when site allows it.
	 *
	 * Both denial paths log an `access_gated` event for product signal
	 * ("how many denied per player"), reusing the v0.8.4 pseudonymization.
	 */
	public function gate_page(): void {
		if ( ! is_singular() ) return;

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) return;
		if ( ! has_shortcode( $post->post_content, 'stemple' ) ) return;

		// Extract player references from shortcode tags — both `id=N` and `slug="x"`.
		preg_match_all(
			'/\[stemple[^\]]*\b(id|slug)=["\']?([a-zA-Z0-9_\-]+)["\']?/i',
			$post->post_content,
			$matches,
			PREG_SET_ORDER
		);

		$player_ids = [];
		foreach ( $matches as $m ) {
			$key = strtolower( $m[1] );
			$val = $m[2];
			if ( $key === 'id' && is_numeric( $val ) ) {
				$player_ids[] = (int) $val;
			} elseif ( $key === 'slug' ) {
				$resolved = Stemple_CPT::get_player_id_by_slug( $val );
				if ( $resolved ) $player_ids[] = $resolved;
			}
		}
		$player_ids = array_values( array_unique( array_filter( $player_ids ) ) );

		if ( empty( $player_ids ) ) return;

		$user_id = get_current_user_id();

		foreach ( $player_ids as $pid ) {
			if ( ! $this->can_access( $pid, $user_id ) ) {
				$this->log_gate_event( $pid, $post->ID );

				if ( is_user_logged_in() ) {
					wp_die( esc_html__( "You don't have access to this content.", 'stemple' ), 403 );
				}

				// Logged-out: swap content, don't redirect. Cache plugins must
				// skip this response — see DONOTCACHEPAGE / nocache_headers below.
				$this->gated_post_id = $post->ID;
				$this->bust_cache();
				add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_gate_assets' ] );
				// Priority 1 runs before wpautop (10), oEmbed, do_shortcode —
				// ensures the [stemple] shortcode never executes for a
				// denied user. CSS auto-enqueue is wired via
				// enqueue_gate_assets() instead since the shortcode never
				// runs to trigger its own enqueue path.
				add_filter( 'the_content', [ $this, 'render_gate' ], 1 );
				return; // Don't process more players; we've decided to gate.
			}
		}
	}

	/**
	 * Log an access_gated event once per request, regardless of how many
	 * gated players are on the page. Per-request rate limit prevents log
	 * spam from many-player pages; cross-request rate limiting is a future
	 * concern.
	 */
	private function log_gate_event( int $player_id, int $post_id ): void {
		if ( $this->gate_logged ) return;
		$this->gate_logged = true;

		// Failure to log must not break the gate. Logger::record() returns
		// false when logging is disabled or the insert fails — both are
		// non-fatal here.
		Stemple_Logger::record( $player_id, 'access_gated', [
			'post_id'           => $post_id,
			'registration_open' => (bool) get_option( 'users_can_register' ),
		] );
	}

	/**
	 * Tell caching plugins (W3 Total Cache, WP Rocket, WP Super Cache, etc.)
	 * not to cache this response. Without this, a cached gate page could be
	 * served to a user who DOES have access on a subsequent request, or vice
	 * versa.
	 */
	private function bust_cache(): void {
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
	}

	/**
	 * The shortcode normally auto-enqueues `stemple.css` when it renders.
	 * For a gated page the shortcode never runs (we replace `the_content`
	 * before do_shortcode at priority 11), so wire the same enqueue here.
	 */
	public function enqueue_gate_assets(): void {
		$base = plugin_dir_url( dirname( __FILE__ ) );
		wp_enqueue_style( 'stemple-css', $base . 'assets/dist/stemple.css', [], Stemple_Plugin::VER );
	}

	/**
	 * `the_content` filter callback. Swaps the post body for the gate card
	 * — but ONLY for the gated post in the main loop, leaving sidebar
	 * widgets / related-posts / archive teasers / oEmbed contexts alone.
	 *
	 * @param  string $content  The post's filtered content.
	 * @return string
	 */
	public function render_gate( string $content ): string {
		// Scope: only swap the gated post's main-loop content. Without this
		// guard, any widget or secondary loop calling `the_content()` would
		// receive the gate HTML in place of its intended content.
		if ( $this->gated_post_id === null ) return $content;
		if ( ! in_the_loop() ) return $content;
		if ( ! is_main_query() ) return $content;
		if ( get_the_ID() !== $this->gated_post_id ) return $content;

		$permalink         = get_permalink( $this->gated_post_id );
		$registration_open = (bool) get_option( 'users_can_register' );

		ob_start();
		?>
		<div class="st-gate">
			<div class="st-gate-card">
				<h2 class="st-gate-title"><?php echo esc_html__( 'Sign in to view this content', 'stemple' ); ?></h2>
				<p class="st-gate-desc"><?php echo esc_html__( 'This content requires access. Sign in to continue.', 'stemple' ); ?></p>

				<?php
				wp_login_form( [
					'redirect'       => $permalink,
					'echo'           => true,
					'label_username' => __( 'Username or email', 'stemple' ),
					'label_password' => __( 'Password', 'stemple' ),
					'label_log_in'   => __( 'Sign in', 'stemple' ),
					'label_remember' => __( 'Remember me', 'stemple' ),
				] );
				?>

				<div class="st-gate-links">
					<?php if ( $registration_open ) : ?>
						<a class="st-gate-register" href="<?php echo esc_url( add_query_arg( 'redirect_to', $permalink, wp_registration_url() ) ); ?>">
							<?php echo esc_html__( 'Register', 'stemple' ); ?>
						</a>
					<?php endif; ?>
					<a class="st-gate-lost" href="<?php echo esc_url( wp_lostpassword_url( $permalink ) ); ?>">
						<?php echo esc_html__( 'Lost your password?', 'stemple' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/* ---------------------------------------------------------- */
	/*  Access check                                               */
	/* ---------------------------------------------------------- */

	/**
	 * Per-request memoization of can_access() results. A page rendering
	 * multiple players that share an access group would otherwise re-query
	 * the same group's members for each player; this collapses to one query.
	 *
	 * @var array<string, bool>
	 */
	private static array $access_cache = [];

	/**
	 * Returns true if:
	 *  – the player has no access groups assigned (public), OR
	 *  – $user_id is in at least one of the assigned groups.
	 */
	public function can_access( int $player_id, int $user_id ): bool {
		$key = $player_id . ':' . $user_id;
		if ( isset( self::$access_cache[ $key ] ) ) {
			return self::$access_cache[ $key ];
		}

		$groups = array_filter( array_map( 'intval', get_post_meta( $player_id, '_st_access_groups', true ) ?: [] ) );

		if ( empty( $groups ) ) {
			return self::$access_cache[ $key ] = true; // No restriction
		}

		foreach ( $groups as $group_id ) {
			$members = array_filter( array_map( 'intval', get_post_meta( $group_id, '_st_members', true ) ?: [] ) );
			if ( in_array( $user_id, $members, true ) ) {
				return self::$access_cache[ $key ] = true;
			}
		}

		return self::$access_cache[ $key ] = false;
	}

	/* ---------------------------------------------------------- */
	/*  Group CRUD                                                 */
	/* ---------------------------------------------------------- */

	/**
	 * Create or update an access group.
	 *
	 * @param  array    $data     Keys: name (string), members (int[]).
	 * @param  int|null $post_id  Existing group post ID, or null to create.
	 * @return int                Group post ID, or 0 on failure.
	 */
	public static function save_group( array $data, ?int $post_id = null ): int {
		$post_arr = [
			'post_type'   => self::GROUP_TYPE,
			'post_status' => 'publish',
			'post_title'  => sanitize_text_field( $data['name'] ?? 'Unnamed Group' ),
		];

		if ( $post_id ) {
			$post_arr['ID'] = $post_id;
			$result = wp_update_post( $post_arr, true );
		} else {
			$result = wp_insert_post( $post_arr, true );
		}

		if ( is_wp_error( $result ) ) return 0;
		$id = (int) $result;

		$members = array_values( array_unique( array_filter( array_map( 'intval', $data['members'] ?? [] ) ) ) );
		update_post_meta( $id, '_st_members', $members );

		return $id;
	}

	/**
	 * Fetch a group's data.
	 *
	 * @return array|null  null if not found.
	 */
	public static function get_group( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== self::GROUP_TYPE ) return null;

		return [
			'id'      => $post->ID,
			'name'    => $post->post_title,
			'members' => array_filter( array_map( 'intval', get_post_meta( $post->ID, '_st_members', true ) ?: [] ) ),
		];
	}

	/**
	 * All published groups, sorted alphabetically.
	 */
	public static function get_all_groups(): array {
		$posts = get_posts( [
			'post_type'   => self::GROUP_TYPE,
			'numberposts' => -1,
			'post_status' => 'publish',
			'orderby'     => 'title',
			'order'       => 'ASC',
		] );

		return array_map( fn( $p ) => self::get_group( $p->ID ), $posts );
	}

	/**
	 * Delete a group.
	 */
	public static function delete_group( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== self::GROUP_TYPE ) return false;
		return wp_delete_post( $post_id, true ) !== false;
	}
}
