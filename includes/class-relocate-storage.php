<?php
/**
 * Private storage folder for packages and bundles.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storage helpers.
 */
class Relocate_Storage {

	/**
	 * Option holding the storage folder's random name.
	 */
	const FOLDER_OPTION = 'relocate_storage';

	/**
	 * Storage folder name inside the uploads folder, e.g. "relocate-3f9c...".
	 * The random part keeps the address unguessable on servers that ignore .htaccess.
	 *
	 * @return string
	 */
	public static function folder() {
		$name = get_option( self::FOLDER_OPTION );
		if ( ! is_string( $name ) || ! preg_match( '/^relocate-[a-f0-9]{32}$/', $name ) ) {
			$name = 'relocate-' . Relocate_Files::token( 16 );
			update_option( self::FOLDER_OPTION, $name, false );
		}
		return $name;
	}

	/**
	 * Absolute path of the storage folder, without creating it.
	 *
	 * @return string
	 */
	public static function dir_path() {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . '/' . self::folder();
	}

	/**
	 * Absolute path of the storage folder, created and locked down on demand.
	 *
	 * @return string
	 */
	public static function dir() {
		static $ready = null;
		$dir          = self::dir_path();
		if ( $ready === $dir ) {
			return $dir;
		}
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
		$ready = $dir;
		return $dir;
	}

	/**
	 * A path relative to the WordPress folder, or '' when it is outside it.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function rel( $path ) {
		$abs  = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$path = wp_normalize_path( $path );
		return 0 === strpos( $path, $abs . '/' ) ? substr( $path, strlen( $abs ) + 1 ) : '';
	}

	/**
	 * Whether a path, relative to wp-content, is inside any Relocate storage folder.
	 *
	 * @param string $rel Path relative to wp-content.
	 * @return bool
	 */
	public static function is_storage( $rel ) {
		return (bool) preg_match( '#(^|/)relocate-[a-f0-9]{32}(/|$)#', $rel );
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
		$store   = self::rel( self::dir_path() );
		$list    = array(
			'' !== $store ? $store : $content . '/uploads/' . self::folder(),
			$content . '/cache',
			$content . '/upgrade',
			$content . '/upgrade-temp-backup',
			$content . '/debug.log',
			'local-xdebuginfo.php',
			'error_log',
		);
		$list    = array_merge( $list, Relocate_Settings::excludes() );
		/**
		 * Filters paths, relative to the WordPress folder, left out of packages.
		 *
		 * @param string[] $list Paths.
		 */
		return apply_filters( 'relocate_excludes', $list );
	}

	/**
	 * Whether a path, relative to the WordPress folder, is excluded or inside an excluded folder.
	 *
	 * @param string $rel Path relative to ABSPATH.
	 * @return bool
	 */
	public static function is_excluded( $rel ) {
		$rel = trim( str_replace( '\\', '/', $rel ), '/' );
		foreach ( self::excludes() as $ex ) {
			$ex = trim( str_replace( '\\', '/', $ex ), '/' );
			if ( '' !== $ex && ( $rel === $ex || 0 === strpos( $rel, $ex . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Excluded paths inside a folder, relative to that folder.
	 *
	 * @param string $folder Folder relative to ABSPATH, e.g. "wp-content/uploads".
	 * @return string[]
	 */
	public static function excludes_within( $folder ) {
		$prefix = trim( $folder, '/' ) . '/';
		$out    = array();
		foreach ( self::excludes() as $ex ) {
			$ex = trim( str_replace( '\\', '/', $ex ), '/' );
			if ( 0 === strpos( $ex, $prefix ) && strlen( $ex ) > strlen( $prefix ) ) {
				$out[] = substr( $ex, strlen( $prefix ) );
			}
		}
		return $out;
	}

	/**
	 * The wp-content folder relative to ABSPATH (normally "wp-content").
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
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Packaging a whole site needs more than the default time limit.
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );
	}

	/**
	 * The mysqli connection WordPress already has open.
	 *
	 * @return mysqli
	 * @throws RuntimeException When WordPress is not connected through mysqli.
	 */
	public static function mysqli() {
		global $wpdb;
		if ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli ) {
			return $wpdb->dbh;
		}
		throw new RuntimeException( esc_html__( 'Relocate needs WordPress to be connected to a MySQL or MariaDB database.', 'relocate' ) );
	}
}
