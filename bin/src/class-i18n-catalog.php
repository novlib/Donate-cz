<?php
/**
 * Translation catalog tools: string extraction, .po parsing, .mo compiling.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Dev;

/**
 * Keeps languages/donate-cz-cs_CZ.po complete without WP-CLI or gettext.
 *
 * CI additionally runs "wp i18n make-pot", the reference extractor.
 */
final class I18n_Catalog {

	public const DOMAIN = 'donate-cz';

	/**
	 * Translation functions: name => [argument positions of single, plural, context].
	 */
	private const FUNCTIONS = array(
		'__'         => array( 0, null, null ),
		'_e'         => array( 0, null, null ),
		'esc_html__' => array( 0, null, null ),
		'esc_html_e' => array( 0, null, null ),
		'esc_attr__' => array( 0, null, null ),
		'esc_attr_e' => array( 0, null, null ),
		'_x'         => array( 0, null, 1 ),
		'_ex'        => array( 0, null, 1 ),
		'esc_html_x' => array( 0, null, 1 ),
		'esc_attr_x' => array( 0, null, 1 ),
		'_n'         => array( 0, 1, null ),
		'_nx'        => array( 0, 1, 3 ),
	);

	/**
	 * Extracts translatable strings of the plugin's text domain.
	 *
	 * @param list<string> $files PHP files.
	 * @param string       $base  Path prefix removed from references.
	 * @return array<string, array{msgid: string, plural: ?string, context: ?string, refs: list<string>}> Keyed by catalog key.
	 */
	public static function extract( array $files, string $base = '' ): array {
		$found = array();
		foreach ( $files as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $file ) );
			$count  = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				$t = $tokens[ $i ];
				if ( ! is_array( $t ) || T_STRING !== $t[0] || ! isset( self::FUNCTIONS[ $t[1] ] ) ) {
					continue;
				}
				$prev = self::previous_significant( $tokens, $i );
				if ( is_array( $prev ) && in_array( $prev[0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
					continue;
				}
				$args = self::string_arguments( $tokens, $i + 1 );
				if ( null === $args ) {
					continue;
				}
				list( $single_pos, $plural_pos, $context_pos ) = self::FUNCTIONS[ $t[1] ];
				$domain_pos                                    = 1 + ( null === $plural_pos ? 0 : 2 ) + ( null === $context_pos ? 0 : 1 );
				if ( ( $args[ $domain_pos ] ?? null ) !== self::DOMAIN || ! is_string( $args[ $single_pos ] ?? null ) ) {
					continue;
				}
				$entry                   = array(
					'msgid'   => $args[ $single_pos ],
					'plural'  => null === $plural_pos ? null : ( is_string( $args[ $plural_pos ] ?? null ) ? $args[ $plural_pos ] : null ),
					'context' => null === $context_pos ? null : ( is_string( $args[ $context_pos ] ?? null ) ? $args[ $context_pos ] : null ),
					'refs'    => array(),
				);
				$key                     = self::key( $entry['msgid'], $entry['context'] );
				$found[ $key ]         ??= $entry;
				$found[ $key ]['refs'][] = ltrim( str_replace( array( '\\', $base ), array( '/', '' ), $file ), '/' ) . ':' . $t[2];
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * Parses a .po file.
	 *
	 * @param string $content File content.
	 * @return array<string, array{msgid: string, plural: ?string, context: ?string, msgstr: list<string>}> Keyed by catalog key; the header has key "".
	 */
	public static function parse_po( string $content ): array {
		$entries = array();
		$current = self::blank();
		$field   = null;
		$index   = 0;

		$flush = static function () use ( &$entries, &$current ): void {
			if ( null !== $current['msgid'] ) {
				$entries[ self::key( $current['msgid'], $current['context'] ) ] = array(
					'msgid'   => $current['msgid'],
					'plural'  => $current['plural'],
					'context' => $current['context'],
					'msgstr'  => array_values( $current['msgstr'] ),
				);
			}
			$current = self::blank();
		};

		$lines = preg_split( '/\R/', $content );
		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				$flush();
				$field = null;
				continue;
			}
			if ( str_starts_with( $line, '#' ) ) {
				continue;
			}
			if ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+"(.*)"$/', $line, $m ) ) {
				// A new entry starts without a blank line in between.
				if ( ( 'msgctxt' === $m[1] || 'msgid' === $m[1] ) && null !== $current['msgid'] ) {
					$flush();
				}
				$field = $m[1];
				$index = '' === $m[2] ? 0 : (int) $m[2];
				self::append( $current, $field, $index, self::unescape( $m[3] ) );
				continue;
			}
			if ( null !== $field && preg_match( '/^"(.*)"$/', $line, $m ) ) {
				self::append( $current, $field, $index, self::unescape( $m[1] ) );
			}
		}
		$flush();
		return $entries;
	}

	/**
	 * Compiles parsed entries to a little-endian .mo file.
	 *
	 * @param array<string, array{msgid: string, plural: ?string, context: ?string, msgstr: list<string>}> $entries Parsed .po.
	 */
	public static function compile_mo( array $entries ): string {
		$pairs = array();
		foreach ( $entries as $entry ) {
			$translations = array_filter( $entry['msgstr'], static fn( string $s ): bool => '' !== $s );
			if ( array() === $translations && '' !== $entry['msgid'] ) {
				continue;
			}
			$original = ( null === $entry['context'] ? '' : $entry['context'] . "\x04" ) . $entry['msgid'];
			if ( null !== $entry['plural'] ) {
				$original .= "\0" . $entry['plural'];
			}
			$pairs[ $original ] = implode( "\0", $entry['msgstr'] );
		}
		ksort( $pairs, SORT_STRING );

		$count     = count( $pairs );
		$orig_off  = 28;
		$trans_off = $orig_off + 8 * $count;
		$data_off  = $trans_off + 8 * $count;

		$orig_table  = '';
		$trans_table = '';
		$data        = '';
		foreach ( array_keys( $pairs ) as $original ) {
			$orig_table .= pack( 'VV', strlen( (string) $original ), $data_off + strlen( $data ) );
			$data       .= $original . "\0";
		}
		foreach ( $pairs as $translation ) {
			$trans_table .= pack( 'VV', strlen( $translation ), $data_off + strlen( $data ) );
			$data        .= $translation . "\0";
		}

		return pack( 'VVVVVVV', 0x950412de, 0, $count, $orig_off, $trans_off, 0, 0 ) . $orig_table . $trans_table . $data;
	}

	/**
	 * Catalog key: context + EOT + msgid (as in .mo files).
	 *
	 * @param string      $msgid   Original.
	 * @param string|null $context Context.
	 */
	public static function key( string $msgid, ?string $context ): string {
		return ( null === $context ? '' : $context . "\x04" ) . $msgid;
	}

	/**
	 * Empty entry while parsing.
	 *
	 * @return array{msgid: ?string, plural: ?string, context: ?string, msgstr: array<int, string>}
	 */
	private static function blank(): array {
		return array(
			'msgid'   => null,
			'plural'  => null,
			'context' => null,
			'msgstr'  => array(),
		);
	}

	/**
	 * Appends text to a field of the entry being parsed.
	 *
	 * @param array{msgid: ?string, plural: ?string, context: ?string, msgstr: array<int, string>} $entry Entry.
	 * @param string                                                                               $field Field.
	 * @param int                                                                                  $index Plural index.
	 * @param string                                                                               $text  Text.
	 */
	private static function append( array &$entry, string $field, int $index, string $text ): void {
		switch ( $field ) {
			case 'msgctxt':
				$entry['context'] = ( $entry['context'] ?? '' ) . $text;
				break;
			case 'msgid':
				$entry['msgid'] = ( $entry['msgid'] ?? '' ) . $text;
				break;
			case 'msgid_plural':
				$entry['plural'] = ( $entry['plural'] ?? '' ) . $text;
				break;
			default:
				$entry['msgstr'][ $index ] = ( $entry['msgstr'][ $index ] ?? '' ) . $text;
		}
	}

	/**
	 * Unescapes a .po string.
	 *
	 * @param string $text Escaped text.
	 */
	private static function unescape( string $text ): string {
		return stripcslashes( $text );
	}

	/**
	 * Previous non-whitespace token.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $i      Current index.
	 * @return mixed
	 */
	private static function previous_significant( array $tokens, int $i ): mixed {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_NS_SEPARATOR ), true ) ) {
				continue;
			}
			return $tokens[ $j ];
		}
		return null;
	}

	/**
	 * Reads call arguments that are plain string literals (null for others).
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $start  Index after the function name.
	 * @return list<?string>|null Null when no argument list follows.
	 */
	private static function string_arguments( array $tokens, int $start ): ?array {
		$count = count( $tokens );
		$i     = $start;
		while ( $i < $count && is_array( $tokens[ $i ] ) && T_WHITESPACE === $tokens[ $i ][0] ) {
			++$i;
		}
		if ( ( $tokens[ $i ] ?? null ) !== '(' ) {
			return null;
		}
		$args    = array();
		$current = array();
		$depth   = 0;
		for ( ++$i; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( '(' === $t || '[' === $t ) {
				++$depth;
			} elseif ( ( ')' === $t || ']' === $t ) && $depth > 0 ) {
				--$depth;
			} elseif ( ')' === $t || ( ',' === $t && 0 === $depth ) ) {
				$args[]  = self::literal( $current );
				$current = array();
				if ( ')' === $t ) {
					return $args;
				}
				continue;
			}
			if ( ! ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT ), true ) ) ) {
				$current[] = $t;
			}
		}
		return $args;
	}

	/**
	 * Value of a single string literal token sequence.
	 *
	 * @param list<mixed> $tokens Argument tokens.
	 */
	private static function literal( array $tokens ): ?string {
		if ( 1 !== count( $tokens ) || ! is_array( $tokens[0] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[0][0] ) {
			return null;
		}
		$raw = $tokens[0][1];
		if ( "'" === $raw[0] ) {
			return str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $raw, 1, -1 ) );
		}
		return stripcslashes( substr( $raw, 1, -1 ) );
	}
}
