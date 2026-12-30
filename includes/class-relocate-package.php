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
			$scrubbed = ( is_file( $config ) && is_readable( $config ) ) ? self::scrub_config( (string) file_get_contents( $config ) ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( null !== $scrubbed ) {
				$zip->addFromString( 'files/wp-config.php', $scrubbed );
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
	 * Names of the wp-config.php constants that hold authentication keys and salts.
	 */
	const SECRET_CONSTANTS = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'WP_CACHE_KEY_SALT' );

	/**
	 * A copy of wp-config.php without its authentication keys and salts.
	 *
	 * The file is read with PHP's own tokenizer, so every way of declaring
	 * the constants is found: define() with any spacing, quotes, case or a
	 * leading backslash, and const declarations. Their values become the
	 * placeholder from wp-config-sample.php; the installer writes fresh ones.
	 *
	 * As a last check, the result must not contain this site's actual key or
	 * salt values anywhere (for example set through a variable). The values
	 * are only compared here, never stored or sent. If one is still present,
	 * null is returned and the package carries no wp-config.php at all: the
	 * installer then starts from wp-config-sample.php.
	 *
	 * @param string $config wp-config.php contents.
	 * @return string|null Scrubbed contents, or null when it cannot be made safe.
	 */
	public static function scrub_config( $config ) {
		$tokens = token_get_all( (string) $config );
		$count  = count( $tokens );
		$out    = '';
		$i      = 0;
		$const  = false; // Inside a const statement, which can declare several names.
		while ( $i < $count ) {
			if ( is_array( $tokens[ $i ] ) && T_CONST === $tokens[ $i ][0] ) {
				$const = true;
			} elseif ( ';' === $tokens[ $i ] ) {
				$const = false;
			}
			$value = self::secret_value_range( $tokens, $i, $const );
			if ( $value ) {
				list( $from, $to ) = $value;
				for ( $k = $i; $k < $from; $k++ ) {
					$out .= is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
				}
				$out .= " 'put your unique phrase here' ";
				$i    = $to;
				continue;
			}
			$out .= is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
			++$i;
		}

		foreach ( self::SECRET_CONSTANTS as $name ) {
			if ( ! defined( $name ) ) {
				continue;
			}
			$secret = (string) constant( $name );
			if ( strlen( $secret ) < 8 || 'put your unique phrase here' === $secret ) {
				continue;
			}
			foreach ( array( $secret, addcslashes( $secret, "\\'" ), addcslashes( $secret, '\\"$' ) ) as $form ) {
				if ( false !== strpos( $out, $form ) ) {
					return null;
				}
			}
		}
		return $out;
	}

	/**
	 * If the tokens at a position start a declaration of a key or salt,
	 * returns where its value starts and ends.
	 *
	 * @param array $tokens   Tokens from token_get_all().
	 * @param int   $i        Position.
	 * @param bool  $in_const Whether the position is inside a const statement.
	 * @return array{0:int,1:int}|null Index of the first value token and of the token just after the value.
	 */
	private static function secret_value_range( array $tokens, $i, $in_const = false ) {
		$token = $tokens[ $i ];
		if ( ! is_array( $token ) ) {
			return null;
		}
		$word = strtolower( ltrim( $token[1], '\\' ) );

		if ( 'define' === $word && in_array( $token[0], self::name_tokens(), true ) ) {
			$open = self::next_code( $tokens, $i + 1 );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				return null;
			}
			$name = self::next_code( $tokens, $open + 1 );
			if ( null === $name || ! is_array( $tokens[ $name ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $name ][0] ) {
				return null;
			}
			if ( ! in_array( trim( substr( $tokens[ $name ][1], 1, -1 ) ), self::SECRET_CONSTANTS, true ) ) {
				return null;
			}
			$comma = self::next_code( $tokens, $name + 1 );
			if ( null === $comma || ',' !== $tokens[ $comma ] ) {
				return null;
			}
			$end = self::value_end( $tokens, $comma + 1, array( ')', ',' ) );
			return null === $end ? null : array( $comma + 1, $end );
		}

		if ( T_CONST === $token[0] || ( $in_const && T_STRING === $token[0] ) ) {
			$name = T_CONST === $token[0] ? self::next_code( $tokens, $i + 1 ) : $i;
			if ( null === $name || ! is_array( $tokens[ $name ] ) || ! in_array( $tokens[ $name ][1], self::SECRET_CONSTANTS, true ) ) {
				return null;
			}
			$equals = self::next_code( $tokens, $name + 1 );
			if ( null === $equals || '=' !== $tokens[ $equals ] ) {
				return null;
			}
			$end = self::value_end( $tokens, $equals + 1, array( ';', ',' ) );
			return null === $end ? null : array( $equals + 1, $end );
		}
		return null;
	}

	/**
	 * Token types that can hold a function name such as define or \define.
	 *
	 * @return int[]
	 */
	private static function name_tokens() {
		$types = array( T_STRING );
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) ) {
			$types[] = T_NAME_FULLY_QUALIFIED;
		}
		return $types;
	}

	/**
	 * Index of the next token that is not whitespace or a comment.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Start.
	 * @return int|null
	 */
	private static function next_code( array $tokens, $i ) {
		$count = count( $tokens );
		for ( ; $i < $count; $i++ ) {
			if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $i;
		}
		return null;
	}

	/**
	 * Index of the token that ends a value: the first of the stop characters
	 * outside any brackets.
	 *
	 * @param array    $tokens Tokens.
	 * @param int      $i      Start of the value.
	 * @param string[] $stops  Characters that end the value.
	 * @return int|null
	 */
	private static function value_end( array $tokens, $i, array $stops ) {
		$depth = 0;
		$count = count( $tokens );
		for ( ; $i < $count; $i++ ) {
			$t = is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
			if ( 0 === $depth && in_array( $t, $stops, true ) ) {
				return $i;
			}
			if ( in_array( $t, array( '(', '[', '{', '${' ), true ) || ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( in_array( $t, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( $depth < 0 ) {
					return null;
				}
			}
		}
		return null;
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
		foreach ( array( 'class-relocate-search-replace.php', 'class-relocate-database.php', 'class-relocate-files.php', 'class-relocate-config-file.php' ) as $file ) {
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
