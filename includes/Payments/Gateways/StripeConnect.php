<?php
/**
 * Stripe set up from one key (OPEN-QUESTIONS 159).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;

defined( 'ABSPATH' ) || exit;

/**
 * The administrator pastes one secret or restricted key; the plugin checks
 * it with Stripe, creates the webhook endpoint of this site with the exact
 * events and stores the signing secret that Stripe returns only on creation
 * (docs.stripe.com/api/webhook_endpoints/create). An older endpoint of this
 * site (metadata dcz_site) is removed first, so there are no duplicates.
 * Without OAuth and without a Stripe App: no third party is involved.
 *
 * Keys and the signing secret never leave the server and are never logged;
 * the results carry only Stripe IDs, the account name and error codes.
 */
final class StripeConnect {

	/**
	 * Events the plugin handles (StripeGateway::normalize()).
	 */
	public const EVENTS = array(
		'checkout.session.completed',
		'checkout.session.async_payment_succeeded',
		'checkout.session.async_payment_failed',
		'checkout.session.expired',
		'invoice.paid',
		'invoice.payment_failed',
		'customer.subscription.deleted',
		'charge.refunded',
	);

	/**
	 * Metadata key marking the endpoints of this plugin.
	 */
	public const METADATA = 'dcz_site';

	private const ENDPOINT_ID = '/^we_[A-Za-z0-9]{1,200}$/D';

	/**
	 * Constructor.
	 *
	 * @param HttpClient $http        HTTP client.
	 * @param Settings   $settings    Settings (encrypted secrets).
	 * @param string     $webhook_url Webhook URL of this site.
	 * @param string     $site        Site marker (hash of the home URL).
	 */
	public function __construct(
		private HttpClient $http,
		private Settings $settings,
		private string $webhook_url,
		private string $site,
	) {
	}

	/**
	 * Mode of a key from its prefix.
	 *
	 * @param string $key Key.
	 */
	public static function mode_of( string $key ): ?Mode {
		foreach ( Mode::cases() as $mode ) {
			if ( StripeGateway::valid_key( $key, $mode ) ) {
				return $mode;
			}
		}
		return null;
	}

	/**
	 * Connects one mode. An empty key uses the key already stored (or set
	 * in wp-config.php) for the mode.
	 *
	 * @param string $key  Pasted key ('' = the stored one).
	 * @param Mode   $mode Mode used when the key is empty.
	 * @return array{ok: bool, code: string, mode: string, account?: string, charges?: bool, endpoint?: string}
	 */
	public function connect( string $key, Mode $mode ): array {
		$key = trim( $key );
		if ( '' !== $key ) {
			$detected = self::mode_of( $key );
			if ( null === $detected ) {
				return self::failure( 'invalid_key', $mode );
			}
			$mode = $detected;
		}
		$names = StripeGateway::secret_names( $mode );
		if ( 'constant' === $this->settings->secret_source( $names['webhook'] ) ) {
			return self::failure( 'webhook_constant', $mode );
		}
		if ( '' !== $key && 'constant' === $this->settings->secret_source( $names['key'] ) ) {
			return self::failure( 'key_constant', $mode );
		}
		if ( '' === $key ) {
			$key = $this->settings->get_secret( $names['key'] );
			if ( ! StripeGateway::valid_key( $key, $mode ) ) {
				return self::failure( 'no_key', $mode );
			}
		}

		try {
			$account = $this->api( $key, 'GET', 'account' );
			if ( 401 === $account->status ) {
				return self::failure( 'key_refused', $mode );
			}
			// A restricted key may not read the account; that is not needed.
			$details = $account->ok() ? $account->json() : array();

			// TODO(donate-cz): OVĚŘIT the exact restricted key permission for webhook endpoints (403 = 'permission'). OPEN-QUESTIONS 162.
			$removed = $this->remove_endpoints( $key );
			if ( null !== $removed ) {
				return self::failure( $removed, $mode );
			}

			$params = array(
				'url'            => $this->webhook_url,
				'enabled_events' => self::EVENTS,
				'description'    => 'Donate CZ',
				'metadata'       => array( self::METADATA => $this->site ),
			);
			// A new key for every click: a repeated key would return an endpoint deleted just above.
			$created  = $this->api( $key, 'POST', 'webhook_endpoints', $params, 'dcz-connect-' . bin2hex( random_bytes( 16 ) ) );
			$endpoint = $created->json();
			if ( ! $created->ok() ) {
				return self::failure( self::error_code( $created ), $mode );
			}
			$id     = is_string( $endpoint['id'] ?? null ) ? $endpoint['id'] : '';
			$secret = is_string( $endpoint['secret'] ?? null ) ? $endpoint['secret'] : '';
			if ( 1 !== preg_match( self::ENDPOINT_ID, $id ) || 1 !== preg_match( '/^whsec_[A-Za-z0-9]{8,500}$/D', $secret ) ) {
				return self::failure( 'unexpected_response', $mode );
			}

			$stored = 'constant' === $this->settings->secret_source( $names['key'] ) || $this->settings->get_secret( $names['key'] ) === $key || $this->settings->set_secret( $names['key'], $key );
			if ( ! $stored || ! $this->settings->set_secret( $names['webhook'], $secret ) ) {
				// Do not leave an endpoint whose secret we do not have.
				$this->api( $key, 'DELETE', 'webhook_endpoints/' . $id );
				return self::failure( 'storage', $mode );
			}
		} catch ( HttpError ) {
			return self::failure( 'network', $mode );
		}

		return array(
			'ok'       => true,
			'code'     => 'connected',
			'mode'     => $mode->value,
			'account'  => self::account_name( $details ),
			'charges'  => true === ( $details['charges_enabled'] ?? null ),
			'endpoint' => $id,
		);
	}

	/**
	 * Disconnects one mode: deletes the webhook endpoint of this site and
	 * the stored key and signing secret (constants stay).
	 *
	 * @param Mode $mode Mode.
	 * @return array{ok: bool, code: string, mode: string}
	 */
	public function disconnect( Mode $mode ): array {
		$names = StripeGateway::secret_names( $mode );
		$key   = $this->settings->get_secret( $names['key'] );
		if ( StripeGateway::valid_key( $key, $mode ) ) {
			try {
				$removed = $this->remove_endpoints( $key );
			} catch ( HttpError ) {
				$removed = 'network';
			}
			if ( null !== $removed && 'key_refused' !== $removed ) {
				return self::failure( $removed, $mode );
			}
		}
		foreach ( array( $names['webhook'], $names['key'] ) as $name ) {
			if ( 'database' === $this->settings->secret_source( $name ) ) {
				$this->settings->delete_secret( $name );
			}
		}
		return array(
			'ok'   => true,
			'code' => 'disconnected',
			'mode' => $mode->value,
		);
	}

	/**
	 * Deletes the endpoints of this site (by metadata or by its URL).
	 *
	 * @param string $key API key.
	 * @return string|null Error code, null when done.
	 * @throws HttpError On transport failures.
	 */
	private function remove_endpoints( string $key ): ?string {
		$list = $this->api( $key, 'GET', 'webhook_endpoints', array( 'limit' => 100 ) );
		if ( ! $list->ok() ) {
			return 401 === $list->status ? 'key_refused' : self::error_code( $list );
		}
		$data = $list->json()['data'] ?? array();
		foreach ( is_array( $data ) ? $data : array() as $endpoint ) {
			if ( ! is_array( $endpoint ) ) {
				continue;
			}
			$id   = is_string( $endpoint['id'] ?? null ) ? $endpoint['id'] : '';
			$mine = is_array( $endpoint['metadata'] ?? null ) && ( $endpoint['metadata'][ self::METADATA ] ?? null ) === $this->site;
			if ( 1 === preg_match( self::ENDPOINT_ID, $id ) && ( $mine || ( $endpoint['url'] ?? null ) === $this->webhook_url ) ) {
				$deleted = $this->api( $key, 'DELETE', 'webhook_endpoints/' . $id );
				if ( ! $deleted->ok() && 404 !== $deleted->status ) {
					return self::error_code( $deleted );
				}
			}
		}
		return null;
	}

	/**
	 * One request to the Stripe API with the given key.
	 *
	 * @param string               $key             API key.
	 * @param string               $method          HTTP method.
	 * @param string               $path            Fixed path below /v1/.
	 * @param array<string, mixed> $params          Parameters.
	 * @param string               $idempotency_key Idempotency key (POST).
	 * @throws HttpError On transport failures.
	 */
	private function api( string $key, string $method, string $path, array $params = array(), string $idempotency_key = '' ): HttpResponse {
		$headers = array(
			'Authorization' => 'Basic ' . base64_encode( $key . ':' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		);
		$body    = '';
		if ( 'GET' === $method && array() !== $params ) {
			$path .= '?' . http_build_query( $params, '', '&' );
		}
		if ( 'POST' === $method ) {
			$headers['Content-Type']    = 'application/x-www-form-urlencoded';
			$headers['Idempotency-Key'] = $idempotency_key;
			$body                       = http_build_query( $params, '', '&' );
		}
		return $this->http->request( $method, StripeGateway::API . $path, $headers, $body );
	}

	/**
	 * Error code of a refused request (never the message).
	 *
	 * @param HttpResponse $response Response.
	 */
	private static function error_code( HttpResponse $response ): string {
		if ( 401 === $response->status ) {
			return 'key_refused';
		}
		if ( 403 === $response->status ) {
			return 'permission';
		}
		$error = $response->json()['error'] ?? array();
		$code  = is_array( $error ) ? ( $error['code'] ?? $error['type'] ?? '' ) : '';
		$code  = is_string( $code ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', $code ), 0, 60 ) : '';
		return '' === $code ? 'stripe_error' : 'stripe_' . $code;
	}

	/**
	 * Display name of the Stripe account.
	 *
	 * @param array<string, mixed> $account Account object.
	 */
	private static function account_name( array $account ): string {
		$profile   = is_array( $account['business_profile'] ?? null ) ? $account['business_profile'] : array();
		$dashboard = is_array( $account['settings']['dashboard'] ?? null ) ? $account['settings']['dashboard'] : array();
		foreach ( array( $dashboard['display_name'] ?? null, $profile['name'] ?? null ) as $name ) {
			if ( is_string( $name ) && '' !== trim( $name ) ) {
				return mb_substr( sanitize_text_field( $name ), 0, 100 );
			}
		}
		return '';
	}

	/**
	 * A failed result.
	 *
	 * @param string $code Error code.
	 * @param Mode   $mode Mode.
	 * @return array{ok: bool, code: string, mode: string}
	 */
	private static function failure( string $code, Mode $mode ): array {
		return array(
			'ok'   => false,
			'code' => $code,
			'mode' => $mode->value,
		);
	}
}
