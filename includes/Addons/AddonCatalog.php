<?php
/**
 * Official Donate CZ add-ons.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Addons;

defined( 'ABSPATH' ) || exit;

/**
 * The add-ons the add-on manager offers (M12, point 5). Each one is a
 * separate WordPress plugin in its own GitHub repository, released with
 * the same Ed25519 key as Donate CZ, so its packages are verified like the
 * core's (ReleaseVerifier). The manager installs only add-ons listed here,
 * never a package from an address typed in by a user.
 */
final class AddonCatalog {

	/**
	 * Version of the add-on API (GatewayContext, the dcz_gateways action).
	 * An add-on declares the version it needs ("Requires Donate CZ API").
	 */
	public const API_VERSION = 1;

	/**
	 * Every official add-on.
	 *
	 * @return array<string, array{slug: string, name: string, description: string, repository: string, file: string, gateways: list<string>, license: string}>
	 */
	public static function all(): array {
		$add = static fn( string $slug, string $name, string $description, array $gateways ): array => array(
			'slug'        => $slug,
			'name'        => $name,
			'description' => $description,
			'repository'  => 'novlib/' . $slug,
			'file'        => $slug . '/' . $slug . '.php',
			'gateways'    => $gateways,
			// Paid add-ons are planned (docs/LICENSING.md); none needs a licence yet.
			'license'     => 'free',
		);
		return array(
			'donate-cz-gopay'    => $add( 'donate-cz-gopay', 'GoPay', __( 'Cards, bank buttons and payment wallets through GoPay.', 'donate-cz' ), array( 'gopay' ) ),
			'donate-cz-comgate'  => $add( 'donate-cz-comgate', 'Comgate', __( 'Cards and bank buttons through Comgate.', 'donate-cz' ), array( 'comgate' ) ),
			'donate-cz-thepay'   => $add( 'donate-cz-thepay', 'ThePay', __( 'Cards and bank buttons through ThePay.', 'donate-cz' ), array( 'thepay' ) ),
			'donate-cz-pays'     => $add( 'donate-cz-pays', 'Pays', __( 'Cards and bank buttons through Pays.cz.', 'donate-cz' ), array( 'pays' ) ),
			'donate-cz-gpwebpay' => $add( 'donate-cz-gpwebpay', 'GP webpay', __( 'Card payments through GP webpay, also for Fio banka merchants.', 'donate-cz' ), array( 'gpwebpay', 'fio' ) ),
			'donate-cz-csob'     => $add( 'donate-cz-csob', 'ČSOB', __( 'Card payments through the ČSOB payment gateway.', 'donate-cz' ), array( 'csob' ) ),
		);
	}

	/**
	 * One add-on, or null.
	 *
	 * @param string $slug Slug.
	 * @return array{slug: string, name: string, description: string, repository: string, file: string, gateways: list<string>, license: string}|null
	 */
	public static function get( string $slug ): ?array {
		return self::all()[ $slug ] ?? null;
	}

	/**
	 * The add-on that provides a gateway, or null (core gateways).
	 *
	 * @param string $gateway Gateway ID.
	 * @return array{slug: string, name: string, description: string, repository: string, file: string, gateways: list<string>, license: string}|null
	 */
	public static function for_gateway( string $gateway ): ?array {
		foreach ( self::all() as $addon ) {
			if ( in_array( $gateway, $addon['gateways'], true ) ) {
				return $addon;
			}
		}
		return null;
	}
}
