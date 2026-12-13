<?php
/**
 * Tools → WP Site Mover screen.
 *
 * @package WPSiteMover
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen and its form handlers.
 */
class WPSM_Admin {

	const SLUG = 'wp-site-mover';
	const CAP  = 'manage_options';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		foreach ( array( 'build_package', 'delete_package', 'download', 'send_changes', 'receive_upload', 'save_receive', 'save_remote', 'test_remote', 'save_settings', 'export_settings', 'import_settings', 'send_settings' ) as $action ) {
			add_action( 'admin_post_wpsm_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( WPSM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the menu entry.
	 */
	public static function menu() {
		add_management_page( __( 'WP Site Mover', 'wp-site-mover' ), __( 'WP Site Mover', 'wp-site-mover' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins screen link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open', 'wp-site-mover' ) . '</a>' );
		return $links;
	}

	/**
	 * Screen URL.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = 'package' ) {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'tools.php' )
		);
	}

	/**
	 * Checks capability and nonce for a handler.
	 *
	 * @param string $action Action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wp-site-mover' ), 403 );
		}
		check_admin_referer( 'wpsm_' . $action );
	}

	/**
	 * Stores a notice and redirects back.
	 *
	 * @param string   $tab      Tab.
	 * @param string   $type     success|error|warning.
	 * @param string   $message  Message.
	 * @param string[] $details  Detail lines.
	 */
	private static function back( $tab, $type, $message, array $details = array() ) {
		set_transient(
			'wpsm_notice_' . get_current_user_id(),
			compact( 'type', 'message', 'details' ),
			300
		);
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/* ---------------------------------------------------------------- */

	/**
	 * Build a full package.
	 */
	public static function handle_build_package() {
		self::guard( 'build_package' );
		try {
			$p = WPSM_Package::build();
			/* translators: 1: file count, 2: size */
			self::back( 'package', 'success', sprintf( __( 'Package built: %1$s files, %2$s. Download both the archive and installer.php below.', 'wp-site-mover' ), number_format_i18n( $p['files'] ), size_format( $p['size'] ) ) );
		} catch ( Throwable $e ) {
			self::back( 'package', 'error', $e->getMessage() );
		}
	}

	/**
	 * Delete a package.
	 */
	public static function handle_delete_package() {
		self::guard( 'delete_package' );
		WPSM_Package::delete( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' );
		self::back( 'package', 'success', __( 'Package deleted.', 'wp-site-mover' ) );
	}

	/**
	 * Download a package file.
	 */
	public static function handle_download() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wp-site-mover' ), 403 );
		}
		check_admin_referer( 'wpsm_download' );
		$id   = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$part = isset( $_GET['part'] ) ? sanitize_key( wp_unslash( $_GET['part'] ) ) : '';
		WPSM_Package::send( $id, $part );
	}

	/**
	 * Build a change bundle, then download it or push it.
	 */
	public static function handle_send_changes() {
		self::guard( 'send_changes' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$opts = array(
			'areas'     => isset( $_POST['areas'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['areas'] ) ) : array(),
			'all_files' => ! empty( $_POST['all_files'] ),
			'posts'     => isset( $_POST['posts'] ) ? array_map( 'absint', (array) $_POST['posts'] ) : array(),
			'menus'     => isset( $_POST['menus'] ) ? array_map( 'absint', (array) $_POST['menus'] ) : array(),
			'options'   => isset( $_POST['options'] ) ? array_map( 'sanitize_key', wp_unslash( (array) $_POST['options'] ) ) : array(),
		);
		$mode = isset( $_POST['mode'] ) && 'push' === $_POST['mode'] ? 'push' : 'download';
		// phpcs:enable

		try {
			$bundle = WPSM_Changes::build( $opts );
			$s      = $bundle['summary'];
			if ( ! $s['files'] && ! $s['deleted'] && ! $s['posts'] && ! $s['menus'] && ! $s['options'] ) {
				wp_delete_file( $bundle['path'] );
				self::back( 'changes', 'warning', __( 'Nothing to send: no changed files in the ticked areas and no content or settings ticked.', 'wp-site-mover' ) );
			}
			if ( 'push' === $mode ) {
				try {
					$report = WPSM_Remote::push( $bundle['path'] );
				} finally {
					wp_delete_file( $bundle['path'] );
				}
				WPSM_Changes::record_baseline( $bundle['areas'] );
				$details = array_merge( (array) ( $report['log'] ?? array() ), array_map( fn( $w ) => '⚠ ' . $w, (array) ( $report['warnings'] ?? array() ) ) );
				self::back( 'changes', empty( $report['warnings'] ) ? 'success' : 'warning', __( 'Changes pushed.', 'wp-site-mover' ), $details );
			}
			WPSM_Changes::record_baseline( $bundle['areas'] );
			$path = $bundle['path'];
			register_shutdown_function(
				function () use ( $path ) {
					if ( file_exists( $path ) ) {
						wp_delete_file( $path );
					}
				}
			);
			WPSM_Package::stream( $path, basename( $path ), 'application/zip' );
		} catch ( Throwable $e ) {
			self::back( 'changes', 'error', $e->getMessage() );
		}
	}

	/**
	 * Apply an uploaded bundle.
	 */
	public static function handle_receive_upload() {
		self::guard( 'receive_upload' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = isset( $_FILES['bundle'] ) ? $_FILES['bundle'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'receive', 'error', __( 'Upload failed. The file may be bigger than this server allows; use a connected push instead.', 'wp-site-mover' ) );
		}
		$path = WPSM_Storage::path( 'incoming_' . WPSM_Files::token( 8 ) . '.zip' );
		move_uploaded_file( $file['tmp_name'], $path );
		try {
			$report  = WPSM_Receiver::apply_file( $path );
			$details = array_merge( $report['log'], array_map( fn( $w ) => '⚠ ' . $w, $report['warnings'] ) );
			self::back( 'receive', $report['warnings'] ? 'warning' : 'success', __( 'Changes applied.', 'wp-site-mover' ), $details );
		} catch ( Throwable $e ) {
			self::back( 'receive', 'error', $e->getMessage() );
		} finally {
			wp_delete_file( $path );
		}
	}

	/**
	 * Receiving on/off and key.
	 */
	public static function handle_save_receive() {
		self::guard( 'save_receive' );
		$s       = WPSM_Remote::settings();
		$changes = array( 'receive_enabled' => ! empty( $_POST['receive_enabled'] ) );
		if ( ! empty( $_POST['regenerate'] ) || ( $changes['receive_enabled'] && ! $s['receive_key'] ) ) {
			$changes['receive_key'] = WPSM_Remote::new_key();
		}
		WPSM_Remote::save_settings( $changes );
		self::back( 'receive', 'success', __( 'Saved.', 'wp-site-mover' ) );
	}

	/**
	 * Connected site details.
	 */
	public static function handle_save_remote() {
		self::guard( 'save_remote' );
		$changes = array( 'remote_url' => isset( $_POST['remote_url'] ) ? esc_url_raw( wp_unslash( $_POST['remote_url'] ) ) : '' );
		$key     = isset( $_POST['remote_key'] ) ? sanitize_text_field( wp_unslash( $_POST['remote_key'] ) ) : '';
		if ( '' !== $key ) {
			$changes['remote_key'] = $key;
		}
		WPSM_Remote::save_settings( $changes );
		self::test_and_back();
	}

	/**
	 * Test the connection.
	 */
	public static function handle_test_remote() {
		self::guard( 'test_remote' );
		self::test_and_back();
	}

	/**
	 * Save the folders to ignore.
	 */
	public static function handle_save_settings() {
		self::guard( 'save_settings' );
		$raw = isset( $_POST['excludes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excludes'] ) ) : '';
		$s   = WPSM_Settings::save( array( 'excludes' => $raw ) );
		/* translators: %d: number of paths */
		self::back( 'settings', 'success', sprintf( _n( 'Saved. %d path is ignored.', 'Saved. %d paths are ignored.', count( $s['excludes'] ), 'wp-site-mover' ), count( $s['excludes'] ) ) );
	}

	/**
	 * Download the settings as a JSON file.
	 */
	public static function handle_export_settings() {
		self::guard( 'export_settings' );
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wp-site-mover-settings-' . $host . '.json"' );
		echo wp_json_encode( WPSM_Settings::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * Import settings from an uploaded JSON file.
	 */
	public static function handle_import_settings() {
		self::guard( 'import_settings' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = isset( $_FILES['settings_file'] ) ? $_FILES['settings_file'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'settings', 'error', __( 'Upload failed. Choose a settings file exported from WP Site Mover.', 'wp-site-mover' ) );
		}
		try {
			$data = json_decode( (string) file_get_contents( $file['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$s    = WPSM_Settings::import( $data );
			/* translators: %d: number of paths */
			self::back( 'settings', 'success', sprintf( _n( 'Settings imported. %d path is ignored.', 'Settings imported. %d paths are ignored.', count( $s['excludes'] ), 'wp-site-mover' ), count( $s['excludes'] ) ) );
		} catch ( Throwable $e ) {
			self::back( 'settings', 'error', $e->getMessage() );
		}
	}

	/**
	 * Send the settings to the connected site.
	 */
	public static function handle_send_settings() {
		self::guard( 'send_settings' );
		try {
			WPSM_Remote::push_settings();
			$host = wp_parse_url( WPSM_Remote::settings()['remote_url'], PHP_URL_HOST );
			/* translators: %s: site address */
			self::back( 'settings', 'success', sprintf( __( 'Settings sent to %s.', 'wp-site-mover' ), $host ) );
		} catch ( Throwable $e ) {
			self::back( 'settings', 'error', $e->getMessage() );
		}
	}

	/**
	 * Pings the connected site and reports.
	 */
	private static function test_and_back() {
		try {
			$info = WPSM_Remote::call( 'ping' );
			/* translators: 1: site name, 2: address */
			self::back( 'changes', 'success', sprintf( __( 'Connected to "%1$s" (%2$s).', 'wp-site-mover' ), $info['name'], $info['home'] ) );
		} catch ( Throwable $e ) {
			self::back( 'changes', 'error', $e->getMessage() );
		}
	}

	/* ---------------------------------------------------------------- */

	/**
	 * Renders the screen.
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'package';
		$tabs = array(
			'package'  => __( 'Full copy', 'wp-site-mover' ),
			'changes'  => __( 'Send changes', 'wp-site-mover' ),
			'receive'  => __( 'Receive changes', 'wp-site-mover' ),
			'settings' => __( 'Settings', 'wp-site-mover' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'package';

		echo '<div class="wrap wpsm-wrap"><h1>' . esc_html__( 'WP Site Mover', 'wp-site-mover' ) . '</h1>';
		self::styles();
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'render_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Shows the stored notice.
	 */
	private static function notice() {
		$key    = 'wpsm_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%s"><p><strong>%s</strong></p>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
		if ( $notice['details'] ) {
			echo '<ul class="wpsm-log">';
			foreach ( $notice['details'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Screen styles.
	 */
	private static function styles() {
		echo '<style>
			.wpsm-wrap .card{max-width:960px}
			.wpsm-steps li{margin-bottom:.4em}
			.wpsm-key{font-family:monospace;font-size:14px;background:#f0f0f1;padding:2px 6px;border-radius:3px;user-select:all}
			.wpsm-log{list-style:disc;margin-left:2em}
			.wpsm-areas label,.wpsm-groups label{display:block;margin:.3em 0}
			.wpsm-badge{display:inline-block;background:#dff0d8;color:#1e4620;border-radius:10px;padding:0 8px;font-size:12px}
			.wpsm-posts{max-height:420px;overflow:auto;border:1px solid #dcdcde;background:#fff}
			.wpsm-posts table{border:0}
			.wpsm-count{color:#646970}
		</style>';
	}

	/**
	 * Full copy tab.
	 */
	private static function render_package() {
		$packages = WPSM_Package::all();
		echo '<div class="card"><h2>' . esc_html__( 'Make a full copy of this site', 'wp-site-mover' ) . '</h2>';
		echo '<p>' . esc_html__( 'Packs every file and the whole database into one archive, plus an installer.php that sets the copy up on any host. No WordPress needed there first.', 'wp-site-mover' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'' . esc_js( __( 'Building… keep this page open', 'wp-site-mover' ) ) . '\';">';
		wp_nonce_field( 'wpsm_build_package' );
		echo '<input type="hidden" name="action" value="wpsm_build_package"><button class="button button-primary button-hero">' . esc_html__( 'Build package', 'wp-site-mover' ) . '</button></form>';
		echo '<details><summary>' . esc_html__( 'How to move the site to a host', 'wp-site-mover' ) . '</summary><ol class="wpsm-steps">';
		echo '<li>' . esc_html__( 'In your hosting panel, create an empty MySQL database and a user for it. Note the name, user, password and host.', 'wp-site-mover' ) . '</li>';
		echo '<li>' . esc_html__( 'Upload the archive and installer.php to the empty folder for the site (usually public_html), by FTP or the host\'s file manager.', 'wp-site-mover' ) . '</li>';
		echo '<li>' . esc_html__( 'Open https://your-domain/installer.php, enter the install key shown below and the database details, and press Install.', 'wp-site-mover' ) . '</li>';
		echo '<li>' . esc_html__( 'Log in with your usual username and password, then press "Delete installer files" on the last screen.', 'wp-site-mover' ) . '</li>';
		echo '</ol></details></div>';

		if ( ! $packages ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Packages', 'wp-site-mover' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Built', 'wp-site-mover' ) . '</th><th>' . esc_html__( 'Size', 'wp-site-mover' ) . '</th><th>' . esc_html__( 'Install key', 'wp-site-mover' ) . '</th><th>' . esc_html__( 'Download', 'wp-site-mover' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $packages as $p ) {
			$dl = function ( $part ) use ( $p ) {
				return wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'wpsm_download',
							'id'     => $p['id'],
							'part'   => $part,
						),
						admin_url( 'admin-post.php' )
					),
					'wpsm_download'
				);
			};
			echo '<tr><td>' . esc_html( get_date_from_gmt( $p['created'], 'j M Y, H:i' ) ) . '<br><span class="wpsm-count">' . esc_html( sprintf( /* translators: 1: files, 2: tables */ __( '%1$s files, %2$s tables', 'wp-site-mover' ), number_format_i18n( $p['files'] ), $p['tables'] ) ) . '</span></td>';
			echo '<td>' . esc_html( size_format( $p['size'] ) ) . '</td>';
			echo '<td><span class="wpsm-key">' . esc_html( $p['key'] ) . '</span></td>';
			echo '<td><a class="button button-primary" href="' . esc_url( $dl( 'archive' ) ) . '">' . esc_html__( 'Archive', 'wp-site-mover' ) . '</a> <a class="button" href="' . esc_url( $dl( 'installer' ) ) . '">installer.php</a></td>';
			echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpsm_delete_package' );
			echo '<input type="hidden" name="action" value="wpsm_delete_package"><input type="hidden" name="id" value="' . esc_attr( $p['id'] ) . '"><button class="button-link button-link-delete">' . esc_html__( 'Delete', 'wp-site-mover' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Archives contain your database, including password hashes. Delete old ones you no longer need.', 'wp-site-mover' ) . '</p>';
	}

	/**
	 * Send changes tab.
	 */
	private static function render_changes() {
		$s        = WPSM_Remote::settings();
		$baseline = WPSM_Changes::baseline();
		$since    = $baseline['time'];

		// Connection.
		echo '<div class="card"><h2>' . esc_html__( 'Connected site', 'wp-site-mover' ) . '</h2>';
		echo '<p>' . esc_html__( 'Optional. On the other site, open Tools → WP Site Mover → Receive changes, turn receiving on and copy its connection key here. Without a connection you can download a change file and upload it there instead.', 'wp-site-mover' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_save_remote' );
		echo '<input type="hidden" name="action" value="wpsm_save_remote"><table class="form-table"><tr><th><label for="wpsm-remote-url">' . esc_html__( 'Site address', 'wp-site-mover' ) . '</label></th><td><input id="wpsm-remote-url" class="regular-text" type="url" name="remote_url" placeholder="https://example.org" value="' . esc_attr( $s['remote_url'] ) . '"></td></tr>';
		echo '<tr><th><label for="wpsm-remote-key">' . esc_html__( 'Connection key', 'wp-site-mover' ) . '</label></th><td><input id="wpsm-remote-key" class="regular-text" type="password" name="remote_key" autocomplete="off" placeholder="' . esc_attr( $s['remote_key'] ? __( 'Saved (leave blank to keep)', 'wp-site-mover' ) : 'wpsmk_…' ) . '"></td></tr></table>';
		echo '<button class="button">' . esc_html__( 'Save and test connection', 'wp-site-mover' ) . '</button></form></div>';

		// What to send.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_send_changes' );
		echo '<input type="hidden" name="action" value="wpsm_send_changes">';
		echo '<h2>' . esc_html__( 'What to send', 'wp-site-mover' ) . '</h2>';
		if ( $since ) {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'Changes are counted since the last package or send: %s.', 'wp-site-mover' ), get_date_from_gmt( $since, 'j M Y, H:i' ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Nothing sent yet, so every file counts as changed. Build a full package first if the other site is a copy of this one.', 'wp-site-mover' ) . '</p>';
		}

		// Files.
		echo '<div class="card"><h3>' . esc_html__( 'Files', 'wp-site-mover' ) . '</h3><div class="wpsm-areas">';
		$active = array( 'themes/' . get_stylesheet() );
		foreach ( WPSM_Changes::areas() as $area => $label ) {
			$c     = WPSM_Changes::file_changes( array( $area ) );
			$count = count( $c['changed'] ) + count( $c['deleted'] );
			$check = $count && ( in_array( $area, $active, true ) || 'uploads' === $area );
			printf(
				'<label><input type="checkbox" name="areas[]" value="%s"%s> %s <span class="wpsm-count">%s</span></label>',
				esc_attr( $area ),
				checked( $check, true, false ),
				esc_html( $label ),
				esc_html( $count ? sprintf( /* translators: %d: count */ _n( '%d changed file', '%d changed files', $count, 'wp-site-mover' ), $count ) : __( 'no changes', 'wp-site-mover' ) )
			);
		}
		echo '</div><label><input type="checkbox" name="all_files" value="1"> ' . esc_html__( 'Send every file in the ticked areas, not only changed ones', 'wp-site-mover' ) . '</label></div>';

		// Content.
		echo '<div class="card"><h3>' . esc_html__( 'Pages, posts and blocks', 'wp-site-mover' ) . '</h3><p class="description">' . esc_html__( 'Images they use are sent with them. Comments and users are never sent.', 'wp-site-mover' ) . '</p><div class="wpsm-posts"><table class="widefat striped"><tbody>';
		foreach ( WPSM_Changes::recent_posts() as $post ) {
			$changed = ! $since || $post->post_modified_gmt > $since;
			$type    = get_post_type_object( $post->post_type );
			printf(
				'<tr><td style="width:2em"><input type="checkbox" name="posts[]" value="%d" id="wpsm-p-%1$d"%s></td><td><label for="wpsm-p-%1$d">%s</label> %s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				(int) $post->ID,
				checked( $changed && $since, true, false ),
				esc_html( $post->post_title ? $post->post_title : __( '(no title)', 'wp-site-mover' ) ),
				$changed && $since ? '<span class="wpsm-badge">' . esc_html__( 'changed', 'wp-site-mover' ) . '</span>' : '',
				esc_html( $type ? $type->labels->singular_name : $post->post_type ),
				esc_html( $post->post_status ),
				esc_html( get_date_from_gmt( $post->post_modified_gmt, 'j M Y, H:i' ) )
			);
		}
		echo '</tbody></table></div></div>';

		// Menus and settings.
		echo '<div class="card wpsm-groups"><h3>' . esc_html__( 'Menus', 'wp-site-mover' ) . '</h3>';
		$menus = wp_get_nav_menus();
		if ( ! $menus ) {
			echo '<p>' . esc_html__( 'No menus.', 'wp-site-mover' ) . '</p>';
		}
		foreach ( $menus as $menu ) {
			printf( '<label><input type="checkbox" name="menus[]" value="%d"> %s <span class="wpsm-count">(%d)</span></label>', (int) $menu->term_id, esc_html( $menu->name ), (int) $menu->count );
		}
		echo '<p class="description">' . esc_html__( 'A sent menu replaces the menu with the same name on the other site. Pages it links to must be on that site or ticked above.', 'wp-site-mover' ) . '</p>';
		echo '<h3>' . esc_html__( 'Settings', 'wp-site-mover' ) . '</h3>';
		foreach ( WPSM_Changes::option_groups() as $key => $label ) {
			printf( '<label><input type="checkbox" name="options[]" value="%s"> %s</label>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</div>';

		echo '<p class="submit">';
		if ( $s['remote_url'] && $s['remote_key'] ) {
			/* translators: %s: site address */
			echo '<button class="button button-primary button-hero" name="mode" value="push">' . esc_html( sprintf( __( 'Push to %s', 'wp-site-mover' ), wp_parse_url( $s['remote_url'], PHP_URL_HOST ) ) ) . '</button> ';
		}
		echo '<button class="button button-hero" name="mode" value="download">' . esc_html__( 'Download change file', 'wp-site-mover' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Receive tab.
	 */
	private static function render_receive() {
		$s = WPSM_Remote::settings();
		echo '<div class="card"><h2>' . esc_html__( 'Upload a change file', 'wp-site-mover' ) . '</h2>';
		echo '<p>' . esc_html__( 'Applies a change file made on another site with Send changes. Only what it contains is touched: users, comments and content that only exists here stay as they are.', 'wp-site-mover' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_receive_upload' );
		echo '<input type="hidden" name="action" value="wpsm_receive_upload"><input type="file" name="bundle" accept=".zip" required> <button class="button button-primary">' . esc_html__( 'Apply changes', 'wp-site-mover' ) . '</button></form>';
		/* translators: %s: size */
		echo '<p class="description">' . esc_html( sprintf( __( 'This server accepts uploads up to %s.', 'wp-site-mover' ), size_format( wp_max_upload_size() ) ) ) . '</p></div>';

		echo '<div class="card"><h2>' . esc_html__( 'Let another site push changes here', 'wp-site-mover' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_save_receive' );
		echo '<input type="hidden" name="action" value="wpsm_save_receive">';
		echo '<p><label><input type="checkbox" name="receive_enabled" value="1"' . checked( $s['receive_enabled'], true, false ) . '> ' . esc_html__( 'Allow pushes from a site that has this connection key', 'wp-site-mover' ) . '</label></p>';
		if ( $s['receive_enabled'] && $s['receive_key'] ) {
			echo '<p>' . esc_html__( 'Connection key:', 'wp-site-mover' ) . ' <span class="wpsm-key">' . esc_html( $s['receive_key'] ) . '</span></p>';
			echo '<p class="description">' . esc_html__( 'Anyone with this key can change this site\'s content. Keep it private, and turn receiving off when you are not using it.', 'wp-site-mover' ) . '</p>';
			echo '<p><label><input type="checkbox" name="regenerate" value="1"> ' . esc_html__( 'Make a new key (the old one stops working)', 'wp-site-mover' ) . '</label></p>';
		}
		echo '<button class="button">' . esc_html__( 'Save', 'wp-site-mover' ) . '</button></form></div>';
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s = WPSM_Settings::get();
		echo '<div class="card"><h2>' . esc_html__( 'Folders and files to ignore', 'wp-site-mover' ) . '</h2>';
		echo '<p>' . esc_html__( 'Anything listed here is left out of full packages and change files, and is never written or deleted when this site receives changes.', 'wp-site-mover' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_save_settings' );
		echo '<input type="hidden" name="action" value="wpsm_save_settings">';
		echo '<p><label for="wpsm-excludes" class="screen-reader-text">' . esc_html__( 'Paths to ignore', 'wp-site-mover' ) . '</label>';
		echo '<textarea id="wpsm-excludes" name="excludes" rows="8" class="large-text code" placeholder="wp-content/uploads/big-videos&#10;wp-content/backups">' . esc_textarea( implode( "\n", $s['excludes'] ) ) . '</textarea></p>';
		/* translators: %s: example path */
		echo '<p class="description">' . esc_html( sprintf( __( 'One path per line, relative to the WordPress folder, for example %s. A folder covers everything inside it. Lines starting with # are ignored.', 'wp-site-mover' ), WPSM_Storage::content_rel() . '/uploads/big-videos' ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Always left out:', 'wp-site-mover' ) . ' <code>' . implode( '</code>, <code>', array_map( 'esc_html', array_diff( WPSM_Storage::excludes(), $s['excludes'] ) ) ) . '</code>, ' . esc_html__( 'and version control and node_modules folders.', 'wp-site-mover' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'wp-site-mover' ) . '</button></p></form></div>';

		$r = WPSM_Remote::settings();
		echo '<div class="card"><h2>' . esc_html__( 'Copy these settings to another site', 'wp-site-mover' ) . '</h2>';
		echo '<p>' . esc_html__( 'Moves the settings on this tab only. Connection addresses and keys stay on each site.', 'wp-site-mover' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'wpsm_export_settings' );
		echo '<input type="hidden" name="action" value="wpsm_export_settings"><button class="button">' . esc_html__( 'Export settings file', 'wp-site-mover' ) . '</button></form>';
		if ( $r['remote_url'] && $r['remote_key'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
			wp_nonce_field( 'wpsm_send_settings' );
			/* translators: %s: site address */
			echo '<input type="hidden" name="action" value="wpsm_send_settings"><button class="button button-primary">' . esc_html( sprintf( __( 'Send to %s', 'wp-site-mover' ), wp_parse_url( $r['remote_url'], PHP_URL_HOST ) ) ) . '</button></form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Connect a site under Send changes to send settings to it directly.', 'wp-site-mover' ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'Import a settings file', 'wp-site-mover' ) . '</h3>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsm_import_settings' );
		echo '<input type="hidden" name="action" value="wpsm_import_settings"><input type="file" name="settings_file" accept=".json,application/json" required> <button class="button">' . esc_html__( 'Import', 'wp-site-mover' ) . '</button></form>';
		echo '<p class="description">' . esc_html__( 'Importing replaces the list of paths to ignore on this site.', 'wp-site-mover' ) . '</p></div>';
	}
}
