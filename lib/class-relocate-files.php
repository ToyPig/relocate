<?php
/**
 * File walking, zipping and safe extraction (no WordPress).
 *
 * Also embedded in the standalone installer.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit; // Stripped from the generated installer.

if ( ! class_exists( 'Relocate_Files' ) ) :

	/**
	 * File helpers.
	 */
	class Relocate_Files {

		/**
		 * Directory and file names skipped anywhere in the tree.
		 *
		 * @var string[]
		 */
		public static $skip_names = array( '.git', '.svn', '.hg', 'node_modules', '.DS_Store', 'Thumbs.db', '.sass-cache' );

		/**
		 * Lists files under a root, relative paths with forward slashes.
		 *
		 * @param string   $root     Root directory.
		 * @param string[] $excludes Relative paths (files or folders) to skip.
		 * @return string[]
		 */
		public static function walk( $root, array $excludes = array() ) {
			$root     = rtrim( str_replace( '\\', '/', $root ), '/' );
			$excludes = array_map(
				function ( $p ) {
					return trim( str_replace( '\\', '/', $p ), '/' );
				},
				$excludes
			);
			$files    = array();
			$stack    = array( '' );
			while ( $stack ) {
				$rel = array_pop( $stack );
				$dir = '' === $rel ? $root : $root . '/' . $rel;
				$dh  = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! $dh ) {
					continue;
				}
				while ( false !== ( $name = readdir( $dh ) ) ) {
					if ( '.' === $name || '..' === $name || in_array( $name, self::$skip_names, true ) ) {
						continue;
					}
					$child = '' === $rel ? $name : $rel . '/' . $name;
					if ( in_array( $child, $excludes, true ) ) {
						continue;
					}
					$path = $root . '/' . $child;
					if ( is_link( $path ) && is_dir( $path ) ) {
						continue; // Do not follow directory links.
					}
					if ( is_dir( $path ) ) {
						$stack[] = $child;
					} elseif ( is_file( $path ) && is_readable( $path ) ) {
						$files[] = $child;
					}
				}
				closedir( $dh );
			}
			sort( $files );
			return $files;
		}

		/**
		 * Adds files to an open zip under a prefix.
		 *
		 * @param ZipArchive $zip    Zip.
		 * @param string     $root   Root on disk.
		 * @param string[]   $files  Relative paths.
		 * @param string     $prefix Prefix inside the zip.
		 * @return int Bytes added.
		 * @throws RuntimeException On failure.
		 */
		public static function add_to_zip( ZipArchive $zip, $root, array $files, $prefix = '' ) {
			$root  = rtrim( $root, '/\\' );
			$bytes = 0;
			foreach ( $files as $rel ) {
				$path = $root . '/' . $rel;
				if ( ! $zip->addFile( $path, $prefix . $rel ) ) {
					throw new RuntimeException( esc_html( 'Cannot add ' . $rel . ' to the archive.' ) );
				}
				$bytes += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return $bytes;
		}

		/**
		 * Whether a zip entry name is safe to extract.
		 *
		 * @param string $name Entry name.
		 * @return bool
		 */
		public static function safe_entry( $name ) {
			$name = str_replace( '\\', '/', $name );
			if ( '' === $name || '/' === $name[0] || preg_match( '#^[a-zA-Z]:#', $name ) || false !== strpos( $name, "\0" ) ) {
				return false;
			}
			foreach ( explode( '/', $name ) as $part ) {
				if ( '..' === $part ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Extracts entries from a zip. Entries are filtered and renamed by a
		 * callback that returns the target relative path or null to skip.
		 *
		 * @param ZipArchive    $zip  Open zip.
		 * @param string        $dest Destination directory.
		 * @param callable|null $map  function( string $entry ): ?string.
		 * @return int Files written.
		 * @throws RuntimeException On failure.
		 */
		public static function extract( ZipArchive $zip, $dest, $map = null ) {
			$dest  = rtrim( $dest, '/\\' );
			$count = 0;
			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$entry = $zip->getNameIndex( $i );
				if ( false === $entry || '/' === substr( $entry, -1 ) ) {
					continue;
				}
				$target = $map ? call_user_func( $map, $entry ) : $entry;
				if ( null === $target || ! self::safe_entry( $target ) ) {
					continue;
				}
				$path = $dest . '/' . $target;
				$dir  = dirname( $path );
				if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
					throw new RuntimeException( esc_html( 'Cannot create folder ' . $dir ) );
				}
				$in = $zip->getStream( $entry );
				if ( ! $in ) {
					throw new RuntimeException( esc_html( 'Cannot read ' . $entry . ' from the archive.' ) );
				}
				// Write to a temp file then rename, so a running PHP file is never half-written.
				$tmp = $path . '.relocate-tmp';
				$out = @fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				if ( ! $out ) {
					fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					throw new RuntimeException( esc_html( 'Cannot write ' . $path . ' (check folder permissions).' ) );
				}
				stream_copy_to_stream( $in, $out );
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
					throw new RuntimeException( esc_html( 'Cannot replace ' . $path ) );
				}
				++$count;
			}
			return $count;
		}

		/**
		 * Random token.
		 *
		 * @param int $bytes Bytes of entropy.
		 * @return string
		 */
		public static function token( $bytes = 8 ) {
			return bin2hex( random_bytes( $bytes ) );
		}
	}

endif;
