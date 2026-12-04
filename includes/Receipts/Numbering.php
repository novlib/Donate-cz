<?php
/**
 * Receipt number format.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Builds numbers from the configured pattern. Tokens: {YYYY} or {YY}
 * (year of issue) and {N…} (sequence padded to the number of N, e.g.
 * {NNNN} = 0007). The year and the sequence are required, so a number
 * never repeats across years. Test receipts get the "TEST-" prefix.
 */
final class Numbering {

	public const DEFAULT_PATTERN = 'DAR-{YYYY}-{NNNN}';

	/**
	 * Allowed characters outside the tokens.
	 */
	private const LITERAL = '/^[A-Za-z0-9\/._-]*$/D';

	/**
	 * Whether a pattern is usable.
	 *
	 * @param string $pattern Pattern.
	 */
	public static function valid( string $pattern ): bool {
		if ( strlen( $pattern ) > 40 || 1 !== preg_match( '/\{YY(?:YY)?\}/', $pattern ) || 1 !== preg_match_all( '/\{N{1,10}\}/', $pattern ) ) {
			return false;
		}
		$literal = (string) preg_replace( '/\{YYYY\}|\{YY\}|\{N{1,10}\}/', '', $pattern );
		return 1 === preg_match( self::LITERAL, $literal );
	}

	/**
	 * A number.
	 *
	 * @param string $pattern  Pattern (an invalid one falls back to the default).
	 * @param int    $year     Year of issue.
	 * @param int    $sequence Sequence from 1.
	 * @param Mode   $mode     Test numbers are prefixed.
	 */
	public static function format( string $pattern, int $year, int $sequence, Mode $mode ): string {
		$pattern = self::valid( $pattern ) ? $pattern : self::DEFAULT_PATTERN;
		$number  = (string) preg_replace_callback(
			'/\{YYYY\}|\{YY\}|\{(N{1,10})\}/',
			static function ( array $m ) use ( $year, $sequence ): string {
				if ( '{YYYY}' === $m[0] ) {
					return sprintf( '%04d', $year );
				}
				if ( '{YY}' === $m[0] ) {
					return sprintf( '%02d', $year % 100 );
				}
				return str_pad( (string) $sequence, strlen( $m[1] ), '0', STR_PAD_LEFT );
			},
			$pattern
		);
		return Mode::Test === $mode ? 'TEST-' . $number : $number;
	}
}
