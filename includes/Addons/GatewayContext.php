<?php
/**
 * Services of Donate CZ for gateway add-ons.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Addons;

use DonateCZ\Core\Container;
use DonateCZ\Core\KeyStore;
use DonateCZ\Core\LazyUrl;
use DonateCZ\Core\Logger;
use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\TokenCache;
use DonateCZ\Payments\OrderNumbers;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The public add-on API (AddonCatalog::API_VERSION): passed with the
 * registry to the "dcz_gateways" action, so an add-on builds its gateway
 * from the same services as the core gateways, without reaching into the
 * plugin's container. Every service is created only when asked for.
 *
 * Example (in an add-on):
 *
 *     add_action( 'dcz_gateways', static function ( $registry, $context ) {
 *         $registry->register( new GoPayGateway( $context->http(), $context->tokens(), $context->mode(), $context->secrets(), $context->clock() ) );
 *     }, 10, 2 );
 */
final class GatewayContext {

	/**
	 * Constructor.
	 *
	 * @param Container $c Services of the plugin.
	 */
	public function __construct( private Container $c ) {
	}

	/**
	 * Version of this API.
	 */
	public function api_version(): int {
		return AddonCatalog::API_VERSION;
	}

	/**
	 * HTTP client over wp_remote_request() (TLS verified, no redirects).
	 */
	public function http(): HttpClient {
		return $this->c->get( HttpClient::class );
	}

	/**
	 * Cache for OAuth access tokens.
	 */
	public function tokens(): TokenCache {
		return $this->c->get( TokenCache::class );
	}

	/**
	 * Option storage.
	 */
	public function options(): OptionStore {
		return $this->c->get( OptionStore::class );
	}

	/**
	 * Unique numeric order numbers for gateways that need them.
	 */
	public function order_numbers(): OrderNumbers {
		return $this->c->get( OrderNumbers::class );
	}

	/**
	 * Uploaded private keys (encrypted).
	 */
	public function keys(): KeyStore {
		return $this->c->get( KeyStore::class );
	}

	/**
	 * Operational log.
	 */
	public function logger(): Logger {
		return $this->c->get( Logger::class );
	}

	/**
	 * Donations, subscriptions and donors.
	 */
	public function donations(): DonationStore {
		return $this->c->get( DonationStore::class );
	}

	/**
	 * Payment mode of the site.
	 */
	public function mode(): Mode {
		return $this->c->get( Settings::class )->mode();
	}

	/**
	 * A plain setting of Donate CZ.
	 *
	 * @param string $key Setting key.
	 */
	public function setting( string $key ): mixed {
		return $this->c->get( Settings::class )->get( $key );
	}

	/**
	 * Reads gateway secrets (stored encrypted, or wp-config.php constants).
	 *
	 * @return \Closure(string): string
	 */
	public function secrets(): \Closure {
		$settings = $this->c->get( Settings::class );
		return static fn( string $name ): string => $settings->get_secret( $name );
	}

	/**
	 * Unix time.
	 *
	 * @return \Closure(): int
	 */
	public function clock(): \Closure {
		return static fn(): int => time();
	}

	/**
	 * Address of a route of the Donate CZ REST API, built when first used.
	 *
	 * @param string $route Route, e.g. "/webhook/gopay".
	 */
	public function rest_url( string $route ): LazyUrl {
		return LazyUrl::rest( $route );
	}
}
