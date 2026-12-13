<?php
/**
 * Plugin Name:       WP Site Mover
 * Description:       Duplicate a whole WordPress site into one archive plus a standalone installer, and push later changes (files, chosen pages, posts, menus and settings) from one site to another.
 * Version:           0.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Jordan Trainor
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-site-mover
 *
 * @package WPSiteMover
 */

defined( 'ABSPATH' ) || exit;

define( 'WPSM_VERSION', '0.2.0' );
define( 'WPSM_FILE', __FILE__ );
define( 'WPSM_DIR', __DIR__ );

require_once __DIR__ . '/lib/class-wpsm-search-replace.php';
require_once __DIR__ . '/lib/class-wpsm-database.php';
require_once __DIR__ . '/lib/class-wpsm-files.php';
require_once __DIR__ . '/includes/class-wpsm-storage.php';
require_once __DIR__ . '/includes/class-wpsm-settings.php';
require_once __DIR__ . '/includes/class-wpsm-package.php';
require_once __DIR__ . '/includes/class-wpsm-changes.php';
require_once __DIR__ . '/includes/class-wpsm-receiver.php';
require_once __DIR__ . '/includes/class-wpsm-remote.php';
require_once __DIR__ . '/includes/class-wpsm-admin.php';

add_action(
	'plugins_loaded',
	function () {
		if ( is_multisite() ) {
			return; // Multisite is not supported.
		}
		WPSM_Admin::init();
		WPSM_Remote::init();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-wpsm-cli.php';
	WP_CLI::add_command( 'site-mover', 'WPSM_CLI' );
}
