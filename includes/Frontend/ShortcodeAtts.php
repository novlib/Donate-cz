<?php
/**
 * Tolerant shortcode attribute parsing.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Builders and editors often turn straight quotes into typographic ones
 * (id=“12”), which WordPress then splits into broken positional attributes.
 * This class glues such attributes back together (spec 12.3 point 6) and
 * validates every value against a whitelist.
 */
final class ShortcodeAtts {

	private const QUOTES = array( '“', '”', '„', '‟', '″', '«', '»', '‘', '’', '‚', '′', '&#8220;', '&#8221;', '&#8222;', '&#8216;', '&#8217;', '&quot;', '&#039;', '&#39;' );

	/**
	 * Repairs attributes as WordPress parsed them.
	 *
	 * @param mixed $atts Attributes from the shortcode callback ('' when none).
	 * @return array<string, string> Lower-case keys, string values.
	 */
	public static function repair( mixed $atts ): array {
		if ( ! is_array( $atts ) ) {
			return array();
		}
		$pieces = array();
		foreach ( $atts as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			// Keyed values are complete: drop any quotes. Positional pieces keep theirs, they are glued back below.
			$pieces[] = is_int( $key ) ? (string) $value : $key . '="' . trim( str_replace( array_merge( self::QUOTES, array( '"' ) ), '', (string) $value ) ) . '"';
		}
		$raw = str_replace( self::QUOTES, '"', implode( ' ', $pieces ) );

		$out = array();
		if ( preg_match_all( '/([a-zA-Z_][\w-]*)\s*=\s*(?:"([^"]*)"|(\S+))/u', $raw, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$value                      = $m[3] ?? $m[2]; // Unmatched trailing groups are omitted.
				$out[ strtolower( $m[1] ) ] = trim( str_replace( '"', '', $value ) );
			}
		}
		return $out;
	}

	/**
	 * Boolean attribute.
	 *
	 * @param array<string, string> $atts     Attributes.
	 * @param string                $key      Key.
	 * @param bool                  $fallback Default.
	 */
	public static function bool( array $atts, string $key, bool $fallback ): bool {
		if ( ! isset( $atts[ $key ] ) || '' === $atts[ $key ] ) {
			return $fallback;
		}
		return in_array( strtolower( $atts[ $key ] ), array( '1', 'true', 'yes', 'on', 'ano' ), true );
	}

	/**
	 * Enumerated attribute.
	 *
	 * @param array<string, string> $atts     Attributes.
	 * @param string                $key      Key.
	 * @param list<string>          $allowed  Allowed values.
	 * @param string                $fallback Default.
	 */
	public static function enum( array $atts, string $key, array $allowed, string $fallback ): string {
		$value = strtolower( $atts[ $key ] ?? '' );
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Positive integer attribute.
	 *
	 * @param array<string, string> $atts Attributes.
	 * @param string                $key  Key.
	 */
	public static function int( array $atts, string $key ): int {
		$value = $atts[ $key ] ?? '';
		return ctype_digit( $value ) && strlen( $value ) <= 12 ? (int) $value : 0;
	}

	/**
	 * Space separated CSS classes (only safe characters).
	 *
	 * @param array<string, string> $atts Attributes.
	 */
	public static function classes( array $atts ): string {
		$classes = array();
		foreach ( (array) preg_split( '/\s+/', $atts['class'] ?? '', -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
			if ( 1 === preg_match( '/^-?[_a-zA-Z][_a-zA-Z0-9-]{0,63}$/D', $class ) ) {
				$classes[] = $class;
			}
		}
		return implode( ' ', array_slice( $classes, 0, 10 ) );
	}

	/**
	 * Comma separated list of allowed tokens.
	 *
	 * @param array<string, string> $atts    Attributes.
	 * @param string                $key     Key.
	 * @param list<string>          $allowed Allowed tokens.
	 * @return list<string>
	 */
	public static function list( array $atts, string $key, array $allowed ): array {
		$out = array();
		foreach ( explode( ',', strtolower( $atts[ $key ] ?? '' ) ) as $token ) {
			$token = trim( $token );
			if ( in_array( $token, $allowed, true ) && ! in_array( $token, $out, true ) ) {
				$out[] = $token;
			}
		}
		return $out;
	}

	/**
	 * Short plain text attribute.
	 *
	 * @param array<string, string> $atts Attributes.
	 * @param string                $key  Key.
	 * @param int                   $max  Maximum characters.
	 */
	public static function text( array $atts, string $key, int $max = 80 ): string {
		return mb_substr( trim( wp_strip_all_tags( $atts[ $key ] ?? '' ) ), 0, $max );
	}
}
