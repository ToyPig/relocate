<?php
/**
 * Edits the settings in a wp-config.php file with PHP's own tokenizer (no WordPress).
 *
 * Finds every declaration of a setting, whether it is written with define()
 * or const and whatever its value is (a string, a getenv() call, any other
 * expression), and replaces its value, so no old value is left behind.
 *
 * Embedded in the standalone installer.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit; // Stripped from the generated installer.

if ( ! class_exists( 'Relocate_Config_File' ) ) :

	/**
	 * A wp-config.php being edited.
	 */
	class Relocate_Config_File {

		/**
		 * The file's PHP code.
		 *
		 * @var string
		 */
		private $code;

		/**
		 * Starts from the given code.
		 *
		 * @param string $code Contents of wp-config.php.
		 */
		public function __construct( $code ) {
			$this->code = (string) $code;
		}

		/**
		 * The edited code.
		 *
		 * @return string
		 */
		public function code() {
			return $this->code;
		}

		/**
		 * Whether the code is valid PHP.
		 *
		 * @return bool
		 */
		public function is_valid() {
			try {
				token_get_all( $this->code, TOKEN_PARSE );
				return true;
			} catch ( ParseError $e ) {
				return false;
			}
		}

		/**
		 * PHP code for a plain value.
		 *
		 * @param mixed $value String, int or bool.
		 * @return string
		 */
		public static function literal( $value ) {
			if ( is_bool( $value ) ) {
				return $value ? 'true' : 'false';
			}
			if ( is_int( $value ) ) {
				return (string) $value;
			}
			return "'" . addcslashes( (string) $value, "\\'" ) . "'";
		}

		/**
		 * Whether a setting is declared with define() or const.
		 *
		 * @param string $name Constant name.
		 * @return bool
		 */
		public function has( $name ) {
			return (bool) $this->declarations( $name );
		}

		/**
		 * Gives a setting a new value in every place it is declared.
		 *
		 * @param string $name  Constant name.
		 * @param mixed  $value String, int or bool.
		 * @param string $add   Where to add it if it is not declared: '' (do not add), 'end' (before "That's all, stop editing") or 'top' (first, so it wins over any file wp-config.php loads).
		 * @return int How many declarations were changed (or 1 if it was added).
		 */
		public function set( $name, $value, $add = '' ) {
			$found = $this->declarations( $name );
			if ( $found ) {
				$edits = array();
				foreach ( $found as $d ) {
					$edits[] = array( $d['value'][0], $d['value'][1], ' ' . self::literal( $value ) . ' ' );
				}
				$this->apply( $edits );
				return count( $found );
			}
			if ( '' === $add ) {
				return 0;
			}
			$this->add( "define( '{$name}', " . self::literal( $value ) . ' );', $add );
			return 1;
		}

		/**
		 * Turns off every declaration of a setting.
		 *
		 * @param string $name Constant name.
		 * @return int How many declarations were turned off.
		 */
		public function remove( $name ) {
			$found = $this->declarations( $name );
			$edits = array();
			foreach ( $found as $d ) {
				// define() may sit inside an expression ("defined( 'X' ) || define( ... )"),
				// so it becomes "true"; a const declaration is taken out of its statement.
				$edits[] = array( $d['whole'][0], $d['whole'][1], 'define' === $d['kind'] ? "true /* {$name} turned off by the Relocate installer */" : "/* {$name} turned off by the Relocate installer */" );
			}
			$this->apply( $edits );
			return count( $found );
		}

		/**
		 * Gives a global variable such as $table_prefix a new value wherever it is assigned.
		 *
		 * @param string $variable Variable name without the $.
		 * @param mixed  $value    String, int or bool.
		 * @return int How many assignments were changed (or 1 if it was added).
		 */
		public function set_variable( $variable, $value ) {
			$tokens = token_get_all( $this->code );
			$count  = count( $tokens );
			$edits  = array();
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_VARIABLE !== $tokens[ $i ][0] || '$' . $variable !== $tokens[ $i ][1] ) {
					continue;
				}
				$equals = self::next_code( $tokens, $i + 1 );
				if ( null === $equals || '=' !== $tokens[ $equals ] ) {
					continue;
				}
				$end = self::value_end( $tokens, $equals + 1, array( ';' ) );
				if ( null !== $end ) {
					$edits[] = array( $equals + 1, $end, ' ' . self::literal( $value ) );
				}
			}
			if ( $edits ) {
				$this->apply( $edits, $tokens );
				return count( $edits );
			}
			$this->add( '$' . $variable . ' = ' . self::literal( $value ) . ';', 'end' );
			return 1;
		}

		/**
		 * Adds a line of code.
		 *
		 * @param string $line  The code.
		 * @param string $where 'top' or 'end'.
		 */
		private function add( $line, $where ) {
			if ( 'end' === $where ) {
				$code = preg_replace_callback(
					'/(\/\*\s*That\'s all, stop editing!.*?\*\/)/s',
					function ( $m ) use ( $line ) {
						return $line . "\n\n" . $m[1];
					},
					$this->code,
					1,
					$done
				);
				if ( $done ) {
					$this->code = $code;
					return;
				}
				$code = preg_replace_callback(
					'/^[^\S\n]*require(?:_once)?\b[^;\n]*wp-settings\.php[^;\n]*;/m',
					function ( $m ) use ( $line ) {
						return $line . "\n\n" . $m[0];
					},
					$this->code,
					1,
					$done
				);
				if ( $done ) {
					$this->code = $code;
					return;
				}
			}
			$code       = preg_replace( '/^<\?php\b\s*/', "<?php\n{$line}\n", $this->code, 1, $done );
			$this->code = $done ? $code : "<?php\n{$line}\n?>" . $this->code;
		}

		/**
		 * Every declaration of a constant.
		 *
		 * @param string $name Constant name.
		 * @return array[] Each with kind (define or const), value (token range of the value) and whole (token range of the declaration).
		 */
		private function declarations( $name ) {
			$tokens = token_get_all( $this->code );
			$count  = count( $tokens );
			$found  = array();
			$const  = null; // Index of the "const" keyword of the statement we are in.
			for ( $i = 0; $i < $count; $i++ ) {
				$token = $tokens[ $i ];
				if ( ';' === $token ) {
					$const = null;
					continue;
				}
				if ( ! is_array( $token ) ) {
					continue;
				}
				if ( T_CONST === $token[0] ) {
					$const = $i;
					continue;
				}

				// A const statement, which can declare several names.
				if ( null !== $const && T_STRING === $token[0] && $name === $token[1] ) {
					$prev = self::prev_code( $tokens, $i - 1 );
					if ( $prev !== $const && ',' !== $tokens[ $prev ] ) {
						continue;
					}
					$equals = self::next_code( $tokens, $i + 1 );
					if ( null === $equals || '=' !== $tokens[ $equals ] ) {
						continue;
					}
					$end = self::value_end( $tokens, $equals + 1, array( ';', ',' ) );
					if ( null === $end ) {
						continue;
					}
					if ( $prev === $const && ';' === $tokens[ $end ] ) {
						$whole = array( $const, $end + 1 ); // The whole statement.
					} elseif ( ',' === $tokens[ $end ] ) {
						$whole = array( $i, $end + 1 ); // "NAME = value," (keeps "const" for the rest).
					} else {
						$whole = array( $prev, $end ); // ", NAME = value" at the end.
					}
					$found[] = array(
						'kind'  => 'const',
						'value' => array( $equals + 1, $end ),
						'whole' => $whole,
					);
					continue;
				}

				// A call to the define() function.
				if ( in_array( $token[0], self::name_tokens(), true ) && 'define' === strtolower( ltrim( $token[1], '\\' ) ) ) {
					$start = $i;
					$prev  = self::prev_code( $tokens, $i - 1 );
					if ( null !== $prev && is_array( $tokens[ $prev ] ) ) {
						if ( in_array( $tokens[ $prev ][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) || ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) && T_NULLSAFE_OBJECT_OPERATOR === $tokens[ $prev ][0] ) ) {
							continue; // A method or a function declaration, not the define() function.
						}
						if ( T_NS_SEPARATOR === $tokens[ $prev ][0] ) {
							$start = $prev; // PHP 7 splits "\define" in two.
						}
					}
					$open = self::next_code( $tokens, $i + 1 );
					if ( null === $open || '(' !== $tokens[ $open ] ) {
						continue;
					}
					$arg = self::next_code( $tokens, $open + 1 );
					if ( null === $arg || ! is_array( $tokens[ $arg ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $arg ][0] || substr( $tokens[ $arg ][1], 1, -1 ) !== $name ) {
						continue;
					}
					$comma = self::next_code( $tokens, $arg + 1 );
					if ( null === $comma || ',' !== $tokens[ $comma ] ) {
						continue;
					}
					$end   = self::value_end( $tokens, $comma + 1, array( ')', ',' ) );
					$close = null === $end ? null : self::value_end( $tokens, $end, array( ')' ) );
					if ( null === $close ) {
						continue;
					}
					$found[] = array(
						'kind'  => 'define',
						'value' => array( $comma + 1, $end ),
						'whole' => array( $start, $close + 1 ),
					);
				}
			}
			$this->tokens = $tokens;
			return $found;
		}

		/**
		 * Tokens of the last scan.
		 *
		 * @var array
		 */
		private $tokens = array();

		/**
		 * Replaces token ranges.
		 *
		 * @param array      $edits  Each [from, to, text]: tokens from..to-1 become text.
		 * @param array|null $tokens Tokens the ranges refer to (the last scan by default).
		 */
		private function apply( array $edits, $tokens = null ) {
			if ( ! $edits ) {
				return;
			}
			$tokens = null === $tokens ? $this->tokens : $tokens;
			usort(
				$edits,
				function ( $a, $b ) {
					return $a[0] - $b[0];
				}
			);
			$out  = '';
			$next = 0;
			foreach ( $edits as $edit ) {
				list( $from, $to, $text ) = $edit;
				if ( $from < $next ) {
					continue; // Overlaps an earlier edit.
				}
				for ( $k = $next; $k < $from; $k++ ) {
					$out .= is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
				}
				$out .= $text;
				$next = $to;
			}
			$count = count( $tokens );
			for ( $k = $next; $k < $count; $k++ ) {
				$out .= is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
			}
			$this->code = $out;
		}

		/**
		 * Token types that can hold a function name such as define or \define.
		 *
		 * @return int[]
		 */
		private static function name_tokens() {
			$types = array( T_STRING );
			if ( defined( 'T_NAME_FULLY_QUALIFIED' ) ) {
				$types[] = T_NAME_FULLY_QUALIFIED;
			}
			return $types;
		}

		/**
		 * Whether a token is whitespace or a comment.
		 *
		 * @param mixed $token Token.
		 * @return bool
		 */
		private static function is_blank( $token ) {
			return is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
		}

		/**
		 * Index of the next token that is not whitespace or a comment.
		 *
		 * @param array $tokens Tokens.
		 * @param int   $i      Start.
		 * @return int|null
		 */
		private static function next_code( array $tokens, $i ) {
			$count = count( $tokens );
			for ( ; $i < $count; $i++ ) {
				if ( ! self::is_blank( $tokens[ $i ] ) ) {
					return $i;
				}
			}
			return null;
		}

		/**
		 * Index of the previous token that is not whitespace or a comment.
		 *
		 * @param array $tokens Tokens.
		 * @param int   $i      Start.
		 * @return int|null
		 */
		private static function prev_code( array $tokens, $i ) {
			for ( ; $i >= 0; $i-- ) {
				if ( ! self::is_blank( $tokens[ $i ] ) ) {
					return $i;
				}
			}
			return null;
		}

		/**
		 * Index of the token that ends a value: the first of the stop characters
		 * outside any brackets.
		 *
		 * @param array    $tokens Tokens.
		 * @param int      $i      Start of the value.
		 * @param string[] $stops  Characters that end the value.
		 * @return int|null
		 */
		private static function value_end( array $tokens, $i, array $stops ) {
			$depth = 0;
			$count = count( $tokens );
			for ( ; $i < $count; $i++ ) {
				$t = is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
				if ( 0 === $depth && in_array( $t, $stops, true ) ) {
					return $i;
				}
				if ( in_array( $t, array( '(', '[', '{', '${' ), true ) || ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
					++$depth;
				} elseif ( in_array( $t, array( ')', ']', '}' ), true ) ) {
					--$depth;
					if ( $depth < 0 ) {
						return null;
					}
				}
			}
			return null;
		}
	}

endif;
