<?php
/**
 * UUID v4 helper.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Public identifiers (spec 23.4): random UUID v4 from random_bytes().
 */
final class Uuid {

	private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	/**
	 * New random UUID v4 (lower case).
	 */
	public static function v4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Whether a value is a lower-case UUID v4.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_valid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PATTERN, $value );
	}
}
