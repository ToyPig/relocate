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
		$abs  = Relocate_Paths::wp_root();
		$path = wp_normalize_path( $path );
		return 0 === strpos( $path, $abs . '/' ) ? substr( $path, strlen( $abs ) + 1 ) : '';
	}

	/**
	 * Whether a path is inside any Relocate storage folder.
	 *
	 * @param string $path Path, relative or absolute.
	 * @return bool
	 */
	public static function is_storage( $path ) {
		return (bool) preg_match( '#(^|/)relocate-[a-f0-9]{32}(/|$)#', wp_normalize_path( $path ) );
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
	 * Full paths always left out, built from the folders WordPress reports,
	 * so they hold wherever the content and uploads folders live.
	 *
	 * @return string[]
	 */
	public static function default_exclude_paths() {
		$root    = Relocate_Paths::wp_root();
		$content = Relocate_Paths::content_dir();
		return array(
			self::dir_path(),
			$content . '/cache',
			$content . '/upgrade',
			$content . '/upgrade-temp-backup',
			$content . '/debug.log',
			$root . '/local-xdebuginfo.php',
			$root . '/error_log',
		);
	}

	/**
	 * Full paths that are never packaged, pushed, written or deleted.
	 *
	 * @return string[]
	 */
	public static function exclude_paths() {
		$root = Relocate_Paths::wp_root();
		$list = self::default_exclude_paths();
		foreach ( Relocate_Settings::excludes() as $path ) {
			$list[] = Relocate_Settings::is_absolute( $path ) ? $path : $root . '/' . $path;
		}
		/**
		 * Filters the full paths left out of packages and change files.
		 *
		 * @param string[] $list Absolute paths of files or folders.
		 */
		$list = (array) apply_filters( 'relocate_exclude_paths', $list );
		$out  = array();
		foreach ( $list as $path ) {
			$path = untrailingslashit( wp_normalize_path( (string) $path ) );
			if ( '' !== $path ) {
				$out[] = $path;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * A path as shown to people: relative to the WordPress folder when it is
	 * inside it, the full path otherwise.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function display( $path ) {
		$rel = self::rel( $path );
		return '' !== $rel ? $rel : wp_normalize_path( $path );
	}

	/**
	 * Whether a full path is excluded or inside an excluded folder.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function is_excluded( $path ) {
		foreach ( self::exclude_paths() as $ex ) {
			if ( Relocate_Paths::is_within( $path, $ex ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Excluded paths inside a folder, relative to that folder.
	 *
	 * @param string $folder Absolute folder path.
	 * @return string[]
	 */
	public static function excludes_within( $folder ) {
		$prefix = untrailingslashit( wp_normalize_path( $folder ) ) . '/';
		$out    = array();
		foreach ( self::exclude_paths() as $ex ) {
			if ( 0 === strpos( $ex, $prefix ) && strlen( $ex ) > strlen( $prefix ) ) {
				$out[] = substr( $ex, strlen( $prefix ) );
			}
		}
		return $out;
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
		throw new RuntimeException( esc_html__( 'Relocate needs WordPress to be connected to a MySQL or MariaDB database.', 'toypig-relocate' ) );
	}
}
