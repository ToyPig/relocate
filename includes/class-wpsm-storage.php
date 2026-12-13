<?php
/**
 * Private storage folder for packages and bundles.
 *
 * @package WPSiteMover
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storage helpers.
 */
class WPSM_Storage {

	/**
	 * Folder name inside wp-content.
	 */
	const FOLDER = 'wp-site-mover-data';

	/**
	 * Absolute path of the storage folder, created and locked down on demand.
	 *
	 * @return string
	 */
	public static function dir() {
		$dir = trailingslashit( WP_CONTENT_DIR ) . self::FOLDER;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$guards = array(
			'index.php'  => "<?php // Silence.\n",
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return $dir;
	}

	/**
	 * Path for a file in storage.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function path( $name ) {
		return self::dir() . '/' . basename( $name );
	}

	/**
	 * Paths (relative to ABSPATH) that are never packaged or pushed.
	 *
	 * @return string[]
	 */
	public static function excludes() {
		$content = self::content_rel();
		$list    = array(
			$content . '/' . self::FOLDER,
			$content . '/backups-dup-lite',
			$content . '/duplicator-backups',
			$content . '/backups-dup-pro',
			$content . '/ai1wm-backups',
			$content . '/updraft',
			$content . '/cache',
			$content . '/upgrade',
			$content . '/upgrade-temp-backup',
			$content . '/debug.log',
			'local-xdebuginfo.php',
			'error_log',
		);
		/**
		 * Filters paths, relative to the WordPress folder, left out of packages.
		 *
		 * @param string[] $list Paths.
		 */
		return apply_filters( 'wpsm_excludes', $list );
	}

	/**
	 * wp-content relative to ABSPATH (normally "wp-content").
	 *
	 * @return string
	 */
	public static function content_rel() {
		$abs     = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$content = wp_normalize_path( WP_CONTENT_DIR );
		return 0 === strpos( $content, $abs . '/' ) ? substr( $content, strlen( $abs ) + 1 ) : 'wp-content';
	}

	/**
	 * Raises limits for long jobs.
	 */
	public static function long_job() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );
	}

	/**
	 * The mysqli connection WordPress uses, or a new one.
	 *
	 * @return mysqli
	 */
	public static function mysqli() {
		global $wpdb;
		if ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli ) {
			return $wpdb->dbh;
		}
		$db = mysqli_init();
		$db->real_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		return $db;
	}
}
