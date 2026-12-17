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
			throw new RuntimeException( esc_html__( 'The PHP zip extension is missing.', 'toypig-relocate' ) );
		}

		$id      = Relocate_Files::token( 6 );
		$slug    = sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) . wp_parse_url( home_url(), PHP_URL_PATH ) );
		$name    = ( $slug ? $slug : 'site' ) . '_' . gmdate( 'Ymd-His' );
		$archive = $name . '_' . $id . '_archive.zip';
		$sqlfile = Relocate_Storage::path( $id . '-database.sql' );
		$zipfile = Relocate_Storage::path( $archive );
		$key     = self::install_key();

		try {
			// Database. Leave out secrets that only mean something on this site:
			// keys and salts WordPress keeps in the options table when wp-config.php
			// has none, and users' session tokens.
			$db     = new Relocate_Database( Relocate_Storage::mysqli() );
			$tables = $db->tables( $wpdb->prefix );
			$rows   = $db->dump( $sqlfile, $tables, self::dump_filters( $wpdb->prefix ) );

			// Files.
			$layout = self::layout();
			$map    = array();
			$count  = 0;
			foreach ( $layout['roots'] as $root ) {
				foreach ( Relocate_Files::walk( $root['dir'], array_merge( Relocate_Storage::excludes_within( $root['dir'] ), $root['skip'] ) ) as $rel ) {
					$map[ 'files/' . ( '' === $root['zip'] ? '' : $root['zip'] . '/' ) . $rel ] = $root['dir'] . '/' . $rel;
				}
			}
			// wp-config.php goes in separately, without its keys and salts.
			$config = Relocate_Paths::wp_root() . '/wp-config.php';
			unset( $map['files/wp-config.php'] );
			if ( ! is_file( $config ) && is_file( dirname( Relocate_Paths::wp_root() ) . '/wp-config.php' ) && ! is_file( dirname( Relocate_Paths::wp_root() ) . '/wp-settings.php' ) ) {
				$config = dirname( Relocate_Paths::wp_root() ) . '/wp-config.php'; // It may live one folder above WordPress.
			}
			$count = count( $map );

			$zip = new ZipArchive();
			if ( true !== $zip->open( $zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( esc_html__( 'Could not create the archive file.', 'toypig-relocate' ) );
			}
			$bytes = Relocate_Files::add_map( $zip, $map );
			if ( is_file( $config ) && is_readable( $config ) ) {
				$zip->addFromString( 'files/wp-config.php', self::scrub_config( (string) file_get_contents( $config ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				++$count;
			}
			$files = $count;

			$manifest = array(
				'plugin_version' => RELOCATE_VERSION,
				'created'        => gmdate( 'c' ),
				'site_name'      => get_bloginfo( 'name' ),
				'home'           => home_url(),
				'siteurl'        => site_url(),
				'abspath'        => Relocate_Paths::wp_root(),
				'moved_in'       => $layout['moved_in'],
				'content_zip'    => $layout['content_zip'],
				'table_prefix'   => $wpdb->prefix,
				'wp_version'     => get_bloginfo( 'version' ),
				'php_version'    => PHP_VERSION,
				'db_charset'     => $wpdb->charset,
				'tables'         => $rows,
				'file_count'     => $files,
			);
			$zip->addFromString( 'relocate/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			$zip->addFile( $sqlfile, 'relocate/database.sql' );
			if ( ! $zip->close() ) {
				throw new RuntimeException( esc_html__( 'Could not finish writing the archive (disk full?).', 'toypig-relocate' ) );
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
			'files'     => $files,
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
	 * Folders that make up the site, and where each goes in the archive.
	 *
	 * The WordPress folder is archived as it is. The content, plugins,
	 * must-use plugins, themes and uploads folders are found through
	 * WordPress; any that live outside the WordPress folder are archived
	 * at their usual place inside it, and listed in "moved_in" so the
	 * installer can point the new site at them.
	 *
	 * @return array{roots:array<int,array{dir:string,zip:string,skip:string[]}>,moved_in:string[],content_zip:string}
	 */
	public static function layout() {
		$wp_root     = Relocate_Paths::wp_root();
		$content     = Relocate_Paths::content_dir();
		$content_rel = Relocate_Storage::rel( $content );
		$content_zip = '' !== $content_rel ? $content_rel : 'wp-content';

		$roots   = array(
			array(
				'dir'  => $wp_root,
				'zip'  => '',
				'skip' => array(),
			),
		);
		$covered = array( $wp_root );
		$moved   = array();
		$areas   = array(
			'content'    => array( $content, $content_zip ),
			'plugins'    => array( Relocate_Paths::plugins_dir(), $content_zip . '/plugins' ),
			'mu-plugins' => array( Relocate_Paths::mu_plugins_dir(), $content_zip . '/mu-plugins' ),
			'themes'     => array( untrailingslashit( wp_normalize_path( get_theme_root() ) ), $content_zip . '/themes' ),
			'uploads'    => array( Relocate_Paths::uploads_dir(), $content_zip . '/uploads' ),
		);
		foreach ( $areas as $key => $area ) {
			list( $dir, $zip ) = $area;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$inside = false;
			foreach ( $covered as $done ) {
				if ( Relocate_Paths::is_within( $dir, $done ) ) {
					$inside = true;
					break;
				}
			}
			if ( $inside ) {
				continue;
			}
			// Don't also pack an unused folder of the same name inside the WordPress folder.
			$roots[0]['skip'][] = $zip;
			$roots[]            = array(
				'dir'  => $dir,
				'zip'  => $zip,
				'skip' => array(),
			);
			$covered[]          = $dir;
			$moved[]            = $key;
		}
		return array(
			'roots'       => $roots,
			'moved_in'    => $moved,
			'content_zip' => $content_zip,
		);
	}

	/**
	 * Rows left out of the database dump.
	 *
	 * @param string $prefix Table prefix.
	 * @return array<string,string> Table => SQL condition for rows to keep.
	 */
	public static function dump_filters( $prefix ) {
		$names = array( 'secret_key' );
		foreach ( array( 'auth', 'secure_auth', 'logged_in', 'nonce' ) as $scheme ) {
			$names[] = $scheme . '_key';
			$names[] = $scheme . '_salt';
		}
		return array(
			$prefix . 'options'  => "option_name NOT IN ('" . implode( "','", $names ) . "')",
			$prefix . 'usermeta' => "meta_key <> 'session_tokens'",
		);
	}

	/**
	 * A copy of wp-config.php without its authentication keys and salts.
	 *
	 * The values are replaced with the placeholder from wp-config-sample.php.
	 * The installer writes fresh ones on the new site.
	 *
	 * @param string $config wp-config.php contents.
	 * @return string
	 */
	public static function scrub_config( $config ) {
		$names = 'AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT|WP_CACHE_KEY_SALT';
		return (string) preg_replace(
			'/define\(\s*([\'"])(' . $names . ')\1\s*,\s*(?:([\'"]).*?(?<!\\\\)\3|[^;]*?)\s*\)\s*;/s',
			"define( '$2', 'put your unique phrase here' );",
			$config
		);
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
			throw new RuntimeException( esc_html__( 'Could not write the installer.', 'toypig-relocate' ) );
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
			wp_die( esc_html__( 'Package not found.', 'toypig-relocate' ), 404 );
		}
		$path = Relocate_Storage::path( $package[ $part ] );
		if ( ! is_file( $path ) ) {
			wp_die( esc_html__( 'The package file is missing.', 'toypig-relocate' ), 404 );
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
