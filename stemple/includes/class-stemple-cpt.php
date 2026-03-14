<?php
/**
 * Stemple – Custom Post Type for saved player configurations.
 *
 * @package Stemple
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Stemple_CPT {

	const POST_TYPE  = 'stemple_player';
	const MAX_STEMS  = 6;

	/* ---------------------------------------------------------- */
	/*  Lookups                                                   */
	/* ---------------------------------------------------------- */

	/**
	 * Resolve a player slug to its post ID, or null if not found.
	 * Used by the shortcode renderer AND the Access Groups gate so
	 * `[stemple slug="x"]` is gated the same as `[stemple id=N]`.
	 */
	public static function get_player_id_by_slug( string $slug ): ?int {
		$slug = sanitize_title( $slug );
		if ( ! $slug ) return null;
		$posts = get_posts( [
			'post_type'   => self::POST_TYPE,
			'name'        => $slug,
			'numberposts' => 1,
			'post_status' => 'publish',
		] );
		return $posts ? (int) $posts[0]->ID : null;
	}

	/* ---------------------------------------------------------- */
	/*  Registration                                              */
	/* ---------------------------------------------------------- */

	public static function register(): void {
		register_post_type( self::POST_TYPE, [
			'labels'              => [ 'name' => 'Stemple Players', 'singular_name' => 'Player' ],
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'supports'            => [ 'title' ],
			'capability_type'     => 'post',
		] );

		register_post_type( Stemple_Access::GROUP_TYPE, [
			'labels'              => [ 'name' => 'Stemple Groups', 'singular_name' => 'Group' ],
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'supports'            => [ 'title' ],
			'capability_type'     => 'post',
		] );
	}

	/* ---------------------------------------------------------- */
	/*  CRUD                                                       */
	/* ---------------------------------------------------------- */

	/**
	 * Create or update a player config.
	 *
	 * @param  array    $data     Associative: title, video, poster, stems[], autoplay, loop, preload, persist, logging.
	 * @param  int|null $post_id  Existing post ID to update, or null to create.
	 * @return int                Post ID on success, 0 on failure.
	 */
	public static function save_player( array $data, ?int $post_id = null ): int {
		$post_arr = [
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => sanitize_text_field( $data['title'] ?? 'Untitled' ),
		];

		if ( $post_id ) {
			$post_arr['ID'] = $post_id;
			$result = wp_update_post( $post_arr, true );
		} else {
			$result = wp_insert_post( $post_arr, true );
		}

		if ( is_wp_error( $result ) ) return 0;
		$id = (int) $result;

		// Scalar meta
		update_post_meta( $id, '_st_video',    esc_url_raw( $data['video'] ?? '' ) );
		update_post_meta( $id, '_st_poster',   esc_url_raw( $data['poster'] ?? '' ) );
		update_post_meta( $id, '_st_autoplay',  ! empty( $data['autoplay'] ) );
		update_post_meta( $id, '_st_loop',      ! empty( $data['loop'] ) );
		update_post_meta( $id, '_st_preload',  in_array( $data['preload'] ?? '', [ 'none', 'metadata', 'auto' ], true ) ? $data['preload'] : 'metadata' );
		update_post_meta( $id, '_st_persist',   ! isset( $data['persist'] ) || ! empty( $data['persist'] ) );
		update_post_meta( $id, '_st_logging',   ! isset( $data['logging'] ) || ! empty( $data['logging'] ) );

		// Pre-roll buffer floor (seconds). Server-side validation: min 0.5,
		// max 10. Stored as float to allow sub-second values. Default 1.0 —
		// the readyState >= HAVE_ENOUGH_DATA gate is the primary signal;
		// this is a defensive minimum on the slowest stream.
		$prebuffer_raw = $data['prebuffer'] ?? 1.0;
		$prebuffer = is_numeric( $prebuffer_raw ) ? (float) $prebuffer_raw : 1.0;
		$prebuffer = max( 0.5, min( 10.0, $prebuffer ) );
		update_post_meta( $id, '_st_prebuffer', $prebuffer );

		// Max-width (px). 0 = "use CSS default" (1280px). Otherwise clamp to
		// [320, 4096]: 320 is the absolute floor before the player layout
		// breaks on small screens; 4096 is a 4K-display ceiling. Empty/non-
		// numeric input → 0. v0.8.6.
		$mw_raw = $data['max_width'] ?? 0;
		$mw_int = is_numeric( $mw_raw ) ? (int) $mw_raw : 0;
		$mw_int = ( $mw_int <= 0 ) ? 0 : max( 320, min( 4096, $mw_int ) );
		update_post_meta( $id, '_st_max_width', $mw_int );

		// Stems (cap at MAX_STEMS)
		$stems = [];
		$raw   = $data['stems'] ?? [];
		foreach ( array_slice( $raw, 0, self::MAX_STEMS ) as $s ) {
			$url = esc_url_raw( $s['url'] ?? '' );
			if ( $url === '' ) continue;
			$stems[] = [
				'url'   => $url,
				'label' => sanitize_text_field( $s['label'] ?? '' ),
			];
		}
		update_post_meta( $id, '_st_stems', $stems );

		// Appearance
		$accent = sanitize_hex_color( $data['accent_color'] ?? '' ) ?: '';
		update_post_meta( $id, '_st_accent_color', $accent );

		// Access groups
		$groups = array_values( array_unique( array_filter( array_map( 'intval', $data['access_groups'] ?? [] ) ) ) );
		update_post_meta( $id, '_st_access_groups', $groups );

		return $id;
	}

	/**
	 * Load a player config by post ID.
	 *
	 * @return array|null  Null if not found.
	 */
	public static function get_player( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== self::POST_TYPE ) return null;

		return [
			'id'       => $post->ID,
			'title'    => $post->post_title,
			'video'    => get_post_meta( $post->ID, '_st_video', true ) ?: '',
			'poster'   => get_post_meta( $post->ID, '_st_poster', true ) ?: '',
			'stems'    => get_post_meta( $post->ID, '_st_stems', true ) ?: [],
			'autoplay' => (bool) get_post_meta( $post->ID, '_st_autoplay', true ),
			'loop'     => (bool) get_post_meta( $post->ID, '_st_loop', true ),
			'preload'  => get_post_meta( $post->ID, '_st_preload', true ) ?: 'metadata',
			'persist'  => (bool) get_post_meta( $post->ID, '_st_persist', true ),
			'logging'      => (bool) get_post_meta( $post->ID, '_st_logging', true ),
			'prebuffer'    => (function() use ( $post ) {
				$raw = get_post_meta( $post->ID, '_st_prebuffer', true );
				return ( $raw !== '' && is_numeric( $raw ) ) ? max( 0.5, min( 10.0, (float) $raw ) ) : 1.0;
			})(),
			'max_width'    => (function() use ( $post ) {
				$raw = get_post_meta( $post->ID, '_st_max_width', true );
				if ( $raw === '' || ! is_numeric( $raw ) ) return 0;
				$mw = (int) $raw;
				return $mw <= 0 ? 0 : max( 320, min( 4096, $mw ) );
			})(),
			'accent_color'  => get_post_meta( $post->ID, '_st_accent_color', true ) ?: '',
			'access_groups' => array_values( array_filter( array_map( 'intval', get_post_meta( $post->ID, '_st_access_groups', true ) ?: [] ) ) ),
			'modified'      => $post->post_modified,
		];
	}

	/**
	 * Get all saved players (for list view).
	 */
	public static function get_all(): array {
		$posts = get_posts( [
			'post_type'   => self::POST_TYPE,
			'numberposts' => -1,
			'post_status' => 'publish',
			'orderby'     => 'modified',
			'order'       => 'DESC',
		] );

		return array_map( fn( $p ) => self::get_player( $p->ID ), $posts );
	}

	/**
	 * Delete a player.
	 */
	public static function delete_player( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== self::POST_TYPE ) return false;
		return wp_delete_post( $post_id, true ) !== false;
	}
}
