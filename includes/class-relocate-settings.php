<?php
/**
 * User settings that are not tied to one site's connection.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings: folders to ignore.
 */
class Relocate_Settings {

	const OPTION = 'relocate_options';

	/**
	 * Settings with defaults.
	 *
	 * @return array{excludes:string[]}
	 */
	public static function get() {
		$s             = get_option( self::OPTION, array() );
		$s             = wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'excludes' => array(),
			)
		);
		$s['excludes'] = self::sanitize_excludes( $s['excludes'] );
		return $s;
	}

	/**
	 * Folders and files the user chose to ignore, relative to the WordPress folder.
	 *
	 * @return string[]
	 */
	public static function excludes() {
		return self::get()['excludes'];
	}

	/**
	 * Saves settings.
	 *
	 * @param array $changes Changes.
	 * @return array Saved settings.
	 */
	public static function save( array $changes ) {
		$s = self::get();
		if ( array_key_exists( 'excludes', $changes ) ) {
			$s['excludes'] = self::sanitize_excludes( $changes['excludes'] );
		}
		update_option( self::OPTION, $s, false );
		return $s;
	}

	/**
	 * Cleans a list of paths: one per line or an array. Each is relative to
	 * the WordPress folder, or a full path for folders outside it.
	 *
	 * Lines starting with # are ignored. Paths with ".." parts are dropped.
	 *
	 * @param string|string[] $raw Paths.
	 * @return string[]
	 */
	public static function sanitize_excludes( $raw ) {
		$lines = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n/', (string) $raw );
		$out   = array();
		foreach ( $lines as $line ) {
			$path = trim( str_replace( '\\', '/', sanitize_text_field( (string) $line ) ) );
			if ( '' === $path || '#' === $path[0] ) {
				continue;
			}
			$path     = preg_replace( '#/+#', '/', $path );
			$absolute = self::is_absolute( $path );
			$check    = $absolute ? preg_replace( '#^([a-zA-Z]:)?/#', '', $path ) : $path;
			$check    = trim( $check, '/' );
			if ( '' === $check || preg_match( '#(^|/)\.\.?(/|$)#', $check ) || false !== strpos( $check, ':' ) ) {
				continue;
			}
			$out[] = $absolute ? untrailingslashit( $path ) : $check;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether a cleaned path is a full path rather than relative to the WordPress folder.
	 *
	 * @param string $path Path with forward slashes.
	 * @return bool
	 */
	public static function is_absolute( $path ) {
		return (bool) preg_match( '#^([a-zA-Z]:)?/#', (string) $path );
	}

	/**
	 * Settings as a portable export.
	 *
	 * Connection details (site addresses and keys) are never included.
	 *
	 * @return array
	 */
	public static function export() {
		return array(
			'plugin'   => 'relocate',
			'type'     => 'settings',
			'format'   => 1,
			'version'  => RELOCATE_VERSION,
			'source'   => home_url(),
			'exported' => gmdate( 'c' ),
			'settings' => array(
				'excludes' => self::excludes(),
			),
		);
	}

	/**
	 * Imports an export made by export().
	 *
	 * @param mixed $data Decoded export.
	 * @return array Saved settings.
	 * @throws RuntimeException When the data is not a Relocate settings export.
	 */
	public static function import( $data ) {
		if ( ! is_array( $data ) || ( $data['plugin'] ?? '' ) !== 'relocate' || ( $data['type'] ?? '' ) !== 'settings' || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			throw new RuntimeException( esc_html__( 'This is not a Relocate settings file.', 'toypig-relocate' ) );
		}
		if ( (int) ( $data['format'] ?? 0 ) > 1 ) {
			throw new RuntimeException( esc_html__( 'The settings were exported by a newer Relocate. Update the plugin on this site first.', 'toypig-relocate' ) );
		}
		$changes = array();
		if ( isset( $data['settings']['excludes'] ) ) {
			$changes['excludes'] = (array) $data['settings']['excludes'];
		}
		return self::save( $changes );
	}
}
