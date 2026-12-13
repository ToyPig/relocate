<?php
/**
 * Full-site packages: archive (files + database) and standalone installer.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds, lists, serves and deletes packages.
 */
class Relocate_Package {

	const OPTION = 'relocate_packages';

	/**
	 * Direct-access guard line in the installer template and library files, removed from the generated installer.
	 */
	const INSTALLER_GUARD = "defined( 'ABSPATH' ) || exit; // Stripped from the generated installer.\n";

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
		Relocate_Storage::long_job();

		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( esc_html__( 'The PHP zip extension is missing.', 'relocate' ) );
		}

		$id      = Relocate_Files::token( 6 );
		$slug    = sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) . wp_parse_url( home_url(), PHP_URL_PATH ) );
		$name    = ( $slug ? $slug : 'site' ) . '_' . gmdate( 'Ymd-His' );
		$archive = $name . '_' . $id . '_archive.zip';
		$sqlfile = Relocate_Storage::path( $id . '-database.sql' );
		$zipfile = Relocate_Storage::path( $archive );
		$key     = self::install_key();

		try {
			// Database.
			$db     = new Relocate_Database( Relocate_Storage::mysqli() );
			$tables = $db->tables( $wpdb->prefix );
			$rows   = $db->dump( $sqlfile, $tables );

			// Files.
			$root  = untrailingslashit( ABSPATH );
			$files = Relocate_Files::walk( $root, Relocate_Storage::excludes() );

			$zip = new ZipArchive();
			if ( true !== $zip->open( $zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( esc_html__( 'Could not create the archive file.', 'relocate' ) );
			}
			$bytes = Relocate_Files::add_to_zip( $zip, $root, $files, 'files/' );

			// wp-config.php may live one folder above WordPress.
			if ( ! in_array( 'wp-config.php', $files, true ) && is_file( dirname( $root ) . '/wp-config.php' ) && ! is_file( dirname( $root ) . '/wp-settings.php' ) ) {
				$zip->addFile( dirname( $root ) . '/wp-config.php', 'files/wp-config.php' );
			}

			$manifest = array(
				'plugin_version' => RELOCATE_VERSION,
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
			$zip->addFromString( 'relocate/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			$zip->addFile( $sqlfile, 'relocate/database.sql' );
			if ( ! $zip->close() ) {
				throw new RuntimeException( esc_html__( 'Could not finish writing the archive (disk full?).', 'relocate' ) );
			}
		} finally {
			if ( file_exists( $sqlfile ) ) {
				wp_delete_file( $sqlfile );
			}
		}

		$installer = $name . '_' . $id . '_installer.php.txt';
		self::write_installer(
			Relocate_Storage::path( $installer ),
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
		Relocate_Changes::record_baseline();

		return $record;
	}

	/**
	 * Writes the installer with the library and config baked in.
	 *
	 * @param string $path   Target path.
	 * @param array  $config Installer config.
	 * @throws RuntimeException On failure.
	 */
	public static function write_installer( $path, array $config ) {
		$template = file_get_contents( RELOCATE_DIR . '/installer/installer-template.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$library  = '';
		foreach ( array( 'class-relocate-search-replace.php', 'class-relocate-database.php', 'class-relocate-files.php' ) as $file ) {
			$code     = file_get_contents( RELOCATE_DIR . '/lib/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$library .= "\n" . preg_replace( '/^<\?php\s*/', '', $code ) . "\n";
		}
		$out = str_replace(
			array( "'%%RELOCATE_CONFIG%%'", '/*RELOCATE_LIBRARY*/', self::INSTALLER_GUARD ),
			array( var_export( $config, true ), $library, '' ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$template
		);
		if ( false === file_put_contents( $path, $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new RuntimeException( esc_html__( 'Could not write the installer.', 'relocate' ) );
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
				$path = Relocate_Storage::path( $all[ $id ][ $k ] );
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
			wp_die( esc_html__( 'Package not found.', 'relocate' ), 404 );
		}
		$path = Relocate_Storage::path( $package[ $part ] );
		if ( ! is_file( $path ) ) {
			wp_die( esc_html__( 'The package file is missing.', 'relocate' ), 404 );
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
