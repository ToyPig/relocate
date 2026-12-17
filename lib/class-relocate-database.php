<?php
/**
 * Database dump, import and table helpers (mysqli only, no WordPress).
 *
 * Also embedded in the standalone installer.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit; // Stripped from the generated installer.

if ( ! class_exists( 'Relocate_Database' ) ) :

	/**
	 * Dumps tables to a SQL file and imports such a file.
	 *
	 * Dump format: one statement per line except CREATE TABLE, every
	 * statement ends with ";\n". Values never contain raw newlines because
	 * they are escaped, so a line ending in ";" always closes a statement.
	 */
	class Relocate_Database {

		/**
		 * Connection.
		 *
		 * @var mysqli
		 */
		private $db;

		/**
		 * Constructor.
		 *
		 * @param mysqli $db Connection.
		 */
		public function __construct( mysqli $db ) {
			$this->db = $db;
		}

		/**
		 * Quotes an identifier.
		 *
		 * @param string $name Name.
		 * @return string
		 */
		public static function ident( $name ) {
			return '`' . str_replace( '`', '``', $name ) . '`';
		}

		/**
		 * Lists base tables starting with a prefix.
		 *
		 * @param string $prefix Table prefix.
		 * @return string[]
		 */
		public function tables( $prefix ) {
			$like   = $this->db->real_escape_string( addcslashes( $prefix, '%_\\' ) ) . '%';
			$result = $this->db->query( "SHOW FULL TABLES LIKE '{$like}'" );
			$tables = array();
			if ( $result ) {
				while ( $row = $result->fetch_row() ) {
					if ( 'BASE TABLE' === strtoupper( $row[1] ) ) {
						$tables[] = $row[0];
					}
				}
				$result->free();
			}
			return $tables;
		}

		/**
		 * Writes a dump of the given tables.
		 *
		 * @param string   $file   Target file.
		 * @param string[]             $tables Tables.
		 * @param array<string,string> $where  Optional table => SQL condition for the rows to keep (built by the caller, never from input).
		 * @return array<string,int> Rows per table.
		 * @throws RuntimeException On failure.
		 */
		public function dump( $file, array $tables, array $where = array() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$fh = fopen( $file, 'wb' );
			if ( ! $fh ) {
				throw new RuntimeException( esc_html( 'Cannot write ' . $file ) );
			}
			$this->db->set_charset( 'utf8mb4' );

			$this->write( $fh, '-- Relocate database dump, ' . gmdate( 'c' ) . "\n" );
			$this->write( $fh, "SET NAMES utf8mb4;\n" );
			$this->write( $fh, "SET FOREIGN_KEY_CHECKS = 0;\n" );
			$this->write( $fh, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n" );

			$counts = array();
			foreach ( $tables as $table ) {
				$t      = self::ident( $table );
				$create = $this->db->query( "SHOW CREATE TABLE {$t}" );
				if ( ! $create ) {
					throw new RuntimeException( esc_html( 'Cannot read table ' . $table . ': ' . $this->db->error ) );
				}
				$row = $create->fetch_row();
				$create->free();

				$this->write( $fh, "\n-- Table {$table}\n" );
				$this->write( $fh, "DROP TABLE IF EXISTS {$t};\n" );
				$this->write( $fh, $row[1] . ";\n" );

				$counts[ $table ] = $this->dump_rows( $fh, $table, isset( $where[ $table ] ) ? $where[ $table ] : '' );
			}

			$this->write( $fh, "\nSET FOREIGN_KEY_CHECKS = 1;\n" );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $counts;
		}

		/**
		 * Writes INSERT statements for a table.
		 *
		 * @param resource $fh    File.
		 * @param string   $table Table.
		 * @param string   $where Optional SQL condition for the rows to keep.
		 * @return int Rows.
		 * @throws RuntimeException On failure.
		 */
		private function dump_rows( $fh, $table, $where = '' ) {
			$t      = self::ident( $table );
			$result = $this->db->query( "SELECT * FROM {$t}" . ( '' !== $where ? " WHERE {$where}" : '' ), MYSQLI_USE_RESULT );
			if ( ! $result ) {
				throw new RuntimeException( esc_html( 'Cannot read rows of ' . $table . ': ' . $this->db->error ) );
			}

			$binary = array();
			$cols   = array();
			foreach ( $result->fetch_fields() as $i => $field ) {
				$cols[]       = self::ident( $field->name );
				$is_blob      = in_array( $field->type, array( MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING ), true );
				$binary[ $i ] = $is_blob && 63 === (int) $field->charsetnr; // 63 = binary collation.
			}
			$head = "INSERT INTO {$t} (" . implode( ', ', $cols ) . ') VALUES ';

			$count  = 0;
			$values = array();
			$size   = 0;
			while ( $row = $result->fetch_row() ) {
				$out = array();
				foreach ( $row as $i => $value ) {
					if ( null === $value ) {
						$out[] = 'NULL';
					} elseif ( $binary[ $i ] ) {
						$out[] = '' === $value ? "''" : '0x' . bin2hex( $value );
					} else {
						$out[] = "'" . $this->db->real_escape_string( $value ) . "'";
					}
				}
				$tuple    = '(' . implode( ',', $out ) . ')';
				$values[] = $tuple;
				$size    += strlen( $tuple );
				++$count;
				if ( $size > 512000 || count( $values ) >= 200 ) {
					$this->write( $fh, $head . implode( ',', $values ) . ";\n" );
					$values = array();
					$size   = 0;
				}
			}
			if ( $values ) {
				$this->write( $fh, $head . implode( ',', $values ) . ";\n" );
			}
			$result->free();
			return $count;
		}

		/**
		 * Writes to a file or throws.
		 *
		 * @param resource $fh   File.
		 * @param string   $data Data.
		 * @throws RuntimeException On failure.
		 */
		private function write( $fh, $data ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === fwrite( $fh, $data ) ) {
				throw new RuntimeException( 'Write failed (disk full?)' );
			}
		}

		/**
		 * Imports a dump written by dump(), renaming the table prefix.
		 *
		 * @param string $file       Dump file.
		 * @param string $old_prefix Prefix used in the dump.
		 * @param string $new_prefix Prefix to create.
		 * @return int Statements run.
		 * @throws RuntimeException On failure.
		 */
		public function import( $file, $old_prefix, $new_prefix ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$fh = fopen( $file, 'rb' );
			if ( ! $fh ) {
				throw new RuntimeException( esc_html( 'Cannot read ' . $file ) );
			}
			$this->db->set_charset( 'utf8mb4' );
			$supports_0900 = $this->supports_collation( 'utf8mb4_0900_ai_ci' );

			$buffer = '';
			$count  = 0;
			while ( false !== ( $line = fgets( $fh ) ) ) {
				if ( '' === $buffer && ( 0 === strpos( $line, '-- ' ) || '' === trim( $line ) ) ) {
					continue;
				}
				$buffer .= $line;
				if ( ';' !== substr( rtrim( $line ), -1 ) ) {
					continue;
				}
				$sql    = $this->rewrite_statement( rtrim( $buffer ), $old_prefix, $new_prefix, $supports_0900 );
				$buffer = '';
				if ( ! $this->db->query( $sql ) ) {
					throw new RuntimeException( esc_html( 'SQL error: ' . $this->db->error . ' in: ' . substr( $sql, 0, 200 ) ) );
				}
				++$count;
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( '' !== trim( $buffer ) ) {
				throw new RuntimeException( 'The database file ends in the middle of a statement; the package may be damaged.' );
			}
			return $count;
		}

		/**
		 * Renames the prefix in a statement header and swaps collations the
		 * server does not have.
		 *
		 * @param string $sql           Statement.
		 * @param string $old           Old prefix.
		 * @param string $new           New prefix.
		 * @param bool   $supports_0900 Whether MySQL 8 collations exist.
		 * @return string
		 */
		private function rewrite_statement( $sql, $old, $new, $supports_0900 ) {
			if ( $old !== $new ) {
				$sql = preg_replace(
					'/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `' . preg_quote( $old, '/' ) . '/',
					'$1 `' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $new ),
					$sql,
					1
				);
			}
			if ( ! $supports_0900 && 0 === strpos( $sql, 'CREATE TABLE' ) ) {
				$sql = preg_replace( '/utf8mb4_0900_\w+/', 'utf8mb4_unicode_520_ci', $sql );
			}
			return $sql;
		}

		/**
		 * Whether the server knows a collation.
		 *
		 * @param string $collation Name.
		 * @return bool
		 */
		public function supports_collation( $collation ) {
			$result = $this->db->query( "SHOW COLLATION LIKE '" . $this->db->real_escape_string( $collation ) . "'" );
			$ok     = $result && $result->num_rows > 0;
			if ( $result ) {
				$result->free();
			}
			return $ok;
		}

		/**
		 * Drops tables.
		 *
		 * @param string[] $tables Tables.
		 * @throws RuntimeException On failure.
		 */
		public function drop( array $tables ) {
			if ( empty( $tables ) ) {
				return;
			}
			$this->db->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			foreach ( $tables as $table ) {
				if ( ! $this->db->query( 'DROP TABLE IF EXISTS ' . self::ident( $table ) ) ) {
					throw new RuntimeException( esc_html( 'Cannot drop ' . $table . ': ' . $this->db->error ) );
				}
			}
			$this->db->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		}

		/**
		 * Renames user meta keys and the roles option after a prefix change.
		 *
		 * @param string $old Old prefix.
		 * @param string $new New prefix.
		 */
		public function fix_prefix_keys( $old, $new ) {
			if ( $old === $new ) {
				return;
			}
			$len  = strlen( $old ) + 1;
			$like = $this->db->real_escape_string( addcslashes( $old, '%_\\' ) ) . '%';
			$n    = $this->db->real_escape_string( $new );
			$o    = $this->db->real_escape_string( $old );
			$um   = self::ident( $new . 'usermeta' );
			$op   = self::ident( $new . 'options' );
			$this->db->query( "UPDATE {$um} SET meta_key = CONCAT('{$n}', SUBSTRING(meta_key, {$len})) WHERE meta_key LIKE '{$like}'" );
			$this->db->query( "UPDATE {$op} SET option_name = '{$n}user_roles' WHERE option_name = '{$o}user_roles'" );
		}

		/**
		 * Reads one option straight from the options table.
		 *
		 * @param string $prefix Prefix.
		 * @param string $name   Option.
		 * @return string|null
		 */
		public function get_option( $prefix, $name ) {
			$result = $this->db->query( 'SELECT option_value FROM ' . self::ident( $prefix . 'options' ) . " WHERE option_name = '" . $this->db->real_escape_string( $name ) . "' LIMIT 1" );
			if ( ! $result ) {
				return null;
			}
			$row = $result->fetch_row();
			$result->free();
			return $row ? $row[0] : null;
		}

		/**
		 * Writes one option straight to the options table.
		 *
		 * @param string $prefix Prefix.
		 * @param string $name   Option.
		 * @param string $value  Value (already serialized if needed).
		 */
		public function set_option( $prefix, $name, $value ) {
			$t = self::ident( $prefix . 'options' );
			$n = $this->db->real_escape_string( $name );
			$v = $this->db->real_escape_string( $value );
			$this->db->query( "UPDATE {$t} SET option_value = '{$v}' WHERE option_name = '{$n}'" );
		}
	}

endif;
