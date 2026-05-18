<?php
/**
 * Stemple – Admin pages (CF7-style player manager + settings).
 *
 * @package Stemple
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Stemple_Admin {

	/** @var Stemple_Plugin */
	private $core;

	public function __construct( $core ) {
		$this->core = $core;
	}

	/* ---------------------------------------------------------- */
	/*  Menus                                                      */
	/* ---------------------------------------------------------- */

	public function admin_menu(): void {
		$icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PGcgZmlsbD0iI2YwZjBmMSI+PGNpcmNsZSBjeD0iMTAiIGN5PSIzIiByPSIxLjgiLz48cmVjdCB4PSI4LjkiIHk9IjMuOSIgd2lkdGg9IjIuMiIgaGVpZ2h0PSIxLjciIHJ4PSIwLjg1Ii8+PHJlY3QgeD0iNi40IiB5PSI1LjMiIHdpZHRoPSI3LjIiIGhlaWdodD0iMy4xIiByeD0iMSIvPjxyZWN0IHg9IjQuOCIgeT0iOC43IiB3aWR0aD0iMTAuNCIgaGVpZ2h0PSIxLjgiIHJ4PSIwLjg1Ii8+PHJlY3QgeD0iMy40IiB5PSIxMy41IiB3aWR0aD0iMS4yIiBoZWlnaHQ9IjMiIHJ4PSIwLjYiLz48cmVjdCB4PSI1LjQiIHk9IjEyLjEiIHdpZHRoPSIxLjIiIGhlaWdodD0iNS44IiByeD0iMC42Ii8+PHJlY3QgeD0iNy40IiB5PSIxMyIgd2lkdGg9IjEuMiIgaGVpZ2h0PSI0IiByeD0iMC42Ii8+PHJlY3QgeD0iOS40IiB5PSIxMS42IiB3aWR0aD0iMS4yIiBoZWlnaHQ9IjYuOCIgcng9IjAuNiIvPjxyZWN0IHg9IjExLjQiIHk9IjEzIiB3aWR0aD0iMS4yIiBoZWlnaHQ9IjQiIHJ4PSIwLjYiLz48cmVjdCB4PSIxMy40IiB5PSIxMi4xIiB3aWR0aD0iMS4yIiBoZWlnaHQ9IjUuOCIgcng9IjAuNiIvPjxyZWN0IHg9IjE1LjQiIHk9IjEzLjUiIHdpZHRoPSIxLjIiIGhlaWdodD0iMyIgcng9IjAuNiIvPjwvZz48L3N2Zz4=';
		add_menu_page( 'Stemple', 'Stemple', 'manage_options', 'stemple', [ $this, 'render_players_page' ], $icon );
		add_submenu_page( 'stemple', 'Players', 'Players', 'manage_options', 'stemple' );
		add_submenu_page( 'stemple', 'Access Groups', 'Access Groups', 'manage_options', 'stemple-groups', [ $this, 'render_groups_page' ] );
		add_submenu_page( 'stemple', 'Logs Explorer', 'Logs', 'manage_options', 'stemple-logs', [ $this, 'render_logs_page' ] );
		add_submenu_page( 'stemple', 'Settings', 'Settings', 'manage_options', 'stemple-settings', [ $this, 'render_settings_page' ] );
	}

	/* ---------------------------------------------------------- */
	/*  Admin assets                                               */
	/* ---------------------------------------------------------- */

	public function admin_enqueue_scripts( string $hook ): void {
		if ( strpos( $hook, 'stemple' ) === false ) return;

		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style(  'stemple-admin', plugins_url( '../assets/dist/stemple-admin.css', __FILE__ ), [], Stemple_Plugin::VER );
		wp_enqueue_script( 'stemple-admin', plugins_url( '../assets/dist/stemple-admin.js',  __FILE__ ), [ 'jquery', 'wp-color-picker' ], Stemple_Plugin::VER, true );
	}

	/* ---------------------------------------------------------- */
	/*  Early save/delete handling (before headers are sent)        */
	/* ---------------------------------------------------------- */

	public function admin_init(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		$page = $_GET['page'] ?? '';

		// ---- Access Groups page handlers ----
		if ( $page === 'stemple-groups' ) {
			// Delete group
			$action = sanitize_key( $_GET['action'] ?? '' );
			if ( $action === 'delete' && ! empty( $_GET['group'] ) ) {
				check_admin_referer( 'st_delete_group_' . $_GET['group'] );
				Stemple_Access::delete_group( (int) $_GET['group'] );
				wp_redirect( admin_url( 'admin.php?page=stemple-groups&message=deleted' ) );
				exit;
			}

			// Save group
			if ( isset( $_POST['st_save_group'] ) ) {
				check_admin_referer( 'st_edit_group' );
				$group_id = ! empty( $_POST['st_group_id'] ) ? (int) $_POST['st_group_id'] : null;
				$saved_id = Stemple_Access::save_group( [
					'name'    => $_POST['st_group_name'] ?? '',
					'members' => (array) ( $_POST['st_members'] ?? [] ),
				], $group_id );

				wp_redirect( admin_url( 'admin.php?page=stemple-groups&message=' . ( $saved_id ? 'saved' : 'error' ) ) );
				exit;
			}

			return;
		}

		// ---- Logs Explorer handlers ----
		// CSV streaming has to happen BEFORE admin-header.php echoes the
		// admin chrome — by the time render_logs_page() runs, the response
		// body has already started and header()/Content-Disposition would
		// be too late. So download is handled here in admin_init; the
		// "run query" path is left for the render method since it just
		// produces inline HTML.
		if ( $page === 'stemple-logs' ) {
			if ( isset( $_POST['st_logs_download'] ) ) {
				check_admin_referer( 'stemple_logs' );
				$filters = $this->parse_logs_filters();
				$type    = sanitize_key( $_POST['st_query_type'] ?? '' );
				$error   = $this->validate_logs_query( $type, $filters );
				if ( $error ) {
					wp_die( esc_html( $error ), 'Invalid query', 400 );
				}
				$this->stream_logs_csv( $type, $filters );
				// stream_logs_csv() exits; defensive belt-and-braces:
				exit;
			}
			return;
		}

		// ---- Players page handlers ----
		if ( $page !== 'stemple' ) return;

		// Handle delete
		$action = sanitize_key( $_GET['action'] ?? '' );
		if ( $action === 'delete' && ! empty( $_GET['post'] ) ) {
			check_admin_referer( 'st_delete_' . $_GET['post'] );
			Stemple_CPT::delete_player( (int) $_GET['post'] );
			wp_redirect( admin_url( 'admin.php?page=stemple&message=deleted' ) );
			exit;
		}

		// Handle duplicate
		if ( $action === 'duplicate' && ! empty( $_GET['post'] ) ) {
			check_admin_referer( 'st_duplicate_' . $_GET['post'] );
			$source = Stemple_CPT::get_player( (int) $_GET['post'] );
			if ( $source ) {
				$new_id = Stemple_CPT::save_player( array_merge( $source, [
					'title' => 'Copy of ' . $source['title'],
				] ) );
				wp_redirect( admin_url( 'admin.php?page=stemple&action=edit&post=' . $new_id . '&message=duplicated' ) );
			} else {
				wp_redirect( admin_url( 'admin.php?page=stemple' ) );
			}
			exit;
		}

		// Handle save
		if ( isset( $_POST['st_save_player'] ) ) {
			check_admin_referer( 'st_edit_player' );
			$post_id = ! empty( $_POST['st_post_id'] ) ? (int) $_POST['st_post_id'] : null;
			$stems   = [];
			foreach ( (array) ( $_POST['stems'] ?? [] ) as $s ) {
				$stems[] = [
					'url'   => $s['url'] ?? '',
					'label' => $s['label'] ?? '',
				];
			}
			$saved_id = Stemple_CPT::save_player( [
				'title'         => $_POST['st_title'] ?? '',
				'video'         => $_POST['st_video'] ?? '',
				'poster'        => $_POST['st_poster'] ?? '',
				'stems'         => $stems,
				'autoplay'      => ! empty( $_POST['st_autoplay'] ),
				'loop'          => ! empty( $_POST['st_loop'] ),
				'preload'       => $_POST['st_preload'] ?? 'metadata',
				'persist'       => isset( $_POST['st_persist'] ),
				'logging'       => isset( $_POST['st_logging'] ),
				'prebuffer'     => $_POST['st_prebuffer'] ?? 1.0,
				'max_width'     => $_POST['st_max_width'] ?? 0,
				'accent_color'  => sanitize_hex_color( $_POST['st_accent_color'] ?? '' ) ?: '',
				'access_groups' => (array) ( $_POST['st_access_groups'] ?? [] ),
			], $post_id );

			if ( $saved_id ) {
				wp_redirect( admin_url( 'admin.php?page=stemple&action=edit&post=' . $saved_id . '&message=saved' ) );
				exit;
			}
		}
	}

	/* ---------------------------------------------------------- */
	/*  Players page (list / edit / new)                           */
	/* ---------------------------------------------------------- */

	public function render_players_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		$action = sanitize_key( $_GET['action'] ?? '' );

		// Show success messages
		$message = sanitize_key( $_GET['message'] ?? '' );
		if ( $message === 'saved' )      echo '<div class="updated"><p>Player saved.</p></div>';
		if ( $message === 'deleted' )    echo '<div class="updated"><p>Player deleted.</p></div>';
		if ( $message === 'duplicated' ) echo '<div class="updated"><p>Player duplicated. Update the title and files below.</p></div>';

		if ( $action === 'edit' || $action === 'new' ) {
			$this->render_editor( ! empty( $_GET['post'] ) ? (int) $_GET['post'] : null );
		} else {
			$this->render_list();
		}
	}

	/* ---------------------------------------------------------- */
	/*  List view                                                  */
	/* ---------------------------------------------------------- */

	private function render_list(): void {
		$players = Stemple_CPT::get_all();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">Stemple</h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple&action=new' ) ); ?>" class="page-title-action">Add New</a>
			<hr class="wp-header-end">

			<table class="wp-list-table widefat fixed striped st-player-list">
				<thead>
					<tr>
						<th class="column-title">Title</th>
						<th class="column-shortcode">Shortcode</th>
						<th class="column-stems">Stems</th>
						<th class="column-date">Modified</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( $players ) : foreach ( $players as $p ) :
						$edit_url      = admin_url( 'admin.php?page=stemple&action=edit&post=' . $p['id'] );
						$duplicate_url = wp_nonce_url( admin_url( 'admin.php?page=stemple&action=duplicate&post=' . $p['id'] ), 'st_duplicate_' . $p['id'] );
						$delete_url    = wp_nonce_url( admin_url( 'admin.php?page=stemple&action=delete&post=' . $p['id'] ), 'st_delete_' . $p['id'] );
					?>
					<tr>
						<td class="column-title">
							<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $p['title'] ); ?></a></strong>
							<div class="row-actions">
								<span class="edit"><a href="<?php echo esc_url( $edit_url ); ?>">Edit</a> | </span>
								<span class="duplicate"><a href="<?php echo esc_url( $duplicate_url ); ?>">Duplicate</a> | </span>
								<span class="delete"><a href="<?php echo esc_url( $delete_url ); ?>" onclick="return confirm('Delete this player?');">Delete</a></span>
							</div>
						</td>
						<td class="column-shortcode"><code>[stemple id="<?php echo esc_attr( $p['id'] ); ?>"]</code></td>
						<td class="column-stems"><?php echo count( $p['stems'] ); ?></td>
						<td class="column-date"><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $p['modified'] ) ); ?></td>
					</tr>
					<?php endforeach; else : ?>
					<tr><td colspan="4">No players yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple&action=new' ) ); ?>">Create one</a>.</td></tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* ---------------------------------------------------------- */
	/*  Editor view                                                */
	/* ---------------------------------------------------------- */

	private function render_editor( ?int $post_id ): void {
		$player = $post_id ? Stemple_CPT::get_player( $post_id ) : null;
		$is_new = ! $player;

		$title    = $player['title']    ?? '';
		$video    = $player['video']    ?? '';
		$poster   = $player['poster']   ?? '';
		$stems    = $player['stems']    ?? [];
		$autoplay = $player['autoplay'] ?? false;
		$loop     = $player['loop']     ?? false;
		$preload  = $player['preload']  ?? 'metadata';
		$persist  = $player ? $player['persist'] : true;
		$logging  = $player ? $player['logging'] : true;
		$prebuffer = $player['prebuffer'] ?? 1.0;
		$max_width = $player['max_width'] ?? 0;

		// Notice already echoed by render_players_page() above; do not duplicate here.
		?>
		<div class="wrap st-editor">
			<h1><?php echo $is_new ? 'Add New Player' : 'Edit Player'; ?></h1>

			<?php if ( ! $is_new ) : ?>
			<div class="st-shortcode-wrap">
				<input type="text" id="st-shortcode-tag" value='[stemple id="<?php echo esc_attr( $post_id ); ?>"]' readonly>
				<button type="button" class="button st-copy-shortcode" data-target="st-shortcode-tag">Copy Shortcode</button>
			</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=stemple' ) ); ?>">
				<?php wp_nonce_field( 'st_edit_player' ); ?>
				<?php if ( $post_id ) : ?>
					<input type="hidden" name="st_post_id" value="<?php echo esc_attr( $post_id ); ?>">
				<?php endif; ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="st-title">Title</label></th>
						<td><input type="text" id="st-title" name="st_title" class="regular-text" value="<?php echo esc_attr( $title ); ?>" required></td>
					</tr>
					<tr>
						<th scope="row"><label for="st-video">Video (MP4)</label></th>
						<td>
							<input type="url" id="st-video" name="st_video" class="regular-text" value="<?php echo esc_attr( $video ); ?>" placeholder="https://">
							<button type="button" class="button st-browse-media" data-target="st-video" data-media-type="video" data-title="Select Video">Browse</button>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="st-poster">Poster image</label></th>
						<td>
							<input type="url" id="st-poster" name="st_poster" class="regular-text" value="<?php echo esc_attr( $poster ); ?>" placeholder="https://">
							<button type="button" class="button st-browse-media" data-target="st-poster" data-media-type="image" data-title="Select Poster Image">Browse</button>
							<p class="description">Shown before playback begins.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Audio stems</th>
						<td>
							<div id="st-stems">
								<?php foreach ( $stems as $i => $stem ) : ?>
								<div class="st-stem-row">
									<label>Stem <?php echo $i + 1; ?></label>
									<input type="url" name="stems[<?php echo $i; ?>][url]" id="st-stem-url-<?php echo $i; ?>" class="regular-text" value="<?php echo esc_attr( $stem['url'] ); ?>" placeholder="Audio URL">
									<button type="button" class="button st-browse-media" data-target="st-stem-url-<?php echo $i; ?>" data-media-type="audio" data-title="Select Audio Stem">Browse</button>
									<input type="text" name="stems[<?php echo $i; ?>][label]" class="small-text" value="<?php echo esc_attr( $stem['label'] ); ?>" placeholder="Label">
									<button type="button" class="button st-remove-stem">&times;</button>
								</div>
								<?php endforeach; ?>
							</div>
							<button type="button" id="st-add-stem" class="button">+ Add Stem</button>
							<p class="description">Up to 6 stems per player.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Appearance</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="st-accent">Accent color override</label></th>
						<td>
							<input type="text" id="st-accent" name="st_accent_color" value="<?php echo esc_attr( $player['accent_color'] ?? '' ); ?>" class="st-color-picker" data-default-color="">
							<p class="description">Leave blank to use the global accent color from Settings.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="st-max-width">Max width (px)</label></th>
						<td>
							<input type="number" id="st-max-width" name="st_max_width"
							       min="320" max="4096" step="1"
							       placeholder="1280"
							       value="<?php echo $max_width ? esc_attr( $max_width ) : ''; ?>" class="small-text">
							<p class="description">
								Optional. Leave blank to use the 1280px default. The player centers in narrower containers and shrinks on small screens regardless of this value.
							</p>
						</td>
					</tr>
				</table>

				<?php
			$all_groups      = Stemple_Access::get_all_groups();
			$assigned_groups = $player['access_groups'] ?? [];
			?>
			<h2 class="title">Access</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Access groups</th>
					<td>
						<?php if ( $all_groups ) : ?>
						<fieldset>
							<?php foreach ( $all_groups as $g ) : ?>
							<label style="display:block;margin-bottom:4px;">
								<input type="checkbox" name="st_access_groups[]" value="<?php echo esc_attr( $g['id'] ); ?>"
									<?php checked( in_array( $g['id'], $assigned_groups, true ) ); ?>>
								<?php echo esc_html( $g['name'] ); ?>
								<span class="description">(<?php echo count( $g['members'] ); ?> member<?php echo count( $g['members'] ) === 1 ? '' : 's'; ?>)</span>
							</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description">No groups checked = publicly accessible. <a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups' ) ); ?>">Manage groups</a></p>
						<?php else : ?>
						<p class="description">No access groups yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups&action=new' ) ); ?>">Create one</a> to restrict this player.</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<h2 class="title">Playback Options</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Autoplay</th>
						<td><label><input type="checkbox" name="st_autoplay" value="1" <?php checked( $autoplay ); ?>> Start playback automatically</label></td>
					</tr>
					<tr>
						<th scope="row">Loop</th>
						<td><label><input type="checkbox" name="st_loop" value="1" <?php checked( $loop ); ?>> Loop playback</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="st-preload">Preload</label></th>
						<td>
							<select id="st-preload" name="st_preload">
								<option value="metadata" <?php selected( $preload, 'metadata' ); ?>>metadata</option>
								<option value="auto" <?php selected( $preload, 'auto' ); ?>>auto</option>
								<option value="none" <?php selected( $preload, 'none' ); ?>>none</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">Persist UI state</th>
						<td><label><input type="checkbox" name="st_persist" value="1" <?php checked( $persist ); ?>> Remember mute/solo/volume in browser</label></td>
					</tr>
					<tr>
						<th scope="row">Logging</th>
						<td><label><input type="checkbox" name="st_logging" value="1" <?php checked( $logging ); ?>> Record player events</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="st-prebuffer">Buffer floor (seconds)</label></th>
						<td>
							<input type="number" id="st-prebuffer" name="st_prebuffer"
							       min="0.5" max="10" step="0.5"
							       value="<?php echo esc_attr( $prebuffer ); ?>" class="small-text">
							<p class="description">
								Minimum forward buffer required on every stream before playback starts. Default <code>1.0</code> — raise this only if you see stutter on first play (rare). The browser's own readiness signal is the primary gate; this is a defensive floor.
							</p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="st_save_player" value="1" class="button button-primary">Save Player</button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple' ) ); ?>" class="button">Back to list</a>
				</p>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------- */
	/*  Access Groups page (list / edit / new)                     */
	/* ---------------------------------------------------------- */

	public function render_groups_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		$action  = sanitize_key( $_GET['action'] ?? '' );
		$message = sanitize_key( $_GET['message'] ?? '' );

		if ( $message === 'saved' )   echo '<div class="updated"><p>Group saved.</p></div>';
		if ( $message === 'deleted' ) echo '<div class="updated"><p>Group deleted.</p></div>';
		if ( $message === 'error' )   echo '<div class="error"><p>Could not save group. Please try again.</p></div>';

		if ( $action === 'edit' || $action === 'new' ) {
			$this->render_group_editor( ! empty( $_GET['group'] ) ? (int) $_GET['group'] : null );
		} else {
			$this->render_group_list();
		}
	}

	private function render_group_list(): void {
		$groups = Stemple_Access::get_all_groups();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">Access Groups</h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups&action=new' ) ); ?>" class="page-title-action">Add New</a>
			<hr class="wp-header-end">

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th>Group Name</th>
						<th>Members</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( $groups ) : foreach ( $groups as $g ) :
						$edit_url   = admin_url( 'admin.php?page=stemple-groups&action=edit&group=' . $g['id'] );
						$delete_url = wp_nonce_url( admin_url( 'admin.php?page=stemple-groups&action=delete&group=' . $g['id'] ), 'st_delete_group_' . $g['id'] );
					?>
					<tr>
						<td><strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $g['name'] ); ?></a></strong></td>
						<td><?php echo count( $g['members'] ); ?></td>
						<td>
							<a href="<?php echo esc_url( $edit_url ); ?>">Edit</a> |
							<a href="<?php echo esc_url( $delete_url ); ?>" onclick="return confirm('Delete this group?');">Delete</a>
						</td>
					</tr>
					<?php endforeach; else : ?>
					<tr><td colspan="3">No groups yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups&action=new' ) ); ?>">Create one</a>.</td></tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private function render_group_editor( ?int $group_id ): void {
		$group  = $group_id ? Stemple_Access::get_group( $group_id ) : null;
		$is_new = ! $group;

		$name    = $group['name']    ?? '';
		$members = $group['members'] ?? [];

		$all_users = get_users( [
			'fields'  => [ 'ID', 'display_name', 'user_email' ],
			'orderby' => 'display_name',
			'order'   => 'ASC',
		] );
		?>
		<div class="wrap st-editor">
			<h1><?php echo $is_new ? 'Add New Group' : 'Edit Group'; ?></h1>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups' ) ); ?>">
				<?php wp_nonce_field( 'st_edit_group' ); ?>
				<?php if ( $group_id ) : ?>
					<input type="hidden" name="st_group_id" value="<?php echo esc_attr( $group_id ); ?>">
				<?php endif; ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="st-group-name">Group Name</label></th>
						<td><input type="text" id="st-group-name" name="st_group_name" class="regular-text" value="<?php echo esc_attr( $name ); ?>" required placeholder="e.g. Nordic Edit Suite"></td>
					</tr>
					<tr>
						<th scope="row">Members</th>
						<td>
							<?php if ( $all_users ) : ?>
							<div class="st-user-checklist">
								<?php foreach ( $all_users as $u ) : ?>
								<label class="st-user-row">
									<input type="checkbox" name="st_members[]" value="<?php echo esc_attr( $u->ID ); ?>"
										<?php checked( in_array( (int) $u->ID, $members, true ) ); ?>>
									<span class="st-user-name"><?php echo esc_html( $u->display_name ); ?></span>
									<span class="st-user-email"><?php echo esc_html( $u->user_email ); ?></span>
								</label>
								<?php endforeach; ?>
							</div>
							<?php else : ?>
							<p class="description">No WordPress users found.</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="st_save_group" value="1" class="button button-primary">Save Group</button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-groups' ) ); ?>" class="button">Back to list</a>
				</p>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------- */
	/*  Settings page (logging + logs viewer)                      */
	/* ---------------------------------------------------------- */

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		$opts = get_option( Stemple_Plugin::OPT, [] );

		// Save settings
		if ( isset( $_POST['stemple_save'] ) ) {
			check_admin_referer( 'stemple_settings' );
			$opts['logging_enabled']   = ! empty( $_POST['logging_enabled'] );
			$opts['retention_days']    = max( 1, intval( $_POST['retention_days'] ?? 90 ) );
			$opts['accent_color']      = sanitize_hex_color( $_POST['accent_color'] ?? '' ) ?: '';
			$opts['support_url']       = esc_url_raw( $_POST['support_url'] ?? '' );
			$opts['alerts_enabled']    = ! empty( $_POST['alerts_enabled'] );
			$opts['alert_recipients']  = $this->parse_alert_recipients( $_POST['alert_recipients'] ?? '' );
			$opts['alert_webhook_url'] = esc_url_raw( $_POST['alert_webhook_url'] ?? '' );
			update_option( Stemple_Plugin::OPT, $opts );
			echo '<div class="updated"><p>Settings saved.</p></div>';
		}

		// CSV export
		if ( isset( $_POST['stemple_export'] ) && ! empty( $_POST['player_id'] ) ) {
			check_admin_referer( 'stemple_settings' );
			$this->export_csv( sanitize_text_field( $_POST['player_id'] ) );
		}
		?>
		<?php
		$accent = $opts['accent_color'] ?? '';
		?>
		<div class="wrap">
			<h1>Stemple Settings</h1>

			<form method="post">
				<?php wp_nonce_field( 'stemple_settings' ); ?>

				<h2 class="title">Appearance</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="st-accent-color">Accent color</label></th>
						<td>
							<input type="text" id="st-accent-color" name="accent_color" value="<?php echo esc_attr( $accent ); ?>" class="st-color-picker" data-default-color="#F1CA3C">
							<p class="description">Controls buttons, scrubber, and active toggle color. Default: <code>#F1CA3C</code></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="st-support-url">Support URL</label></th>
						<td>
							<input type="url" id="st-support-url" name="support_url" class="regular-text"
								value="<?php echo esc_attr( $opts['support_url'] ?? '' ); ?>" placeholder="https://">
							<p class="description">Link shown in the player help modal. Leave blank to hide.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Logging</h2>
				<p class="description" style="max-width:60em;">
					When enabled, Stemple logs player events (play, pause, seek, stem toggles) for diagnostics, engagement tracking, and unauthorized-sharing detection. For authenticated viewers, the WordPress user ID is recorded. For anonymous visitors, a daily-rotating pseudonymous hash is used — no raw IP or full user-agent is ever stored. Browser family + major version and OS family are captured as coarse buckets. Off by default; enabling implies you have a lawful basis under your privacy policy.
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Enable logging</th>
						<td><label><input type="checkbox" name="logging_enabled" value="1" <?php checked( ! empty( $opts['logging_enabled'] ) ); ?>> Yes</label></td>
					</tr>
					<tr>
						<th scope="row">Log retention (days)</th>
						<td><input type="number" name="retention_days" min="1" value="<?php echo esc_attr( $opts['retention_days'] ?? 90 ); ?>"></td>
					</tr>
					<tr>
						<th scope="row">Salt last rotated</th>
						<td>
							<?php $rotated = get_option( 'stemple_log_salt_rotated_at' ); ?>
							<code><?php echo esc_html( $rotated ?: '—' ); ?></code>
							<p class="description">Daily at midnight server time. After rotation, prior anonymous visitor hashes can no longer be linked to current sessions.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Anomaly Alerts</h2>
				<p class="description" style="max-width:60em;">
					Daily scan over yesterday&#39;s logs for three security patterns: <strong>session sharing</strong> (one auth&#39;d user from 3+ distinct networks/day), <strong>unauthorized access</strong> (auth&#39;d viewer not in any of the player&#39;s access groups), and <strong>anomalous seeking</strong> (more than 20 seeks/minute — possible screen-capture pattern). Each first-time-seen anomaly fires once per (player, subject, day); repeats within the day are suppressed. Cron runs at 03:00 site-local and requires logging to be enabled.
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Enable alerts</th>
						<td><label><input type="checkbox" name="alerts_enabled" value="1" <?php checked( ! empty( $opts['alerts_enabled'] ) ); ?>> Yes</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="st-alert-recipients">Email recipients</label></th>
						<td>
							<?php $recipients = (array) ( $opts['alert_recipients'] ?? [] ); ?>
							<textarea id="st-alert-recipients" name="alert_recipients" rows="4" cols="50" class="large-text code" placeholder="email@example.com (one per line)"><?php echo esc_textarea( implode( "\n", $recipients ) ); ?></textarea>
							<p class="description">One address per line. Seeded with the WordPress admin email — remove or replace freely. Empty list disables email dispatch (webhook still fires if configured).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="st-alert-webhook">Webhook URL</label></th>
						<td>
							<input type="url" id="st-alert-webhook" name="alert_webhook_url" class="regular-text"
								value="<?php echo esc_attr( $opts['alert_webhook_url'] ?? '' ); ?>" placeholder="https://">
							<p class="description">
								Optional. POSTs JSON <code>{ type, player_id, subject, count, detected_at, explorer_url }</code> on each anomaly. Generic payload — provider-specific dialects (Slack, Discord, Teams) need a translator in front (Zapier / Make.com / n8n / a small handler).
							</p>
						</td>
					</tr>
				</table>

				<p><button class="button button-primary" name="stemple_save" value="1">Save Settings</button></p>
			</form>

			<hr>
			<h2 class="title">Logs / CSV Export</h2>
			<form method="post">
				<?php wp_nonce_field( 'stemple_settings' ); ?>
				<p>
					<label>Player ID: <input type="text" name="player_id" placeholder="42" required></label>
					<button class="button" name="stemple_export" value="1">Export CSV</button>
				</p>
			</form>
			<?php $this->render_recent_logs(); ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------- */
	/*  Logs helpers                                               */
	/* ---------------------------------------------------------- */

	private function render_recent_logs(): void {
		global $wpdb;
		$table = $wpdb->prefix . Stemple_Plugin::TABLE;
		$rows  = $wpdb->get_results( "SELECT created_at, player_id, event, meta FROM $table ORDER BY id DESC LIMIT 50", ARRAY_A );

		echo '<table class="widefat"><thead><tr><th>Time</th><th>Player</th><th>Event</th><th>Meta</th></tr></thead><tbody>';
		if ( $rows ) {
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( $r['created_at'] ) . '</td><td>' . esc_html( $r['player_id'] ) . '</td><td>' . esc_html( $r['event'] ) . '</td><td><code>' . esc_html( $r['meta'] ) . '</code></td></tr>';
			}
		} else {
			echo '<tr><td colspan="4">No logs yet.</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Split the textarea input on newlines / commas, sanitize each entry as
	 * an email, drop invalids, dedupe. The Settings form stores the list as
	 * a textarea (one address per line) so save logic has to parse it back
	 * into an array of clean emails.
	 *
	 * Empty input → empty array (legitimate "no email" state).
	 */
	private function parse_alert_recipients( $raw ): array {
		if ( ! is_string( $raw ) ) return [];
		$out = [];
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
			$line = trim( $line );
			if ( $line === '' ) continue;
			$email = sanitize_email( $line );
			if ( $email && is_email( $email ) ) $out[] = $email;
		}
		return array_values( array_unique( $out ) );
	}

	private function export_csv( string $player_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) return;
		global $wpdb;
		$table    = $wpdb->prefix . Stemple_Plugin::TABLE;
		$filename = 'stemple_logs_' . sanitize_key( $player_id ) . '_' . gmdate( 'Ymd_His' ) . '.csv';

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, [ 'created_at', 'player_id', 'event', 'meta' ] );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT created_at, player_id, event, meta FROM $table WHERE player_id=%s ORDER BY id ASC", $player_id ), ARRAY_N );
		foreach ( $rows as $r ) fputcsv( $out, $r );
		fclose( $out );
		exit;
	}

	/* ---------------------------------------------------------- */
	/*  Logs Explorer page                                          */
	/* ---------------------------------------------------------- */
	//
	// Server-rendered UI on top of the six forensic helpers in
	// Stemple_Logger. Coexists with the bulk CSV dump under
	// Settings → Logs above — that's a raw dump per player; this is
	// targeted queries with shaped results.

	/**
	 * Query definitions: label, allowed filter keys, result columns.
	 * Single source of truth used by the form, the result renderer,
	 * the validator, and the CSV streamer.
	 */
	private const LOGS_QUERIES = [
		'distinct_viewers' => [
			'label'   => 'Distinct viewers in date range',
			'needs'   => [ 'player_id', 'since', 'until' ],
			'columns' => [ 'user_id', 'visitor_hash', 'first_seen', 'last_seen', 'event_count' ],
		],
		'user_engagement' => [
			'label'   => 'User engagement timeline',
			'needs'   => [ 'player_id', 'user_id' ],
			'columns' => [ 'created_at', 'event', 'meta' ],
		],
		'concurrency' => [
			'label'   => 'Concurrency window (count of distinct viewers)',
			'needs'   => [ 'player_id', 'since', 'until' ],
			'columns' => [ 'distinct_viewers' ],
		],
		'unauthorized' => [
			'label'   => 'Unauthorized access (auth\'d viewers not in access groups)',
			'needs'   => [ 'player_id' ],
			'columns' => [ 'user_id', 'event_count', 'distinct_networks', 'first_seen', 'last_seen' ],
		],
		'session_sharing' => [
			'label'   => 'Session sharing (N+ networks/day)',
			'needs'   => [ 'player_id', 'on' ],
			'columns' => [ 'user_id', 'network_count', 'event_count' ],
		],
		'anomalous_seeking' => [
			'label'   => 'Anomalous seeking (seek bursts > N/minute)',
			'needs'   => [],
			'columns' => [ 'player_id', 'user_id', 'visitor_hash', 'seeks_in_minute', 'window_start' ],
		],
	];

	public function render_logs_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;

		$filters    = $this->parse_logs_filters();
		// GET fallback for query_type lets anomaly alert emails deep-link to
		// the right form preset. No auto-run on GET — only the st_logs_run
		// POST button triggers a query, so the admin always applies their
		// own click + nonce check before any data is read.
		$query_type = sanitize_key( $_POST['st_query_type'] ?? $_GET['st_query_type'] ?? '' );
		$results    = null;
		$error      = null;

		if ( isset( $_POST['st_logs_run'] ) ) {
			check_admin_referer( 'stemple_logs' );
			$error = $this->validate_logs_query( $query_type, $filters );
			if ( ! $error ) {
				$results = $this->run_logs_query( $query_type, $filters );
				if ( $results === null ) {
					$error = 'Query failed — check the date inputs and try again.';
				}
			}
		}

		?>
		<div class="wrap">
			<h1>Stemple Logs Explorer</h1>
			<p class="description" style="max-width:60em;">
				Run targeted forensic queries over the privacy-compliant log table.
				For a bulk per-player CSV dump, use <a href="<?php echo esc_url( admin_url( 'admin.php?page=stemple-settings' ) ); ?>">Settings → Logs</a>.
			</p>

			<?php if ( $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<?php $this->render_logs_filter_form( $filters, $query_type ); ?>

			<?php if ( $results !== null ) $this->render_logs_results( $query_type, $results, $filters ); ?>
		</div>
		<?php
	}

	private function render_logs_filter_form( array $f, string $selected_type ): void {
		$players = Stemple_CPT::get_all();
		?>
		<form method="post">
			<?php wp_nonce_field( 'stemple_logs' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="st-query-type">Query</label></th>
					<td>
						<select id="st-query-type" name="st_query_type">
							<option value="">— pick a query —</option>
							<?php foreach ( self::LOGS_QUERIES as $key => $def ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected_type, $key ); ?>>
									<?php echo esc_html( $def['label'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="st-logs-player">Player</label></th>
					<td>
						<select id="st-logs-player" name="player_id">
							<option value="0">— any / not applicable —</option>
							<?php foreach ( $players as $p ) : ?>
								<option value="<?php echo esc_attr( $p['id'] ); ?>" <?php selected( $f['player_id'], $p['id'] ); ?>>
									<?php echo esc_html( $p['title'] ); ?> (#<?php echo (int) $p['id']; ?>)
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description">Required for all queries except <em>Anomalous seeking</em> (which scans across players).</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Date range</th>
					<td>
						<label>From <input type="date" name="since" value="<?php echo esc_attr( $f['since'] ); ?>"></label>
						<label style="margin-left:1em;">to <input type="date" name="until" value="<?php echo esc_attr( $f['until'] ); ?>"></label>
						<p class="description">Used by <em>Distinct viewers</em> and <em>Concurrency window</em>. Inclusive; site-local time.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="st-logs-on">On date</label></th>
					<td>
						<input type="date" id="st-logs-on" name="on" value="<?php echo esc_attr( $f['on'] ); ?>">
						<p class="description">Used by <em>Session sharing</em>. Single day, site-local.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="st-logs-user">User ID</label></th>
					<td>
						<input type="number" id="st-logs-user" name="user_id" min="0" step="1" value="<?php echo $f['user_id'] ? esc_attr( $f['user_id'] ) : ''; ?>" class="small-text">
						<p class="description">Used by <em>User engagement</em>. Find in <a href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>">Users</a>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Thresholds</th>
					<td>
						<label>Session-sharing networks/day ≥
							<input type="number" name="share_threshold" min="1" step="1" value="<?php echo esc_attr( $f['share_threshold'] ); ?>" class="small-text">
						</label>
						<br>
						<label>Anomalous seeks/minute &gt;
							<input type="number" name="seek_threshold" min="1" step="1" value="<?php echo esc_attr( $f['seek_threshold'] ); ?>" class="small-text" style="margin-top:6px;">
						</label>
						<p class="description">Defaults: 3 networks/day, 20 seeks/minute.</p>
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" name="st_logs_run" value="1" class="button button-primary">Run query</button>
				<button type="submit" name="st_logs_download" value="1" class="button">Download CSV</button>
			</p>
		</form>
		<?php
	}

	private function render_logs_results( string $type, array $rows, array $filters ): void {
		$def     = self::LOGS_QUERIES[ $type ] ?? null;
		if ( ! $def ) return;
		$columns = $def['columns'];
		?>
		<h2 class="title"><?php echo esc_html( $def['label'] ); ?></h2>
		<?php if ( empty( $rows ) ) : ?>
			<p><em>No matching records.</em></p>
			<?php return; endif; ?>
		<p><?php echo (int) count( $rows ); ?> row<?php echo count( $rows ) === 1 ? '' : 's'; ?>.</p>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<?php foreach ( $columns as $c ) : ?>
						<th><?php echo esc_html( $c ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<?php foreach ( $columns as $c ) : ?>
							<td><?php echo $this->format_logs_cell( $c, $r[ $c ] ?? null ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Cell-level display formatting. Hashes truncate to a 12-char prefix
	 * with the full value in the title attribute. user_id and player_id
	 * link to their WP edit screens where possible. Everything else is
	 * straight esc_html.
	 *
	 * Returns pre-escaped HTML — the caller echoes it directly, so any
	 * branch that interpolates raw data must escape inline.
	 */
	private function format_logs_cell( string $column, $value ): string {
		if ( $value === null || $value === '' ) return '—';

		switch ( $column ) {
			case 'visitor_hash':
			case 'network_hash':
				$full = (string) $value;
				return '<code title="' . esc_attr( $full ) . '">' . esc_html( substr( $full, 0, 12 ) . '…' ) . '</code>';

			case 'user_id':
				$uid  = (int) $value;
				if ( ! $uid ) return '—';
				$user = get_userdata( $uid );
				if ( ! $user ) return esc_html( (string) $uid );
				$url  = get_edit_user_link( $uid );
				return '<a href="' . esc_url( $url ) . '">' . esc_html( $user->display_name ) . '</a> <span class="description">(#' . $uid . ')</span>';

			case 'player_id':
				$pid = (int) $value;
				if ( ! $pid ) return esc_html( (string) $value );
				$post = get_post( $pid );
				if ( ! $post || $post->post_type !== Stemple_CPT::POST_TYPE ) return esc_html( (string) $pid );
				$url  = admin_url( 'admin.php?page=stemple&action=edit&post=' . $pid );
				return '<a href="' . esc_url( $url ) . '">' . esc_html( $post->post_title ) . '</a> <span class="description">(#' . $pid . ')</span>';

			case 'meta':
				return '<code>' . esc_html( (string) $value ) . '</code>';

			default:
				return esc_html( (string) $value );
		}
	}

	/**
	 * Pull and normalize the filter inputs from $_POST. Defaults to the
	 * last 7 days for the date range and today for the single-day field.
	 * Threshold defaults: 3 networks/day, 20 seeks/min.
	 * No DateTime parsing here — that's done lazily in run_logs_query so
	 * invalid input surfaces as a validation error rather than a crash.
	 */
	private function parse_logs_filters(): array {
		$today    = current_time( 'Y-m-d' );
		$week_ago = gmdate( 'Y-m-d', strtotime( '-7 days', strtotime( $today ) ) );

		// POST first (form submission), GET fallback for the *safe-to-leak*
		// fields so email deep-links from anomaly alerts can pre-fill the
		// form. user_id and thresholds are POST-only: they carry subject
		// info / detection-sensitivity hints we don't want surfacing in
		// shareable URLs — treat the link as potentially public.
		return [
			'player_id'       => (int) ( $_POST['player_id'] ?? $_GET['player_id'] ?? 0 ),
			'user_id'         => isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0,
			'since'           => sanitize_text_field( $_POST['since'] ?? $_GET['since'] ?? $week_ago ),
			'until'           => sanitize_text_field( $_POST['until'] ?? $_GET['until'] ?? $today ),
			'on'              => sanitize_text_field( $_POST['on']    ?? $_GET['on']    ?? $today ),
			'share_threshold' => isset( $_POST['share_threshold'] ) ? max( 1, (int) $_POST['share_threshold'] ) : 3,
			'seek_threshold'  => isset( $_POST['seek_threshold'] )  ? max( 1, (int) $_POST['seek_threshold'] )  : 20,
		];
	}

	/**
	 * Returns null if the query/filters combination is valid; otherwise an
	 * error string suitable for display in a notice.
	 */
	private function validate_logs_query( string $type, array $f ): ?string {
		if ( ! isset( self::LOGS_QUERIES[ $type ] ) ) {
			return 'Pick a query type.';
		}
		$needs = self::LOGS_QUERIES[ $type ]['needs'];
		if ( in_array( 'player_id', $needs, true ) && empty( $f['player_id'] ) ) {
			return 'This query needs a player. Pick one from the dropdown.';
		}
		if ( in_array( 'user_id', $needs, true ) && empty( $f['user_id'] ) ) {
			return 'This query needs a user ID.';
		}
		if ( in_array( 'since', $needs, true ) && $f['since'] > $f['until'] ) {
			return 'Date range is inverted — start is after end.';
		}
		return null;
	}

	/**
	 * Dispatch to the matching Stemple_Logger helper. Returns the row
	 * list on success, null on a thrown exception (typically an invalid
	 * date string slipping past parse_logs_filters' sanitize-only step).
	 *
	 * Concurrency is the only helper that returns a scalar; we wrap it as
	 * a single-row array so render_logs_results can stay column-driven.
	 */
	private function run_logs_query( string $type, array $f ): ?array {
		try {
			$tz = wp_timezone();
			switch ( $type ) {
				case 'distinct_viewers':
					return Stemple_Logger::find_distinct_viewers(
						$f['player_id'],
						new DateTimeImmutable( $f['since'] . ' 00:00:00', $tz ),
						new DateTimeImmutable( $f['until'] . ' 23:59:59', $tz )
					);
				case 'user_engagement':
					return Stemple_Logger::user_engagement( $f['user_id'], $f['player_id'] );
				case 'concurrency':
					$count = Stemple_Logger::concurrency_window(
						$f['player_id'],
						new DateTimeImmutable( $f['since'] . ' 00:00:00', $tz ),
						new DateTimeImmutable( $f['until'] . ' 23:59:59', $tz )
					);
					return [ [ 'distinct_viewers' => $count ] ];
				case 'unauthorized':
					return Stemple_Logger::detect_unauthorized_access( $f['player_id'] );
				case 'session_sharing':
					return Stemple_Logger::detect_session_sharing(
						$f['player_id'],
						$f['share_threshold'],
						new DateTimeImmutable( $f['on'], $tz )
					);
				case 'anomalous_seeking':
					return Stemple_Logger::detect_anomalous_seeking( $f['seek_threshold'] );
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		return null;
	}

	private function stream_logs_csv( string $type, array $filters ): void {
		$def  = self::LOGS_QUERIES[ $type ] ?? null;
		if ( ! $def ) wp_die( 'Unknown query type', 400 );

		$rows = $this->run_logs_query( $type, $filters );
		if ( $rows === null ) wp_die( 'Query failed — check the date inputs', 400 );

		$filename = 'stemple_logs_' . sanitize_key( $type ) . '_' . gmdate( 'Ymd_His' ) . '.csv';
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, $def['columns'] );
		foreach ( $rows as $r ) {
			$line = [];
			foreach ( $def['columns'] as $c ) {
				$line[] = $r[ $c ] ?? '';
			}
			fputcsv( $out, $line );
		}
		fclose( $out );
		exit;
	}
}
