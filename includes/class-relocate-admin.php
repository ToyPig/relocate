<?php
/**
 * Tools → Relocate screen.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen and its form handlers.
 */
class Relocate_Admin {

	const SLUG = 'toypig-relocate';
	const CAP  = 'manage_options';

	/**
	 * Screen hook suffix.
	 *
	 * @var string|false
	 */
	private static $hook = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'build_package', 'delete_package', 'download', 'send_changes', 'receive_upload', 'save_receive', 'save_remote', 'test_remote', 'save_settings', 'export_settings', 'import_settings', 'send_settings' ) as $action ) {
			add_action( 'admin_post_relocate_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( RELOCATE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the menu entry.
	 */
	public static function menu() {
		self::$hook = add_management_page( __( 'ToyPig Relocate', 'toypig-relocate' ), __( 'Relocate', 'toypig-relocate' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins screen link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open', 'toypig-relocate' ) . '</a>' );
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
			wp_die( esc_html__( 'You are not allowed to do that.', 'toypig-relocate' ), 403 );
		}
		check_admin_referer( 'relocate_' . $action );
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
			'relocate_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'details' => $details,
			),
			300
		);
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/* ---------------------------------------------------------------- */

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Every handler below starts with self::guard() or check_admin_referer(), which verifies the nonce.

	/**
	 * Build a full package.
	 */
	public static function handle_build_package() {
		self::guard( 'build_package' );
		try {
			$p = Relocate_Package::build();
			/* translators: 1: file count, 2: size */
			self::back( 'package', 'success', sprintf( __( 'Package built: %1$s files, %2$s. Download both the archive and installer.php below.', 'toypig-relocate' ), number_format_i18n( $p['files'] ), size_format( $p['size'] ) ) );
		} catch ( Throwable $e ) {
			self::back( 'package', 'error', $e->getMessage() );
		}
	}

	/**
	 * Delete a package.
	 */
	public static function handle_delete_package() {
		self::guard( 'delete_package' );
		Relocate_Package::delete( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' );
		self::back( 'package', 'success', __( 'Package deleted.', 'toypig-relocate' ) );
	}

	/**
	 * Download a package file.
	 */
	public static function handle_download() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'toypig-relocate' ), 403 );
		}
		check_admin_referer( 'relocate_download' );
		$id   = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$part = isset( $_GET['part'] ) ? sanitize_key( wp_unslash( $_GET['part'] ) ) : '';
		Relocate_Package::send( $id, $part );
	}

	/**
	 * Build a change bundle, then download it or push it.
	 */
	public static function handle_send_changes() {
		self::guard( 'send_changes' );
		$opts = array(
			'areas'     => isset( $_POST['areas'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['areas'] ) ) : array(),
			'all_files' => ! empty( $_POST['all_files'] ),
			'posts'     => isset( $_POST['posts'] ) ? array_map( 'absint', (array) $_POST['posts'] ) : array(),
			'menus'     => isset( $_POST['menus'] ) ? array_map( 'absint', (array) $_POST['menus'] ) : array(),
			'options'   => isset( $_POST['options'] ) ? array_map( 'sanitize_key', wp_unslash( (array) $_POST['options'] ) ) : array(),
		);
		$mode = isset( $_POST['mode'] ) && 'push' === $_POST['mode'] ? 'push' : 'download';

		try {
			$bundle = Relocate_Changes::build( $opts );
			$s      = $bundle['summary'];
			if ( ! $s['files'] && ! $s['deleted'] && ! $s['posts'] && ! $s['menus'] && ! $s['options'] ) {
				wp_delete_file( $bundle['path'] );
				self::back( 'changes', 'warning', __( 'Nothing to send: no changed files in the ticked areas and no content or settings ticked.', 'toypig-relocate' ) );
			}
			if ( 'push' === $mode ) {
				try {
					$report = Relocate_Remote::push( $bundle['path'] );
				} finally {
					wp_delete_file( $bundle['path'] );
				}
				Relocate_Changes::record_baseline( $bundle['areas'] );
				$details = array_merge( (array) ( $report['log'] ?? array() ), array_map( fn( $w ) => '⚠ ' . $w, (array) ( $report['warnings'] ?? array() ) ) );
				self::back( 'changes', empty( $report['warnings'] ) ? 'success' : 'warning', __( 'Changes pushed.', 'toypig-relocate' ), $details );
			}
			Relocate_Changes::record_baseline( $bundle['areas'] );
			$path = $bundle['path'];
			register_shutdown_function(
				function () use ( $path ) {
					if ( file_exists( $path ) ) {
						wp_delete_file( $path );
					}
				}
			);
			Relocate_Package::stream( $path, basename( $path ), 'application/zip' );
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
			self::back( 'receive', 'error', __( 'Upload failed. The file may be bigger than this server allows; use a connected push instead.', 'toypig-relocate' ) );
		}
		$path = self::store_upload( $file );
		if ( ! $path ) {
			self::back( 'receive', 'error', __( 'The upload could not be saved. Make sure it is a .zip change file.', 'toypig-relocate' ) );
		}
		// back() exits, which would skip a finally block, so the file is deleted before redirecting.
		try {
			$report = Relocate_Receiver::apply_file( $path );
		} catch ( Throwable $e ) {
			wp_delete_file( $path );
			self::back( 'receive', 'error', $e->getMessage() );
		}
		wp_delete_file( $path );
		$details = array_merge( $report['log'], array_map( fn( $w ) => '⚠ ' . $w, $report['warnings'] ) );
		self::back( 'receive', $report['warnings'] ? 'warning' : 'success', __( 'Changes applied.', 'toypig-relocate' ), $details );
	}

	/**
	 * Receiving on/off and key.
	 */
	public static function handle_save_receive() {
		self::guard( 'save_receive' );
		$s       = Relocate_Remote::settings();
		$changes = array( 'receive_enabled' => ! empty( $_POST['receive_enabled'] ) );
		if ( ! empty( $_POST['regenerate'] ) || ( $changes['receive_enabled'] && ! $s['receive_key'] ) ) {
			$changes['receive_key'] = Relocate_Remote::new_key();
		}
		Relocate_Remote::save_settings( $changes );
		self::back( 'receive', 'success', __( 'Saved.', 'toypig-relocate' ) );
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
		Relocate_Remote::save_settings( $changes );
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
		$s   = Relocate_Settings::save( array( 'excludes' => $raw ) );
		/* translators: %d: number of paths */
		self::back( 'settings', 'success', sprintf( _n( 'Saved. %d path is ignored.', 'Saved. %d paths are ignored.', count( $s['excludes'] ), 'toypig-relocate' ), count( $s['excludes'] ) ) );
	}

	/**
	 * Download the settings as a JSON file.
	 */
	public static function handle_export_settings() {
		self::guard( 'export_settings' );
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="relocate-settings-' . $host . '.json"' );
		echo wp_json_encode( Relocate_Settings::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * Moves an uploaded change file into the private storage folder.
	 *
	 * @param array $file Entry from $_FILES.
	 * @return string Path, or '' on failure.
	 */
	private static function store_upload( array $file ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file['name'] = 'incoming_' . Relocate_Files::token( 8 ) . '.zip';
		$storage      = Relocate_Storage::dir(); // Resolved before the filter below, which it would otherwise call again.
		$to_storage   = function ( $dirs ) use ( $storage ) {
			$dirs['path']   = $storage;
			$dirs['url']    = '';
			$dirs['subdir'] = '';
			return $dirs;
		};
		add_filter( 'upload_dir', $to_storage );
		$result = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => array( 'zip' => 'application/zip' ),
			)
		);
		remove_filter( 'upload_dir', $to_storage );
		return empty( $result['file'] ) ? '' : $result['file'];
	}

	/**
	 * Import settings from an uploaded JSON file.
	 */
	public static function handle_import_settings() {
		self::guard( 'import_settings' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = isset( $_FILES['settings_file'] ) ? $_FILES['settings_file'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'settings', 'error', __( 'Upload failed. Choose a settings file exported from Relocate.', 'toypig-relocate' ) );
		}
		try {
			$data = json_decode( (string) file_get_contents( $file['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$s    = Relocate_Settings::import( $data );
			/* translators: %d: number of paths */
			self::back( 'settings', 'success', sprintf( _n( 'Settings imported. %d path is ignored.', 'Settings imported. %d paths are ignored.', count( $s['excludes'] ), 'toypig-relocate' ), count( $s['excludes'] ) ) );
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
			Relocate_Remote::push_settings();
			$host = wp_parse_url( Relocate_Remote::settings()['remote_url'], PHP_URL_HOST );
			/* translators: %s: site address */
			self::back( 'settings', 'success', sprintf( __( 'Settings sent to %s.', 'toypig-relocate' ), $host ) );
		} catch ( Throwable $e ) {
			self::back( 'settings', 'error', $e->getMessage() );
		}
	}

	/**
	 * Pings the connected site and reports.
	 */
	private static function test_and_back() {
		try {
			$info = Relocate_Remote::call( 'ping' );
			/* translators: 1: site name, 2: address */
			self::back( 'changes', 'success', sprintf( __( 'Connected to "%1$s" (%2$s).', 'toypig-relocate' ), $info['name'], $info['home'] ) );
		} catch ( Throwable $e ) {
			self::back( 'changes', 'error', $e->getMessage() );
		}
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/* ---------------------------------------------------------------- */

	/**
	 * Renders the screen.
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'package';
		$tabs = array(
			'package'  => __( 'Full copy', 'toypig-relocate' ),
			'changes'  => __( 'Send changes', 'toypig-relocate' ),
			'receive'  => __( 'Receive changes', 'toypig-relocate' ),
			'settings' => __( 'Settings', 'toypig-relocate' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'package';

		echo '<div class="wrap relocate-wrap"><h1>' . esc_html__( 'ToyPig Relocate', 'toypig-relocate' ) . '</h1>';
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
		$key    = 'relocate_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%s"><p><strong>%s</strong></p>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
		if ( $notice['details'] ) {
			echo '<ul class="relocate-log">';
			foreach ( $notice['details'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Screen styles and script, only on this plugin's screen.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public static function assets( $hook_suffix ) {
		if ( ! self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		wp_register_style( 'relocate-admin', false, array(), RELOCATE_VERSION );
		wp_enqueue_style( 'relocate-admin' );
		wp_add_inline_style(
			'relocate-admin',
			implode(
				"\n",
				array(
					'.relocate-wrap .card{max-width:960px}',
					'.relocate-steps li{margin-bottom:.4em}',
					'.relocate-key{font-family:monospace;font-size:14px;background:#f0f0f1;padding:2px 6px;border-radius:3px;user-select:all}',
					'.relocate-log{list-style:disc;margin-left:2em}',
					'.relocate-areas label,.relocate-groups label{display:block;margin:.3em 0}',
					'.relocate-badge{display:inline-block;background:#dff0d8;color:#1e4620;border-radius:10px;padding:0 8px;font-size:12px}',
					'.relocate-posts{max-height:420px;overflow:auto;border:1px solid #dcdcde;background:#fff}',
					'.relocate-posts table{border:0}',
					'.relocate-count{color:#646970}',
				)
			)
		);
		wp_register_script( 'relocate-admin', false, array(), RELOCATE_VERSION, true );
		wp_enqueue_script( 'relocate-admin' );
		// Disables a long-running form's button and shows its data-relocate-busy text while it works.
		wp_add_inline_script(
			'relocate-admin',
			"document.addEventListener('submit',function(e){var f=e.target,t=f.getAttribute&&f.getAttribute('data-relocate-busy'),b;if(!t){return;}b=f.querySelector('button');if(b){b.disabled=true;b.textContent=t;}});"
		);
	}

	/**
	 * Full copy tab.
	 */
	private static function render_package() {
		$packages = Relocate_Package::all();
		echo '<div class="card"><h2>' . esc_html__( 'Make a full copy of this site', 'toypig-relocate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Packs every file and the whole database into one archive, plus an installer.php that sets the copy up on any host. No WordPress needed there first.', 'toypig-relocate' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-relocate-busy="' . esc_attr__( 'Building… keep this page open', 'toypig-relocate' ) . '">';
		wp_nonce_field( 'relocate_build_package' );
		echo '<input type="hidden" name="action" value="relocate_build_package"><button class="button button-primary button-hero">' . esc_html__( 'Build package', 'toypig-relocate' ) . '</button></form>';
		echo '<details><summary>' . esc_html__( 'How to move the site to a host', 'toypig-relocate' ) . '</summary><ol class="relocate-steps">';
		echo '<li>' . esc_html__( 'In your hosting panel, create an empty MySQL database and a user for it. Note the name, user, password and host.', 'toypig-relocate' ) . '</li>';
		echo '<li>' . esc_html__( 'Upload the archive and installer.php to the empty folder for the site (usually public_html), by FTP or the host\'s file manager.', 'toypig-relocate' ) . '</li>';
		echo '<li>' . esc_html__( 'Open https://your-domain/installer.php, enter the install key shown below and the database details, and press Install.', 'toypig-relocate' ) . '</li>';
		echo '<li>' . esc_html__( 'Log in with your usual username and password, then press "Delete installer files" on the last screen.', 'toypig-relocate' ) . '</li>';
		echo '</ol></details></div>';

		if ( ! $packages ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Packages', 'toypig-relocate' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Built', 'toypig-relocate' ) . '</th><th>' . esc_html__( 'Size', 'toypig-relocate' ) . '</th><th>' . esc_html__( 'Install key', 'toypig-relocate' ) . '</th><th>' . esc_html__( 'Download', 'toypig-relocate' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $packages as $p ) {
			$dl = function ( $part ) use ( $p ) {
				return wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'relocate_download',
							'id'     => $p['id'],
							'part'   => $part,
						),
						admin_url( 'admin-post.php' )
					),
					'relocate_download'
				);
			};
			echo '<tr><td>' . esc_html( get_date_from_gmt( $p['created'], 'j M Y, H:i' ) ) . '<br><span class="relocate-count">' . esc_html( sprintf( /* translators: 1: files, 2: tables */ __( '%1$s files, %2$s tables', 'toypig-relocate' ), number_format_i18n( $p['files'] ), $p['tables'] ) ) . '</span></td>';
			echo '<td>' . esc_html( size_format( $p['size'] ) ) . '</td>';
			echo '<td><span class="relocate-key">' . esc_html( $p['key'] ) . '</span></td>';
			echo '<td><a class="button button-primary" href="' . esc_url( $dl( 'archive' ) ) . '">' . esc_html__( 'Archive', 'toypig-relocate' ) . '</a> <a class="button" href="' . esc_url( $dl( 'installer' ) ) . '">installer.php</a></td>';
			echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'relocate_delete_package' );
			echo '<input type="hidden" name="action" value="relocate_delete_package"><input type="hidden" name="id" value="' . esc_attr( $p['id'] ) . '"><button class="button-link button-link-delete">' . esc_html__( 'Delete', 'toypig-relocate' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Archives contain your database, including password hashes. Delete old ones you no longer need.', 'toypig-relocate' ) . '</p>';
	}

	/**
	 * Send changes tab.
	 */
	private static function render_changes() {
		$s        = Relocate_Remote::settings();
		$baseline = Relocate_Changes::baseline();
		$since    = $baseline['time'];

		// Connection.
		echo '<div class="card"><h2>' . esc_html__( 'Connected site', 'toypig-relocate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Optional. On the other site, open Tools → Relocate → Receive changes, turn receiving on and copy its connection key here. Without a connection you can download a change file and upload it there instead.', 'toypig-relocate' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_save_remote' );
		echo '<input type="hidden" name="action" value="relocate_save_remote"><table class="form-table"><tr><th><label for="relocate-remote-url">' . esc_html__( 'Site address', 'toypig-relocate' ) . '</label></th><td><input id="relocate-remote-url" class="regular-text" type="url" name="remote_url" placeholder="https://example.org" value="' . esc_attr( $s['remote_url'] ) . '"></td></tr>';
		echo '<tr><th><label for="relocate-remote-key">' . esc_html__( 'Connection key', 'toypig-relocate' ) . '</label></th><td><input id="relocate-remote-key" class="regular-text" type="password" name="remote_key" autocomplete="off" placeholder="' . esc_attr( $s['remote_key'] ? __( 'Saved (leave blank to keep)', 'toypig-relocate' ) : 'rlk_…' ) . '"></td></tr></table>';
		echo '<button class="button">' . esc_html__( 'Save and test connection', 'toypig-relocate' ) . '</button></form></div>';

		// What to send.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_send_changes' );
		echo '<input type="hidden" name="action" value="relocate_send_changes">';
		echo '<h2>' . esc_html__( 'What to send', 'toypig-relocate' ) . '</h2>';
		if ( $since ) {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'Changes are counted since the last package or send: %s.', 'toypig-relocate' ), get_date_from_gmt( $since, 'j M Y, H:i' ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Nothing sent yet, so every file counts as changed. Build a full package first if the other site is a copy of this one.', 'toypig-relocate' ) . '</p>';
		}

		// Files.
		echo '<div class="card"><h3>' . esc_html__( 'Files', 'toypig-relocate' ) . '</h3><div class="relocate-areas">';
		$active = array( 'themes/' . get_stylesheet() );
		foreach ( Relocate_Changes::areas() as $area => $label ) {
			$c     = Relocate_Changes::file_changes( array( $area ) );
			$count = count( $c['changed'] ) + count( $c['deleted'] );
			$check = $count && ( in_array( $area, $active, true ) || 'uploads' === $area );
			printf(
				'<label><input type="checkbox" name="areas[]" value="%s"%s> %s <span class="relocate-count">%s</span></label>',
				esc_attr( $area ),
				checked( $check, true, false ),
				esc_html( $label ),
				esc_html( $count ? sprintf( /* translators: %d: count */ _n( '%d changed file', '%d changed files', $count, 'toypig-relocate' ), $count ) : __( 'no changes', 'toypig-relocate' ) )
			);
		}
		echo '</div><label><input type="checkbox" name="all_files" value="1"> ' . esc_html__( 'Send every file in the ticked areas, not only changed ones', 'toypig-relocate' ) . '</label></div>';

		// Content.
		echo '<div class="card"><h3>' . esc_html__( 'Pages, posts and blocks', 'toypig-relocate' ) . '</h3><p class="description">' . esc_html__( 'Images they use are sent with them. Comments and users are never sent.', 'toypig-relocate' ) . '</p><div class="relocate-posts"><table class="widefat striped"><tbody>';
		foreach ( Relocate_Changes::recent_posts() as $post ) {
			$changed = ! $since || $post->post_modified_gmt > $since;
			$type    = get_post_type_object( $post->post_type );
			printf(
				'<tr><td style="width:2em"><input type="checkbox" name="posts[]" value="%d" id="relocate-p-%1$d"%s></td><td><label for="relocate-p-%1$d">%s</label> %s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				(int) $post->ID,
				checked( $changed && $since, true, false ),
				esc_html( $post->post_title ? $post->post_title : __( '(no title)', 'toypig-relocate' ) ),
				$changed && $since ? '<span class="relocate-badge">' . esc_html__( 'changed', 'toypig-relocate' ) . '</span>' : '',
				esc_html( $type ? $type->labels->singular_name : $post->post_type ),
				esc_html( $post->post_status ),
				esc_html( get_date_from_gmt( $post->post_modified_gmt, 'j M Y, H:i' ) )
			);
		}
		echo '</tbody></table></div></div>';

		// Menus and settings.
		echo '<div class="card relocate-groups"><h3>' . esc_html__( 'Menus', 'toypig-relocate' ) . '</h3>';
		$menus = wp_get_nav_menus();
		if ( ! $menus ) {
			echo '<p>' . esc_html__( 'No menus.', 'toypig-relocate' ) . '</p>';
		}
		foreach ( $menus as $menu ) {
			printf( '<label><input type="checkbox" name="menus[]" value="%d"> %s <span class="relocate-count">(%d)</span></label>', (int) $menu->term_id, esc_html( $menu->name ), (int) $menu->count );
		}
		echo '<p class="description">' . esc_html__( 'A sent menu replaces the menu with the same name on the other site. Pages it links to must be on that site or ticked above.', 'toypig-relocate' ) . '</p>';
		echo '<h3>' . esc_html__( 'Settings', 'toypig-relocate' ) . '</h3>';
		foreach ( Relocate_Changes::option_groups() as $key => $label ) {
			printf( '<label><input type="checkbox" name="options[]" value="%s"> %s</label>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</div>';

		echo '<p class="submit">';
		if ( $s['remote_url'] && $s['remote_key'] ) {
			/* translators: %s: site address */
			echo '<button class="button button-primary button-hero" name="mode" value="push">' . esc_html( sprintf( __( 'Push to %s', 'toypig-relocate' ), wp_parse_url( $s['remote_url'], PHP_URL_HOST ) ) ) . '</button> ';
		}
		echo '<button class="button button-hero" name="mode" value="download">' . esc_html__( 'Download change file', 'toypig-relocate' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Receive tab.
	 */
	private static function render_receive() {
		$s = Relocate_Remote::settings();
		echo '<div class="card"><h2>' . esc_html__( 'Upload a change file', 'toypig-relocate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Applies a change file made on another site with Send changes. Only what it contains is touched: users, comments and content that only exists here stay as they are.', 'toypig-relocate' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_receive_upload' );
		echo '<input type="hidden" name="action" value="relocate_receive_upload"><input type="file" name="bundle" accept=".zip" required> <button class="button button-primary">' . esc_html__( 'Apply changes', 'toypig-relocate' ) . '</button></form>';
		/* translators: %s: size */
		echo '<p class="description">' . esc_html( sprintf( __( 'This server accepts uploads up to %s.', 'toypig-relocate' ), size_format( wp_max_upload_size() ) ) ) . '</p></div>';

		echo '<div class="card"><h2>' . esc_html__( 'Let another site push changes here', 'toypig-relocate' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_save_receive' );
		echo '<input type="hidden" name="action" value="relocate_save_receive">';
		echo '<p><label><input type="checkbox" name="receive_enabled" value="1"' . checked( $s['receive_enabled'], true, false ) . '> ' . esc_html__( 'Allow pushes from a site that has this connection key', 'toypig-relocate' ) . '</label></p>';
		if ( $s['receive_enabled'] && $s['receive_key'] ) {
			echo '<p>' . esc_html__( 'Connection key:', 'toypig-relocate' ) . ' <span class="relocate-key">' . esc_html( $s['receive_key'] ) . '</span></p>';
			echo '<p class="description">' . esc_html__( 'Anyone with this key can change this site\'s content. Keep it private, and turn receiving off when you are not using it.', 'toypig-relocate' ) . '</p>';
			echo '<p><label><input type="checkbox" name="regenerate" value="1"> ' . esc_html__( 'Make a new key (the old one stops working)', 'toypig-relocate' ) . '</label></p>';
		}
		echo '<button class="button">' . esc_html__( 'Save', 'toypig-relocate' ) . '</button></form></div>';
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s = Relocate_Settings::get();
		echo '<div class="card"><h2>' . esc_html__( 'Folders and files to ignore', 'toypig-relocate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Anything listed here is left out of full packages and change files, and is never written or deleted when this site receives changes.', 'toypig-relocate' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_save_settings' );
		echo '<input type="hidden" name="action" value="relocate_save_settings">';
		echo '<p><label for="relocate-excludes" class="screen-reader-text">' . esc_html__( 'Paths to ignore', 'toypig-relocate' ) . '</label>';
		$example = Relocate_Storage::display( Relocate_Paths::uploads_dir() . '/big-videos' );
		echo '<textarea id="relocate-excludes" name="excludes" rows="8" class="large-text code" placeholder="' . esc_attr( $example ) . '">' . esc_textarea( implode( "\n", $s['excludes'] ) ) . '</textarea></p>';
		/* translators: %s: example path */
		echo '<p class="description">' . esc_html( sprintf( __( 'One path per line, relative to the WordPress folder (for example %s), or a full path for folders outside it. A folder covers everything inside it. Lines starting with # are ignored.', 'toypig-relocate' ), $example ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Always left out:', 'toypig-relocate' ) . ' <code>' . implode( '</code>, <code>', array_map( 'esc_html', array_map( array( 'Relocate_Storage', 'display' ), Relocate_Storage::default_exclude_paths() ) ) ) . '</code>, ' . esc_html__( 'and version control and node_modules folders.', 'toypig-relocate' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'toypig-relocate' ) . '</button></p></form></div>';

		$r = Relocate_Remote::settings();
		echo '<div class="card"><h2>' . esc_html__( 'Copy these settings to another site', 'toypig-relocate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Moves the settings on this tab only. Connection addresses and keys stay on each site.', 'toypig-relocate' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'relocate_export_settings' );
		echo '<input type="hidden" name="action" value="relocate_export_settings"><button class="button">' . esc_html__( 'Export settings file', 'toypig-relocate' ) . '</button></form>';
		if ( $r['remote_url'] && $r['remote_key'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
			wp_nonce_field( 'relocate_send_settings' );
			/* translators: %s: site address */
			echo '<input type="hidden" name="action" value="relocate_send_settings"><button class="button button-primary">' . esc_html( sprintf( __( 'Send to %s', 'toypig-relocate' ), wp_parse_url( $r['remote_url'], PHP_URL_HOST ) ) ) . '</button></form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Connect a site under Send changes to send settings to it directly.', 'toypig-relocate' ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'Import a settings file', 'toypig-relocate' ) . '</h3>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'relocate_import_settings' );
		echo '<input type="hidden" name="action" value="relocate_import_settings"><input type="file" name="settings_file" accept=".json,application/json" required> <button class="button">' . esc_html__( 'Import', 'toypig-relocate' ) . '</button></form>';
		echo '<p class="description">' . esc_html__( 'Importing replaces the list of paths to ignore on this site.', 'toypig-relocate' ) . '</p></div>';
	}
}
