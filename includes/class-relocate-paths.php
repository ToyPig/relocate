<?php
/**
 * Where plugins, themes, must-use plugins and uploads live on this site.
 *
 * Change files name each file by its area ("plugins/akismet/akismet.php",
 * "themes/twentytwentyfive/style.css", "uploads/2025/01/a.jpg"), never by
 * a disk path, so both sites can keep these folders wherever they like.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves area paths to folders on this site.
 */
class Relocate_Paths {

	/**
	 * The WordPress folder, normalized, without a trailing slash.
	 *
	 * @return string
	 */
	public static function wp_root() {
		return untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * The content folder, normalized, without a trailing slash.
	 *
	 * @return string
	 */
	public static function content_dir() {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
	}

	/**
	 * The plugins folder.
	 *
	 * @return string
	 */
	public static function plugins_dir() {
		return untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
	}

	/**
	 * The must-use plugins folder.
	 *
	 * @return string
	 */
	public static function mu_plugins_dir() {
		return untrailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
	}

	/**
	 * The uploads base folder.
	 *
	 * @return string
	 */
	public static function uploads_dir() {
		$uploads = wp_get_upload_dir();
		return untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
	}

	/**
	 * The folder of a theme, in whichever theme root holds it. A theme this
	 * site does not have yet goes in the default theme root.
	 *
	 * @param string $slug Theme folder name.
	 * @return string
	 */
	public static function theme_dir( $slug ) {
		return untrailingslashit( wp_normalize_path( get_theme_root( $slug ) ) ) . '/' . $slug;
	}

	/**
	 * Splits an area path into its area and the rest.
	 *
	 * The area is "plugins", "mu-plugins", "uploads" or "themes/<slug>".
	 *
	 * @param string $rel Area path, e.g. "themes/foo/style.css".
	 * @return array{0:string,1:string}|null Area and path inside it, or null when not an area path.
	 */
	public static function split( $rel ) {
		$rel = trim( str_replace( '\\', '/', (string) $rel ), '/' );
		if ( '' === $rel || ! Relocate_Files::safe_entry( $rel ) ) {
			return null;
		}
		$parts = explode( '/', $rel );
		$top   = array_shift( $parts );
		if ( 'themes' === $top ) {
			$slug = array_shift( $parts );
			if ( null === $slug || '' === $slug ) {
				return null;
			}
			return array( 'themes/' . $slug, implode( '/', $parts ) );
		}
		if ( in_array( $top, array( 'plugins', 'mu-plugins', 'uploads' ), true ) ) {
			return array( $top, implode( '/', $parts ) );
		}
		return null;
	}

	/**
	 * The folder on this site for an area.
	 *
	 * @param string $area "plugins", "mu-plugins", "uploads" or "themes/<slug>".
	 * @return string Folder, or '' for an unknown area.
	 */
	public static function area_dir( $area ) {
		$area = trim( (string) $area, '/' );
		if ( 0 === strpos( $area, 'themes/' ) ) {
			$slug = substr( $area, 7 );
			return ( '' !== $slug && false === strpos( $slug, '/' ) && Relocate_Files::safe_entry( $slug ) ) ? self::theme_dir( $slug ) : '';
		}
		switch ( $area ) {
			case 'plugins':
				return self::plugins_dir();
			case 'mu-plugins':
				return self::mu_plugins_dir();
			case 'uploads':
				return self::uploads_dir();
		}
		return '';
	}

	/**
	 * The full path on this site for an area path.
	 *
	 * @param string $rel Area path, e.g. "plugins/akismet/akismet.php".
	 * @return string Path, or '' when it is not an area path.
	 */
	public static function to_abs( $rel ) {
		$split = self::split( $rel );
		if ( ! $split ) {
			return '';
		}
		$dir = self::area_dir( $split[0] );
		if ( '' === $dir ) {
			return '';
		}
		return '' === $split[1] ? $dir : $dir . '/' . $split[1];
	}

	/**
	 * Whether a path is a folder or inside it.
	 *
	 * @param string $path   Path.
	 * @param string $folder Folder.
	 * @return bool
	 */
	public static function is_within( $path, $folder ) {
		$path   = untrailingslashit( wp_normalize_path( $path ) );
		$folder = untrailingslashit( wp_normalize_path( $folder ) );
		return '' !== $folder && ( $path === $folder || 0 === strpos( $path, $folder . '/' ) );
	}
}
