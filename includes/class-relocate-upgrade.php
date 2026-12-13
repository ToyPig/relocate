<?php
/**
 * One-time carry-over of data saved by this plugin under its old name (WP Site Mover, 0.2.0 and earlier).
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upgrade routine.
 */
class Relocate_Upgrade {

	const VERSION_OPTION = 'relocate_version';

	/**
	 * Runs once per new version.
	 */
	public static function maybe_run() {
		if ( get_option( self::VERSION_OPTION ) === RELOCATE_VERSION ) {
			return;
		}
		self::from_old_name();
		update_option( self::VERSION_OPTION, RELOCATE_VERSION, false );
	}

	/**
	 * Copies settings and post matching keys saved under the old "wpsm" prefix.
	 * Old packages are not carried over: build a new one.
	 */
	private static function from_old_name() {
		global $wpdb;
		$options = array(
			'wpsm_settings' => Relocate_Remote::SETTINGS,
			'wpsm_options'  => Relocate_Settings::OPTION,
			'wpsm_baseline' => Relocate_Changes::BASELINE,
		);
		foreach ( $options as $old => $new ) {
			$value = get_option( $old, null );
			if ( null !== $value && null === get_option( $new, null ) ) {
				update_option( $new, $value, false );
			}
		}
		// Keeps posts matched across sites that both ran the old version.
		// One-time bulk rename of this plugin's own meta key.
		$wpdb->update( $wpdb->postmeta, array( 'meta_key' => Relocate_Changes::UID_META ), array( 'meta_key' => '_wpsm_uid' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}
}
