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
		 * Adds files to an open zip from a list of zip names and disk paths.
		 *
		 * @param ZipArchive            $zip Zip.
		 * @param array<string,string> $map Zip entry name => path on disk.
		 * @return int Bytes added.
		 * @throws RuntimeException On failure.
		 */
		public static function add_map( ZipArchive $zip, array $map ) {
			$bytes = 0;
			foreach ( $map as $name => $path ) {
				if ( ! $zip->addFile( $path, $name ) ) {
					throw new RuntimeException( esc_html( 'Cannot add ' . $name . ' to the archive.' ) );
				}
				$bytes += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return $bytes;
		}

		/**
		 * Real path of a folder, with forward slashes and no trailing slash.
		 *
		 * @param string $dir Folder.
		 * @return string Real path, or '' when it does not exist.
		 */
		public static function real_dir( $dir ) {
			$real = realpath( $dir );
			return ( false === $real || ! is_dir( $real ) ) ? '' : rtrim( str_replace( '\\', '/', $real ), '/' );
		}

		/**
		 * Creates the folders for a relative path inside a root, one level at a
		 * time, refusing to go through a symbolic link or leave the root.
		 *
		 * @param string $root Real root folder.
		 * @param string $rel  Relative folder path ('' for the root itself).
		 * @return string The folder, or '' when it is not safe or cannot be made.
		 */
		public static function safe_mkdir( $root, $rel ) {
			$cur = $root;
			foreach ( '' === $rel ? array() : explode( '/', $rel ) as $part ) {
				if ( '' === $part || '.' === $part || '..' === $part ) {
					return '';
				}
				$cur .= '/' . $part;
				if ( is_link( $cur ) ) {
					return '';
				}
				if ( ! is_dir( $cur ) && ! @mkdir( $cur, 0755 ) && ! is_dir( $cur ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
					return '';
				}
			}
			$real = self::real_dir( $cur );
			return ( '' !== $real && ( $real === $root || 0 === strpos( $real . '/', $root . '/' ) ) ) ? $real : '';
		}

		/**
		 * Whether an existing file is a plain file inside a root (not a link,
		 * not reached through a linked folder).
		 *
		 * @param string $path File.
		 * @param string $root Root folder.
		 * @return bool
		 */
		public static function is_safe_file( $path, $root ) {
			$root = self::real_dir( $root );
			if ( '' === $root || is_link( $path ) || ! is_file( $path ) ) {
				return false;
			}
			$dir = self::real_dir( dirname( $path ) );
			return '' !== $dir && ( $dir === $root || 0 === strpos( $dir . '/', $root . '/' ) );
		}

		/**
		 * Extracts entries from a zip. Entries are filtered and renamed by a
		 * callback that returns the target relative path or null to skip.
		 *
		 * Nothing is written outside the destination: entries that would pass
		 * through a symbolic link, or replace one, are skipped.
		 *
		 * @param ZipArchive    $zip     Open zip.
		 * @param string        $dest    Destination directory (created if missing).
		 * @param callable|null $map     function( string $entry ): ?string.
		 * @param string[]|null $skipped Receives the targets that were skipped for safety.
		 * @return int Files written.
		 * @throws RuntimeException On failure.
		 */
		public static function extract( ZipArchive $zip, $dest, $map = null, &$skipped = null ) {
			$skipped = array();
			$dest    = rtrim( str_replace( '\\', '/', $dest ), '/' );
			if ( ! is_dir( $dest ) && ! @mkdir( $dest, 0755, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
				throw new RuntimeException( esc_html( 'Cannot create folder ' . $dest ) );
			}
			$root = self::real_dir( $dest );
			if ( '' === $root ) {
				throw new RuntimeException( esc_html( 'Cannot open folder ' . $dest ) );
			}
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
				$target = trim( str_replace( '\\', '/', $target ), '/' );
				$rel    = dirname( $target );
				$dir    = self::safe_mkdir( $root, '.' === $rel ? '' : $rel );
				$path   = $dir . '/' . basename( $target );
				if ( '' === $dir || is_link( $path ) || is_dir( $path ) ) {
					$skipped[] = $target;
					continue;
				}
				$in = $zip->getStream( $entry );
				if ( ! $in ) {
					throw new RuntimeException( esc_html( 'Cannot read ' . $entry . ' from the archive.' ) );
				}
				// Write to a new, uniquely named temp file next to the target, then
				// rename it into place, so a running PHP file is never half-written.
				// Mode "x" fails rather than follow anything already at that name.
				$tmp = $dir . '/.relocate-' . self::token() . '.tmp';
				$out = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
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
		 * Writes a file without following a symbolic link at its path: the
		 * content goes to a new temp file that is then renamed into place,
		 * which replaces a link rather than writing through it.
		 *
		 * @param string $path    Target path.
		 * @param string $content Content.
		 * @param int    $mode    Permissions for the new file.
		 * @throws RuntimeException When the file cannot be written.
		 */
		public static function write_file( $path, $content, $mode = 0644 ) {
			if ( is_dir( $path ) ) {
				throw new RuntimeException( esc_html( 'Cannot write ' . $path . ': a folder is in the way.' ) );
			}
			$tmp = dirname( $path ) . '/.relocate-' . self::token() . '.tmp';
			$out = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $out ) {
				throw new RuntimeException( esc_html( 'Cannot write ' . $path . ' (check folder permissions).' ) );
			}
			$written = fwrite( $out, (string) $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@chmod( $tmp, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			if ( strlen( (string) $content ) !== $written || ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				throw new RuntimeException( esc_html( 'Cannot replace ' . $path ) );
			}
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
