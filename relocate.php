<?php
/**
 * Plugin Name:       Relocate
 * Description:       Duplicate a whole WordPress site into one archive plus a standalone installer, and push later changes (files, chosen pages, posts, menus and settings) from one site to another.
 * Version:           0.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Jordan Trainor
 * License:           GPL-2.0-or-later
 * Text Domain:       relocate
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

define( 'RELOCATE_VERSION', '0.3.0' );
define( 'RELOCATE_FILE', __FILE__ );
define( 'RELOCATE_DIR', __DIR__ );

require_once __DIR__ . '/lib/class-relocate-search-replace.php';
require_once __DIR__ . '/lib/class-relocate-database.php';
require_once __DIR__ . '/lib/class-relocate-files.php';
require_once __DIR__ . '/includes/class-relocate-storage.php';
require_once __DIR__ . '/includes/class-relocate-settings.php';
require_once __DIR__ . '/includes/class-relocate-package.php';
require_once __DIR__ . '/includes/class-relocate-changes.php';
require_once __DIR__ . '/includes/class-relocate-receiver.php';
require_once __DIR__ . '/includes/class-relocate-remote.php';
require_once __DIR__ . '/includes/class-relocate-admin.php';
require_once __DIR__ . '/includes/class-relocate-upgrade.php';

add_action(
	'plugins_loaded',
	function () {
		if ( is_multisite() ) {
			return; // Multisite is not supported.
		}
		Relocate_Upgrade::maybe_run();
		Relocate_Admin::init();
		Relocate_Remote::init();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-relocate-cli.php';
	WP_CLI::add_command( 'relocate', 'Relocate_CLI' );
}
