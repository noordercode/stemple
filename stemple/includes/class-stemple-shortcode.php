<?php
/**
 * Stemple – [stemple] shortcode rendering.
 *
 * Supports two modes:
 *   1. CPT-based:  [stemple id="42"]          → loads config from saved player post.
 *   2. Legacy:     [stemple video="..." stem1="..." ...]  → inline attributes.
 *
 * @package Stemple
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Stemple_Shortcode {

	/** @var Stemple_Plugin */
	private $core;

	public function __construct( $core ) {
		$this->core = $core;
	}

	public function register(): void {
		add_shortcode( 'stemple', [ $this, 'render' ] );
	}

	private function enqueue_assets( array $opts ): void {
		$base = plugin_dir_url( dirname( __FILE__ ) );
		wp_enqueue_style(  'stemple-css', $base . 'assets/dist/stemple.css', [], Stemple_Plugin::VER );
		wp_enqueue_script( 'stemple-js',  $base . 'assets/dist/stemple.js',  [], Stemple_Plugin::VER, true );
		wp_localize_script( 'stemple-js', 'StempleCfg', [
			'ajax'           => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'stemple_log' ),
			'loggingEnabled' => (bool) ( $opts['logging_enabled'] ?? true ),
			'version'        => Stemple_Plugin::VER,
		] );
	}

	/**
	 * Build inline style attribute value with CSS custom property overrides.
	 * Uses inline style="" on the player div — guaranteed to apply regardless
	 * of wp_add_inline_style timing or caching.
	 */
	private function build_style_attr( string $player_accent = '', int $player_max_width = 0, array $opts = [] ): string {
		$accent = $player_accent ?: ( $opts['accent_color'] ?? '' );

		$vars = [];
		if ( $accent )                  $vars[] = '--st-accent:' . esc_attr( $accent );
		if ( $accent )                  $vars[] = '--st-rail-active:' . esc_attr( $accent );
		// Caller is responsible for clamping; the (int) cast here is a second
		// layer of defense against CSS injection if the caller forgot.
		if ( $player_max_width > 0 )    $vars[] = '--st-max-width:' . (int) $player_max_width . 'px';

		return implode( ';', $vars );
	}

	/* ---------------------------------------------------------- */
	/*  Resolve player config                                      */
	/* ---------------------------------------------------------- */

	/**
	 * Try to load a saved player by numeric ID or slug.
	 */
	private function resolve_player( array $atts ): ?array {
		// Numeric ID → CPT post
		if ( ! empty( $atts['id'] ) && is_numeric( $atts['id'] ) ) {
			return Stemple_CPT::get_player( (int) $atts['id'] );
		}
		// Slug lookup
		if ( ! empty( $atts['slug'] ) ) {
			$id = Stemple_CPT::get_player_id_by_slug( $atts['slug'] );
			if ( $id ) return Stemple_CPT::get_player( $id );
		}
		return null;
	}

	/**
	 * Build stems array from legacy stem1..stem6 attributes.
	 */
	private function stems_from_atts( array $a ): array {
		$stems = [];
		for ( $i = 1; $i <= 6; $i++ ) {
			$url = esc_url_raw( $a["stem$i"] ?? '' );
			if ( ! $url ) continue;
			$stems[] = [
				'url'   => $url,
				'label' => sanitize_text_field( $a["stem{$i}_label"] ?? "STEM $i" ),
			];
		}
		return $stems;
	}

	/* ---------------------------------------------------------- */
	/*  Render                                                     */
	/* ---------------------------------------------------------- */

	public function render( $atts = [], $content = '' ): string {
		$atts = (array) $atts;

		// Try CPT resolution first
		$player = $this->resolve_player( $atts );

		if ( $player ) {
			// CPT-based player — use stored config, allow attribute overrides
			$id       = sanitize_html_class( $atts['id'] ?? 'st-' . $player['id'] );
			$video    = esc_url_raw( $atts['video'] ?? $player['video'] );
			$poster   = esc_url_raw( $atts['poster'] ?? $player['poster'] );
			$stems    = $player['stems'];
			$autoplay = $player['autoplay'];
			$loop     = $player['loop'];
			$preload  = $player['preload'];
			$persist  = $player['persist'];
			$logging  = $player['logging'];
			// Shortcode override → admin-saved value → JS default
			$prebuffer = isset( $atts['prebuffer'] )
				? trim( (string) $atts['prebuffer'] )
				: (string) ( $player['prebuffer'] ?? '' );
			// Per-player max-width (px). Shortcode override → CPT-saved → 0 (= use CSS default).
			$max_width = isset( $atts['max_width'] )
				? trim( (string) $atts['max_width'] )
				: (string) ( $player['max_width'] ?? '' );
		} else {
			// Legacy inline-attribute mode
			$defaults = [
				'id'      => 'st-' . wp_generate_uuid4(),
				'video'   => '', 'poster' => '',
				'stem1'   => '', 'stem1_label' => 'STEM 1',
				'stem2'   => '', 'stem2_label' => 'STEM 2',
				'stem3'   => '', 'stem3_label' => 'STEM 3',
				'stem4'   => '', 'stem4_label' => 'STEM 4',
				'stem5'   => '', 'stem5_label' => 'STEM 5',
				'stem6'   => '', 'stem6_label' => 'STEM 6',
				'autoplay' => 'false', 'loop' => 'false',
				'preload'  => 'metadata',
				'persist'  => 'true', 'logging' => 'true',
				'prebuffer' => '',
				'max_width' => '',
			];
			$a = shortcode_atts( $defaults, $atts, 'stemple' );

			$id       = sanitize_html_class( $a['id'] );
			$video    = esc_url_raw( $a['video'] );
			$poster   = esc_url_raw( $a['poster'] );
			$stems    = $this->stems_from_atts( $a );
			$autoplay = filter_var( $a['autoplay'], FILTER_VALIDATE_BOOLEAN );
			$loop     = filter_var( $a['loop'], FILTER_VALIDATE_BOOLEAN );
			$preload  = in_array( $a['preload'], [ 'none', 'metadata', 'auto' ], true ) ? $a['preload'] : 'metadata';
			$persist  = filter_var( $a['persist'], FILTER_VALIDATE_BOOLEAN );
			$logging  = filter_var( $a['logging'], FILTER_VALIDATE_BOOLEAN );
			$prebuffer = trim( (string) $a['prebuffer'] );
			$max_width = trim( (string) $a['max_width'] );
		}

		// Sanitize prebuffer: must be a non-negative number, otherwise drop to default
		if ( $prebuffer !== '' && ! is_numeric( $prebuffer ) ) {
			$prebuffer = '';
		} elseif ( $prebuffer !== '' && (float) $prebuffer < 0 ) {
			$prebuffer = '';
		}

		// Sanitize max_width: numeric, clamped to [320, 4096]. Anything else → 0
		// (= use the CSS default of 1280px). Validation here protects against
		// shortcode injection like max_width="<script>" — even though the
		// downstream (int) cast in build_style_attr() also catches it.
		$max_width_px = 0;
		if ( $max_width !== '' && is_numeric( $max_width ) ) {
			$mw = (int) $max_width;
			if ( $mw > 0 ) $max_width_px = max( 320, min( 4096, $mw ) );
		}

		if ( ! $video ) return '<div class="stemple-error">Stemple: missing video URL.</div>';

		// Plugin options read once per render, then threaded through the helpers
		// that need them (asset enqueue + inline style), rather than each
		// re-fetching the same option independently.
		$opts = get_option( Stemple_Plugin::OPT, [] );
		$this->enqueue_assets( $opts );

		// Support URL for help modal footer
		$support_url = $opts['support_url'] ?? '';

		// Per-player accent override (from CPT or shortcode attr)
		$player_accent = $player['accent_color'] ?? ( $atts['accent'] ?? '' );
		if ( $player_accent ) $player_accent = sanitize_hex_color( $player_accent ) ?: '';

		// Build inline style with CSS custom property overrides
		$style_attr = $this->build_style_attr( $player_accent, $max_width_px, $opts );

		$auto_attr = $autoplay ? ' autoplay' : '';
		$loop_attr = $loop ? ' loop' : '';

		ob_start();
		?>
		<div class="stemple st-awaiting-play" id="<?php echo esc_attr( $id ); ?>" data-id="<?php echo esc_attr( $id ); ?>"
		     data-persist="<?php echo $persist ? '1' : '0'; ?>" data-logging="<?php echo $logging ? '1' : '0'; ?>"
		     <?php if ( $prebuffer !== '' ) echo 'data-prebuffer="' . esc_attr( $prebuffer ) . '"'; ?>
		     <?php if ( $style_attr ) echo 'style="' . esc_attr( $style_attr ) . '"'; ?>>

			<!-- Chrome bar -->
			<div class="st-chrome">
				<img class="st-brand" src="<?php echo esc_url( plugin_dir_url( dirname( __FILE__ ) ) . 'assets/img/stemple-icon.png' ); ?>" alt="Stemple" draggable="false">
				<span class="st-chrome-title"><?php echo esc_html( $player['title'] ?? '' ); ?></span>
				<span class="st-chrome-spacer"></span>
				<button class="st-help-btn" type="button" aria-label="Help" data-tooltip="Help">?</button>
			</div>

			<!-- Help modal -->
			<div class="st-help-modal" hidden>
				<div class="st-help-content">
					<button class="st-help-close" type="button" aria-label="Close">&times;</button>
					<h3>Help</h3>
					<dl class="st-shortcuts">
						<dt><kbd>Space</kbd></dt><dd>Play / Pause</dd>
						<dt><kbd>←</kbd> <kbd>→</kbd></dt><dd>Seek ±2 seconds</dd>
						<dt><kbd>F</kbd></dt><dd>Toggle fullscreen</dd>
						<dt><kbd>L</kbd></dt><dd>Pin controls visible (lock)</dd>
						<dt><kbd>1</kbd>–<kbd><?php echo count( $stems ); ?></kbd></dt><dd>Toggle stem on/off</dd>
						<dt><kbd>Shift</kbd>+<kbd>1</kbd>–<kbd><?php echo count( $stems ); ?></kbd></dt><dd>Solo stem (again to un-solo)</dd>
						<dt><kbd>Shift</kbd>+click</dt><dd>Solo stem button</dd>
					</dl>
					<footer class="st-help-footer">
						<span class="st-version">v<?php echo esc_html( Stemple_Plugin::VER ); ?></span>
						<?php if ( $support_url ) : ?>
						<a class="st-support-link" href="<?php echo esc_url( $support_url ); ?>" target="_blank" rel="noopener">Support</a>
						<?php endif; ?>
					</footer>
				</div>
			</div>

			<div class="st-media">
				<video class="st-video" playsinline poster="<?php echo esc_url( $poster ); ?>" preload="<?php echo esc_attr( $preload ); ?>"<?php echo $auto_attr . $loop_attr; ?>>
					<source src="<?php echo esc_url( $video ); ?>" type="video/mp4">
				</video>
				<?php foreach ( $stems as $i => $s ) : ?>
					<audio class="st-stem" data-stem-index="<?php echo $i; ?>" preload="auto">
						<source src="<?php echo esc_url( $s['url'] ); ?>">
					</audio>
				<?php endforeach; ?>
			</div>

			<!-- Controls: below video in normal view, pinned bottom in fullscreen -->
			<div class="st-dock" role="group" aria-label="Player controls">
				<div class="st-transport">
					<button class="st-play" type="button" aria-pressed="false" aria-label="Play" data-tooltip="Play / Pause (Space)">
						<svg class="icon-play" width="18" height="20" viewBox="0 0 18 20"><polygon points="0,0 18,10 0,20" fill="currentColor"/></svg>
						<svg class="icon-pause" width="16" height="20" viewBox="0 0 16 20"><rect x="0" y="0" width="5" height="20" fill="currentColor"/><rect x="11" y="0" width="5" height="20" fill="currentColor"/></svg>
					</button>
					<span class="st-time st-time--elapsed">0:00</span>
					<div class="st-timeline">
						<div class="st-progress"></div>
						<input class="st-scrub" type="range" min="0" max="1" step="0.001" value="0" aria-label="Seek">
					</div>
					<span class="st-time st-time--muted st-time--remaining">0:00</span>
					<button class="st-pin" type="button" aria-pressed="false" aria-label="Pin controls visible" data-tooltip="Pin controls (L)">
						<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8" width="10" height="6" rx="1"/><path d="M5 8V5.5a3 3 0 0 1 6 0V8"/></svg>
					</button>
					<button class="st-fullscreen" type="button" aria-label="Toggle fullscreen" data-tooltip="Fullscreen (F)">
						<svg width="16" height="16" viewBox="0 0 16 16"><path d="M2 6V2h4M10 2h4v4M14 10v4h-4M6 14H2v-4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</button>
				</div>
				<?php if ( $stems ) : ?>
				<div class="st-stem-bar" role="group" aria-label="Stem controls">
					<?php foreach ( $stems as $i => $s ) : ?>
					<div class="st-stem-group">
						<button class="st-toggle is-on" type="button" aria-pressed="true" data-stem="<?php echo $i; ?>" data-tooltip="Toggle · Shift = Solo"><?php echo esc_html( $s['label'] ); ?></button>
						<input class="st-stem-fader" type="range" min="0" max="1" step="0.01" value="1" data-stem="<?php echo $i; ?>" aria-label="<?php echo esc_attr( $s['label'] ); ?> volume">
					</div>
					<?php endforeach; ?>
					<button class="st-reset" type="button" aria-label="Reset all stems" data-tooltip="Reset all stems">Reset</button>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
