<?php
/**
 * Accent color of the plugin screens from the user's admin color scheme.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The highlight color of the user's admin color scheme, darkened until white
 * text on it and the color on white reach WCAG AA (4.5:1).
 */
final class AdminAccent {

	public const FALLBACK = '#2271b1';

	/**
	 * Highlight colors of the core admin color schemes.
	 *
	 * @var array<string, string>
	 */
	public const SCHEMES = array(
		'fresh'     => '#2271b1',
		'light'     => '#04a4cc',
		'modern'    => '#3858e9',
		'blue'      => '#096484',
		'midnight'  => '#e14d43',
		'sunrise'   => '#dd823b',
		'ectoplasm' => '#a3b745',
		'ocean'     => '#9ebaa0',
		'coffee'    => '#c7a589',
	);

	/**
	 * Readable accent of a scheme. A scheme added by another plugin uses its
	 * third color, like the core schemes do.
	 *
	 * @param string       $scheme Scheme slug (user option admin_color).
	 * @param list<string> $colors Colors the scheme was registered with.
	 */
	public static function for_scheme( string $scheme, array $colors = array() ): string {
		$color = self::SCHEMES[ $scheme ] ?? ( $colors[2] ?? self::FALLBACK );
		return self::readable( $color );
	}

	/**
	 * The color, darkened in steps until its contrast with white is at least 4.5:1.
	 *
	 * @param string $hex Color #rrggbb or #rgb.
	 */
	public static function readable( string $hex ): string {
		$rgb = self::rgb( $hex );
		if ( null === $rgb ) {
			return self::FALLBACK;
		}
		while ( self::contrast_with_white( $rgb ) < 4.5 ) {
			$rgb = array_map( static fn( int $c ): int => (int) floor( $c * 0.92 ), $rgb );
		}
		return sprintf( '#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2] );
	}

	/**
	 * Contrast ratio of a color with white.
	 *
	 * @param array{0: int, 1: int, 2: int} $rgb Color.
	 */
	public static function contrast_with_white( array $rgb ): float {
		$linear    = array_map(
			static function ( int $c ): float {
				$s = $c / 255;
				return $s <= 0.03928 ? $s / 12.92 : ( ( $s + 0.055 ) / 1.055 ) ** 2.4;
			},
			$rgb
		);
		$luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
		return 1.05 / ( $luminance + 0.05 );
	}

	/**
	 * Parses #rrggbb or #rgb.
	 *
	 * @param string $hex Color.
	 * @return array{0: int, 1: int, 2: int}|null
	 */
	public static function rgb( string $hex ): ?array {
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/Di', $hex, $m ) ) {
			$hex = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		if ( 1 !== preg_match( '/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/Di', $hex, $m ) ) {
			return null;
		}
		return array( (int) hexdec( $m[1] ), (int) hexdec( $m[2] ), (int) hexdec( $m[3] ) );
	}
}
