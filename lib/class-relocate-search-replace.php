<?php
/**
 * Serialization-safe search and replace.
 *
 * This file has no WordPress dependency: it is also embedded in the
 * standalone installer.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit; // Stripped from the generated installer.

if ( ! class_exists( 'Relocate_Search_Replace' ) ) :

	/**
	 * Replaces strings inside plain, serialized and JSON-encoded values,
	 * and runs that replacement over database tables through mysqli.
	 */
	class Relocate_Search_Replace {

		/**
		 * Search => replace pairs, longest search first.
		 *
		 * @var array<string,string>
		 */
		private $pairs = array();

		/**
		 * Number of values changed.
		 *
		 * @var int
		 */
		public $changes = 0;

		/**
		 * Constructor.
		 *
		 * @param array<string,string> $pairs Search => replace.
		 */
		public function __construct( array $pairs ) {
			foreach ( $pairs as $from => $to ) {
				$from = (string) $from;
				if ( '' !== $from && $from !== (string) $to ) {
					$this->pairs[ $from ] = (string) $to;
				}
			}
			uksort(
				$this->pairs,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
		}

		/**
		 * Builds the replacement pairs for a move from one URL/path to another.
		 *
		 * Covers http/https variants of the old URL, JSON-escaped and
		 * URL-encoded forms, and the old filesystem path.
		 *
		 * @param string $old_url  Old home URL.
		 * @param string $new_url  New home URL.
		 * @param string $old_path Old ABSPATH.
		 * @param string $new_path New ABSPATH.
		 * @param array  $extra    Extra old URLs (e.g. siteurl when it differs from home).
		 * @return array<string,string>
		 */
		public static function build_pairs( $old_url, $new_url, $old_path = '', $new_path = '', array $extra = array() ) {
			$new_url = rtrim( $new_url, '/' );
			$pairs   = array();

			foreach ( array_merge( array( $old_url ), $extra ) as $url ) {
				$url = rtrim( (string) $url, '/' );
				if ( '' === $url ) {
					continue;
				}
				$no_scheme = preg_replace( '#^https?:#i', '', $url ); // //host/path.
				$target    = $new_url;
				// If the extra URL is a sub-path of home (e.g. /wp), keep the suffix.
				if ( rtrim( $old_url, '/' ) !== $url && 0 === strpos( $url, rtrim( $old_url, '/' ) ) ) {
					$target = $new_url . substr( $url, strlen( rtrim( $old_url, '/' ) ) );
				}
				foreach ( array( 'http:' . $no_scheme, 'https:' . $no_scheme ) as $variant ) {
					$pairs[ $variant ]                           = $target;
					$pairs[ str_replace( '/', '\/', $variant ) ] = str_replace( '/', '\/', $target );
					$pairs[ rawurlencode( $variant ) ]           = rawurlencode( $target );
				}
			}

			$old_path = rtrim( str_replace( '\\', '/', (string) $old_path ), '/' );
			$new_path = rtrim( str_replace( '\\', '/', (string) $new_path ), '/' );
			if ( '' !== $old_path && '' !== $new_path && $old_path !== $new_path && strlen( $old_path ) > 3 ) {
				$pairs[ $old_path ]                           = $new_path;
				$pairs[ str_replace( '/', '\/', $old_path ) ] = str_replace( '/', '\/', $new_path );
			}

			return $pairs;
		}

		/**
		 * Whether there is anything to replace.
		 *
		 * @return bool
		 */
		public function has_pairs() {
			return ! empty( $this->pairs );
		}

		/**
		 * The search strings.
		 *
		 * @return string[]
		 */
		public function searches() {
			return array_keys( $this->pairs );
		}

		/**
		 * Replaces in any value (string, array, object). Serialized strings
		 * are unserialized, replaced and re-serialized so lengths stay valid.
		 *
		 * @param mixed $data  Value.
		 * @param int   $depth Recursion depth.
		 * @return mixed
		 */
		public function replace( $data, $depth = 0 ) {
			if ( $depth > 64 ) {
				return $data;
			}

			if ( is_string( $data ) ) {
				if ( ! $this->contains_search( $data ) ) {
					return $data;
				}
				if ( self::is_serialized( $data ) ) {
					return $this->replace_serialized( $data, $depth );
				}
				return strtr( $data, $this->pairs );
			}

			if ( is_array( $data ) ) {
				foreach ( $data as $key => $value ) {
					$data[ $key ] = $this->replace( $value, $depth + 1 );
				}
				return $data;
			}

			if ( is_object( $data ) ) {
				if ( $data instanceof __PHP_Incomplete_Class ) {
					return $this->replace_incomplete_object( $data, $depth );
				}
				if ( $data instanceof stdClass ) {
					foreach ( get_object_vars( $data ) as $key => $value ) {
						$data->$key = $this->replace( $value, $depth + 1 );
					}
				}
				return $data;
			}

			return $data;
		}

		/**
		 * Replaces inside a serialized string.
		 *
		 * @param string $data  Serialized data.
		 * @param int    $depth Depth.
		 * @return string
		 */
		private function replace_serialized( $data, $depth ) {
			// Custom-serialized objects (C:) cannot be rebuilt safely: leave them.
			if ( preg_match( '/(^|[;{}])C:\d+:"/', $data ) ) {
				return $data;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$value = @unserialize( $data, array( 'allowed_classes' => false ) );
			if ( false === $value && 'b:0;' !== $data ) {
				// Broken serialization: a plain replacement would make it worse.
				return $data;
			}
			$new = $this->replace( $value, $depth + 1 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			return serialize( $new );
		}

		/**
		 * Replaces inside an object whose class is not loaded, keeping its
		 * class name and property visibility.
		 *
		 * @param __PHP_Incomplete_Class $obj   Object.
		 * @param int                    $depth Depth.
		 * @return mixed
		 */
		private function replace_incomplete_object( $obj, $depth ) {
			$props = (array) $obj;
			$class = isset( $props['__PHP_Incomplete_Class_Name'] ) ? $props['__PHP_Incomplete_Class_Name'] : '';
			unset( $props['__PHP_Incomplete_Class_Name'] );
			if ( '' === $class ) {
				return $obj;
			}
			foreach ( $props as $key => $value ) {
				$props[ $key ] = $this->replace( $value, $depth + 1 );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			$array_s  = serialize( $props ); // Gives a:N:{...}.
			$object_s = 'O:' . strlen( $class ) . ':"' . $class . '":' . substr( $array_s, 2 );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$rebuilt = @unserialize( $object_s, array( 'allowed_classes' => false ) );
			return false === $rebuilt ? $obj : $rebuilt;
		}

		/**
		 * Whether a string contains any search string.
		 *
		 * @param string $value Value.
		 * @return bool
		 */
		private function contains_search( $value ) {
			foreach ( $this->pairs as $from => $to ) {
				if ( false !== strpos( $value, $from ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Same rules as WordPress's is_serialized().
		 *
		 * @param mixed $data Value.
		 * @return bool
		 */
		public static function is_serialized( $data ) {
			if ( ! is_string( $data ) ) {
				return false;
			}
			$data = trim( $data );
			if ( 'N;' === $data ) {
				return true;
			}
			if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
				return false;
			}
			$last = substr( $data, -1 );
			if ( ';' !== $last && '}' !== $last ) {
				return false;
			}
			$token = $data[0];
			switch ( $token ) {
				case 's':
					if ( '"' !== substr( $data, -2, 1 ) ) {
						return false;
					}
					// Fall through.
				case 'a':
				case 'O':
				case 'E':
					return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
				case 'b':
				case 'i':
				case 'd':
					return (bool) preg_match( "/^{$token}:[0-9.E+-]+;$/", $data );
			}
			return false;
		}

		/**
		 * Runs the replacement over every text column of the given tables.
		 *
		 * @param mysqli   $db     Connection.
		 * @param string[] $tables Table names.
		 * @param string[] $skip   "table.column" entries to leave alone.
		 * @return array{rows:int,tables:int,skipped:string[]}
		 */
		public function run_on_tables( mysqli $db, array $tables, array $skip = array() ) {
			$report = array(
				'rows'    => 0,
				'tables'  => 0,
				'skipped' => array(),
			);
			if ( ! $this->has_pairs() ) {
				return $report;
			}

			foreach ( $tables as $table ) {
				$columns = $db->query( 'SHOW COLUMNS FROM `' . str_replace( '`', '``', $table ) . '`' );
				if ( ! $columns ) {
					continue;
				}
				$pk   = array();
				$text = array();
				while ( $col = $columns->fetch_assoc() ) {
					if ( 'PRI' === $col['Key'] ) {
						$pk[] = $col['Field'];
					}
					$type = strtolower( $col['Type'] );
					if ( preg_match( '/^(var)?char|text/', $type ) && ! in_array( $table . '.' . $col['Field'], $skip, true ) ) {
						$text[] = $col['Field'];
					}
				}
				$columns->free();

				if ( empty( $text ) ) {
					continue;
				}
				if ( empty( $pk ) ) {
					$report['skipped'][] = $table . ' (no primary key)';
					continue;
				}

				$changed           = $this->replace_in_table( $db, $table, $pk, array_values( array_diff( $text, $pk ) ) );
				$report['rows']   += $changed;
				$report['tables'] += $changed > 0 ? 1 : 0;
			}

			return $report;
		}

		/**
		 * Replaces in one table.
		 *
		 * @param mysqli   $db    Connection.
		 * @param string   $table Table.
		 * @param string[] $pk    Primary key columns.
		 * @param string[] $text  Text columns.
		 * @return int Rows changed.
		 * @throws RuntimeException On failure.
		 */
		private function replace_in_table( mysqli $db, $table, array $pk, array $text ) {
			if ( empty( $text ) ) {
				return 0;
			}
			$q      = function ( $name ) {
				return '`' . str_replace( '`', '``', $name ) . '`';
			};
			$t      = $q( $table );
			$select = implode( ', ', array_map( $q, array_merge( $pk, $text ) ) );
			$likes  = array();
			foreach ( $text as $col ) {
				foreach ( $this->searches() as $search ) {
					$likes[] = $q( $col ) . " LIKE '%" . $db->real_escape_string( addcslashes( $search, '%_\\' ) ) . "%'";
				}
			}
			$where_match = '(' . implode( ' OR ', $likes ) . ')';
			$changed     = 0;
			$batch       = 500;

			if ( 1 === count( $pk ) ) {
				// Keyset pagination over matching rows only.
				$key  = $pk[0];
				$last = null;
				do {
					$sql = "SELECT {$select} FROM {$t} WHERE {$where_match}";
					if ( null !== $last ) {
						$sql .= ' AND ' . $q( $key ) . " > '" . $db->real_escape_string( $last ) . "'";
					}
					$sql   .= ' ORDER BY ' . $q( $key ) . " LIMIT {$batch}";
					$result = $db->query( $sql );
					if ( ! $result ) {
						throw new RuntimeException( esc_html( 'Search-replace failed on ' . $table . ': ' . $db->error ) );
					}
					$rows = $result->fetch_all( MYSQLI_ASSOC );
					$result->free();
					foreach ( $rows as $row ) {
						$last     = $row[ $key ];
						$changed += $this->update_row( $db, $t, $pk, $text, $row, $q );
					}
					$fetched = count( $rows );
				} while ( $fetched === $batch );
				return $changed;
			}

			// Composite key: page through all rows (the set does not shift).
			$offset = 0;
			do {
				$order  = implode( ', ', array_map( $q, $pk ) );
				$result = $db->query( "SELECT {$select} FROM {$t} ORDER BY {$order} LIMIT {$offset}, {$batch}" );
				if ( ! $result ) {
					throw new RuntimeException( esc_html( 'Search-replace failed on ' . $table . ': ' . $db->error ) );
				}
				$rows = $result->fetch_all( MYSQLI_ASSOC );
				$result->free();
				foreach ( $rows as $row ) {
					$changed += $this->update_row( $db, $t, $pk, $text, $row, $q );
				}
				$offset += $batch;
				$fetched = count( $rows );
			} while ( $fetched === $batch );
			return $changed;
		}

		/**
		 * Updates one row if any text column changed.
		 *
		 * @param mysqli   $db   Connection.
		 * @param string   $t    Quoted table.
		 * @param string[] $pk   Key columns.
		 * @param string[] $text Text columns.
		 * @param array    $row  Row.
		 * @param callable $q    Identifier quoter.
		 * @return int 1 if changed.
		 * @throws RuntimeException On failure.
		 */
		private function update_row( mysqli $db, $t, array $pk, array $text, array $row, $q ) {
			$sets = array();
			foreach ( $text as $col ) {
				if ( null === $row[ $col ] ) {
					continue;
				}
				$new = $this->replace( $row[ $col ] );
				if ( $new !== $row[ $col ] ) {
					$sets[] = $q( $col ) . " = '" . $db->real_escape_string( $new ) . "'";
				}
			}
			if ( empty( $sets ) ) {
				return 0;
			}
			$where = array();
			foreach ( $pk as $col ) {
				$where[] = $q( $col ) . " = '" . $db->real_escape_string( (string) $row[ $col ] ) . "'";
			}
			if ( ! $db->query( "UPDATE {$t} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $where ) ) ) {
				throw new RuntimeException( esc_html( 'Update failed: ' . $db->error ) );
			}
			++$this->changes;
			return 1;
		}
	}

endif;
