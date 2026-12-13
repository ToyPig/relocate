<?php
/**
 * WP-CLI commands.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds packages and applies change files from the command line.
 */
class Relocate_CLI {

	/**
	 * Builds a full package (archive + installer.php).
	 *
	 * ## OPTIONS
	 *
	 * [--dir=<dir>]
	 * : Also copy the archive and installer.php into this folder.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function package( $args, $assoc_args ) {
		$p = Relocate_Package::build();
		WP_CLI::log( sprintf( 'Archive:     %s (%s)', Relocate_Storage::path( $p['archive'] ), size_format( $p['size'] ) ) );
		WP_CLI::log( sprintf( 'Installer:   %s', Relocate_Storage::path( $p['installer'] ) ) );
		WP_CLI::log( sprintf( 'Install key: %s', $p['key'] ) );
		if ( ! empty( $assoc_args['dir'] ) ) {
			$dir = rtrim( $assoc_args['dir'], '/' );
			wp_mkdir_p( $dir );
			copy( Relocate_Storage::path( $p['archive'] ), $dir . '/' . $p['archive'] );
			copy( Relocate_Storage::path( $p['installer'] ), $dir . '/installer.php' );
			WP_CLI::log( 'Copied to ' . $dir );
		}
		WP_CLI::success( 'Package built.' );
	}

	/**
	 * Lists packages.
	 *
	 * @subcommand list
	 */
	public function list_() {
		$rows = array();
		foreach ( Relocate_Package::all() as $p ) {
			$rows[] = array(
				'id'      => $p['id'],
				'created' => $p['created'],
				'size'    => size_format( $p['size'] ),
				'key'     => $p['key'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'created', 'size', 'key' ) );
	}

	/**
	 * Builds a change file.
	 *
	 * ## OPTIONS
	 *
	 * [--areas=<areas>]
	 * : Comma-separated file areas, e.g. themes/woodlandwakeup,uploads
	 *
	 * [--posts=<ids>]
	 * : Comma-separated post ids.
	 *
	 * [--menus=<ids>]
	 * : Comma-separated menu ids.
	 *
	 * [--options=<groups>]
	 * : Comma-separated: identity,reading,permalinks,customizer,site_icon
	 *
	 * [--all-files]
	 * : Send every file in the areas, not only changed ones.
	 *
	 * [--push]
	 * : Push to the connected site instead of keeping the file.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function changes( $args, $assoc_args ) {
		$list   = function ( $key ) use ( $assoc_args ) {
			return empty( $assoc_args[ $key ] ) ? array() : array_filter( array_map( 'trim', explode( ',', $assoc_args[ $key ] ) ) );
		};
		$bundle = Relocate_Changes::build(
			array(
				'areas'     => $list( 'areas' ),
				'posts'     => array_map( 'intval', $list( 'posts' ) ),
				'menus'     => array_map( 'intval', $list( 'menus' ) ),
				'options'   => $list( 'options' ),
				'all_files' => ! empty( $assoc_args['all-files'] ),
			)
		);
		WP_CLI::log( wp_json_encode( $bundle['summary'] ) );
		if ( ! empty( $assoc_args['push'] ) ) {
			try {
				$report = Relocate_Remote::push( $bundle['path'] );
			} finally {
				wp_delete_file( $bundle['path'] );
			}
			Relocate_Changes::record_baseline( $bundle['areas'] );
			foreach ( (array) ( $report['log'] ?? array() ) as $line ) {
				WP_CLI::log( $line );
			}
			foreach ( (array) ( $report['warnings'] ?? array() ) as $line ) {
				WP_CLI::warning( $line );
			}
			WP_CLI::success( 'Pushed.' );
			return;
		}
		Relocate_Changes::record_baseline( $bundle['areas'] );
		WP_CLI::success( 'Change file: ' . $bundle['path'] );
	}

	/**
	 * Applies a change file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Change file (.zip).
	 *
	 * @param array $args Args.
	 */
	public function apply( $args ) {
		$report = Relocate_Receiver::apply_file( $args[0] );
		foreach ( $report['log'] as $line ) {
			WP_CLI::log( $line );
		}
		foreach ( $report['warnings'] as $line ) {
			WP_CLI::warning( $line );
		}
		WP_CLI::success( 'Applied.' );
	}
}
