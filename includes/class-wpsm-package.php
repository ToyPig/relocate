<?php
/**
 * Full-site packages: archive (files + database) and standalone installer.
 *
 * @package WPSiteMover
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds, lists, serves and deletes packages.
 */
class WPSM_Package {

	const OPTION = 'wpsm_packages';

	/**
	 * All packages, newest first.
	 *
	 * @return array<string,array>
	 */
	public static function all() {
		$packages = get_option( self::OPTION, array() );
		$packages = is_array( $packages ) ? $packages : array();
		uasort(
			$packages,
			function ( $a, $b ) {
				return strcmp( $b['created'], $a['created'] );
			}
		);
		return $packages;
	}

	/**
	 * One package.
	 *
	 * @param string $id Package id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Builds a package.
	 *
	 * @return array Package record.
	 * @throws RuntimeException On failure.
	 */
	public static function build() {
		global $wpdb;
		WPSM_Storage::long_job();

		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( __( 'The PHP zip extension is missing.', 'wp-site-mover' ) );
		}

		$id      = WPSM_Files::token( 6 );
		$slug    = sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) . wp_parse_url( home_url(), PHP_URL_PATH ) );
		$name    = ( $slug ? $slug : 'site' ) . '_' . gmdate( 'Ymd-His' );
		$archive = $name . '_' . $id . '_archive.zip';
		$sqlfile = WPSM_Storage::path( $id . '-database.sql' );
		$zipfile = WPSM_Storage::path( $archive );
		$key     = self::install_key();

		try {
			// Database.
			$db     = new WPSM_Database( WPSM_Storage::mysqli() );
			$tables = $db->tables( $wpdb->prefix );
			$rows   = $db->dump( $sqlfile, $tables );

			// Files.
			$root  = untrailingslashit( ABSPATH );
			$files = WPSM_Files::walk( $root, WPSM_Storage::excludes() );

			$zip = new ZipArchive();
			if ( true !== $zip->open( $zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( __( 'Could not create the archive file.', 'wp-site-mover' ) );
			}
			$bytes = WPSM_Files::add_to_zip( $zip, $root, $files, 'files/' );

			// wp-config.php may live one folder above WordPress.
			if ( ! in_array( 'wp-config.php', $files, true ) && is_file( dirname( $root ) . '/wp-config.php' ) && ! is_file( dirname( $root ) . '/wp-settings.php' ) ) {
				$zip->addFile( dirname( $root ) . '/wp-config.php', 'files/wp-config.php' );
			}

			$manifest = array(
				'plugin_version' => WPSM_VERSION,
				'created'        => gmdate( 'c' ),
				'site_name'      => get_bloginfo( 'name' ),
				'home'           => home_url(),
				'siteurl'        => site_url(),
				'abspath'        => wp_normalize_path( $root ),
				'table_prefix'   => $wpdb->prefix,
				'wp_version'     => get_bloginfo( 'version' ),
				'php_version'    => PHP_VERSION,
				'db_charset'     => $wpdb->charset,
				'tables'         => $rows,
				'file_count'     => count( $files ),
			);
			$zip->addFromString( 'wp-site-mover/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			$zip->addFile( $sqlfile, 'wp-site-mover/database.sql' );
			if ( ! $zip->close() ) {
				throw new RuntimeException( __( 'Could not finish writing the archive (disk full?).', 'wp-site-mover' ) );
			}
		} finally {
			if ( file_exists( $sqlfile ) ) {
				wp_delete_file( $sqlfile );
			}
		}

		$installer = $name . '_' . $id . '_installer.php.txt';
		self::write_installer(
			WPSM_Storage::path( $installer ),
			array(
				'name'     => $name,
				'archive'  => $archive,
				'key_hash' => password_hash( $key, PASSWORD_DEFAULT ),
				'created'  => gmdate( 'j M Y H:i' ) . ' UTC',
				'source'   => home_url(),
				'prefix'   => $wpdb->prefix,
			)
		);

		$record = array(
			'id'        => $id,
			'name'      => $name,
			'created'   => gmdate( 'c' ),
			'archive'   => $archive,
			'installer' => $installer,
			'key'       => $key,
			'size'      => filesize( $zipfile ),
			'files'     => count( $files ),
			'raw_bytes' => $bytes,
			'tables'    => count( $tables ),
		);

		$all        = get_option( self::OPTION, array() );
		$all        = is_array( $all ) ? $all : array();
		$all[ $id ] = $record;
		update_option( self::OPTION, $all, false );

		// A full package is the new starting point for "push changes".
		WPSM_Changes::record_baseline();

		return $record;
	}

	/**
	 * Writes the installer with the library and config baked in.
	 *
	 * @param string $path   Target path.
	 * @param array  $config Installer config.
	 */
	public static function write_installer( $path, array $config ) {
		$template = file_get_contents( WPSM_DIR . '/installer/installer-template.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$library  = '';
		foreach ( array( 'class-wpsm-search-replace.php', 'class-wpsm-database.php', 'class-wpsm-files.php' ) as $file ) {
			$code     = file_get_contents( WPSM_DIR . '/lib/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$library .= "\n" . preg_replace( '/^<\?php\s*/', '', $code ) . "\n";
		}
		$out = str_replace(
			array( "'%%WPSM_CONFIG%%'", '/*WPSM_LIBRARY*/' ),
			array( var_export( $config, true ), $library ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$template
		);
		if ( false === file_put_contents( $path, $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new RuntimeException( __( 'Could not write the installer.', 'wp-site-mover' ) );
		}
	}

	/**
	 * Human-friendly install key, e.g. "k7f2-9qxm-3c8d".
	 *
	 * @return string
	 */
	private static function install_key() {
		$chars = 'abcdefghjkmnpqrstuvwxyz23456789';
		$parts = array();
		for ( $p = 0; $p < 3; $p++ ) {
			$part = '';
			for ( $i = 0; $i < 4; $i++ ) {
				$part .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
			}
			$parts[] = $part;
		}
		return implode( '-', $parts );
	}

	/**
	 * Deletes a package and its files.
	 *
	 * @param string $id Package id.
	 */
	public static function delete( $id ) {
		$all = get_option( self::OPTION, array() );
		if ( isset( $all[ $id ] ) ) {
			foreach ( array( 'archive', 'installer' ) as $k ) {
				$path = WPSM_Storage::path( $all[ $id ][ $k ] );
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
			unset( $all[ $id ] );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Streams a package file to the browser.
	 *
	 * @param string $id   Package id.
	 * @param string $part "archive" or "installer".
	 */
	public static function send( $id, $part ) {
		$package = self::get( $id );
		if ( ! $package || ! in_array( $part, array( 'archive', 'installer' ), true ) ) {
			wp_die( esc_html__( 'Package not found.', 'wp-site-mover' ), 404 );
		}
		$path = WPSM_Storage::path( $package[ $part ] );
		if ( ! is_file( $path ) ) {
			wp_die( esc_html__( 'The package file is missing.', 'wp-site-mover' ), 404 );
		}
		$filename = 'installer' === $part ? 'installer.php' : $package['archive'];
		self::stream( $path, $filename, 'installer' === $part ? 'application/octet-stream' : 'application/zip' );
	}

	/**
	 * Streams a file download and exits.
	 *
	 * @param string $path     File.
	 * @param string $filename Download name.
	 * @param string $type     MIME type.
	 */
	public static function stream( $path, $filename, $type ) {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $filename ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
