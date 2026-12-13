<?php
/**
 * Licence check of add-ons (prepared, not enforced).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Addons;

defined( 'ABSPATH' ) || exit;

/**
 * Where the licence client (docs/LICENSING.md, phases L2–L3) will plug in.
 * Today every add-on is free and this gate says so. A licence will only
 * ever decide whether updates are offered: a gateway, a form or receiving
 * donations is never switched off because of a licence.
 */
final class LicenseGate {

	public const FREE    = 'free';
	public const VALID   = 'valid';
	public const EXPIRED = 'expired';
	public const MISSING = 'missing';

	/**
	 * Licence state of an add-on.
	 *
	 * @param string $slug Add-on slug.
	 */
	public static function status( string $slug ): string {
		$addon  = AddonCatalog::get( $slug );
		$status = null === $addon || 'free' === $addon['license'] ? self::FREE : self::MISSING;
		/**
		 * Filters the licence state of an add-on (for the future licence client).
		 *
		 * @param string $status free, valid, expired or missing.
		 * @param string $slug   Add-on slug.
		 */
		$status = apply_filters( 'dcz_addon_license_status', $status, $slug );
		return in_array( $status, array( self::FREE, self::VALID, self::EXPIRED, self::MISSING ), true ) ? $status : self::MISSING;
	}

	/**
	 * Whether updates of an add-on may be offered.
	 *
	 * @param string $slug Add-on slug.
	 */
	public static function updates_allowed( string $slug ): bool {
		return in_array( self::status( $slug ), array( self::FREE, self::VALID ), true );
	}
}
