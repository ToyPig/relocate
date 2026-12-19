<?php
/**
 * Plugin Name:       ToyPig Relocate – Site Migration & Sync
 * Description:       Duplicate a whole WordPress site into one archive plus a standalone installer, and push later changes (files, chosen pages, posts, menus and settings) from one site to another.
 * Version:           0.4.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Jordan Trainor
 * License:           GPL-2.0-or-later
 * Text Domain:       toypig-relocate
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

define( 'RELOCATE_VERSION', '0.4.1' );
define( 'RELOCATE_FILE', __FILE__ );
define( 'RELOCATE_DIR', untrailingslashit( plugin_dir_path( __FILE__ ) ) );

require_once RELOCATE_DIR . '/lib/class-relocate-search-replace.php';
require_once RELOCATE_DIR . '/lib/class-relocate-database.php';
require_once RELOCATE_DIR . '/lib/class-relocate-files.php';
require_once RELOCATE_DIR . '/includes/class-relocate-paths.php';
require_once RELOCATE_DIR . '/includes/class-relocate-storage.php';
require_once RELOCATE_DIR . '/includes/class-relocate-settings.php';
require_once RELOCATE_DIR . '/includes/class-relocate-package.php';
require_once RELOCATE_DIR . '/includes/class-relocate-changes.php';
require_once RELOCATE_DIR . '/includes/class-relocate-receiver.php';
require_once RELOCATE_DIR . '/includes/class-relocate-remote.php';
require_once RELOCATE_DIR . '/includes/class-relocate-admin.php';

add_action(
	'plugins_loaded',
	function () {
		if ( is_multisite() ) {
			return; // Multisite is not supported.
		}
		Relocate_Admin::init();
		Relocate_Remote::init();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once RELOCATE_DIR . '/includes/class-relocate-cli.php';
	WP_CLI::add_command( 'relocate', 'Relocate_CLI' );
}
