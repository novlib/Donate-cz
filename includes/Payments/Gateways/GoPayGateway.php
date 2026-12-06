<?php
/**
 * GoPay adapter (REST API).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Http\TokenCache;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Rest\Param;

defined( 'ABSPATH' ) || exit;

/**
 * Card and bank button payments through GoPay (spec 7.4).
 *
 * Verified against doc.gopay.com on 2026-12-03: OAuth2 client credentials
 * (form body, Basic auth, 30 minute tokens), POST /payments/payment (JSON,
 * amount in haléře, order_number max 128), notifications as HTTP GET with
 * the payment id only, GET /payments/payment/{id}, ON_DEMAND recurrence
 * with POST /payments/payment/{id}/create-recurrence, void-recurrence and
 * refunds (form body).
 *
 * Notifications carry no signature: the adapter always asks GoPay for the
 * payment state (an authenticated, active query) and trusts only that.
 *
 * Monthly donations use ON_DEMAND recurrence charged by the plugin
 * (RenewalMode::GatewayMerchantInitiated): the plugin knows every child
 * payment it created, so each one can be verified. Automatic GoPay
 * recurrence is not used because the documentation does not describe how
 * its follow-up payments are reported (OPEN-QUESTIONS).
 */
final class GoPayGateway implements GatewayInterface {

	public const ID = 'gopay';

	public const API_LIVE = 'https://gate.gopay.cz/api';
	public const API_TEST = 'https://gw.sandbox.gopay.com/api';

	private const PAYMENT_ID = '/^\d{1,20}$/D';

	private const INSTRUMENTS = array(
		'card'        => array( 'PAYMENT_CARD', 'GPAY', 'APPLE_PAY' ),
		'bank_button' => array( 'BANK_ACCOUNT' ),
	);

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http   HTTP client.
	 * @param TokenCache               $tokens Access token cache.
	 * @param Mode                     $mode   Site payment mode.
	 * @param \Closure(string): string $secret Secret reader (Settings::get_secret).
	 * @param \Closure(): int          $clock  Unix time.
	 */
	public function __construct(
		private HttpClient $http,
		private TokenCache $tokens,
		private Mode $mode,
		private \Closure $secret,
		private \Closure $clock,
	) {
	}

	/**
	 * Gateway ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'GoPay';
	}

	/**
	 * Features.
	 *
	 * @return list<string>
	 */
	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_REFUND, self::FEATURE_TEST_MODE );
	}

	/**
	 * Method groups.
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array_keys( self::INSTRUMENTS );
	}

	/**
	 * Names of the stored secrets of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{goid: string, client_id: string, client_secret: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'goid'          => 'gopay_' . $mode->value . '_goid',
			'client_id'     => 'gopay_' . $mode->value . '_client_id',
			'client_secret' => 'gopay_' . $mode->value . '_client_secret',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * GoID (ten digits), client ID and client secret of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names  = self::secret_names( $this->mode );
		$fields = $this->settings_fields();
		return array(
			Credentials::item( $fields, $names['goid'], $this->goid(), 1 === preg_match( '/^\d{10}$/D', $this->goid() ) ),
			Credentials::item( $fields, $names['client_id'], $this->credential( 'client_id' ), true ),
			Credentials::item( $fields, $names['client_secret'], $this->credential( 'client_secret' ), true ),
		);
	}

	/**
	 * Fields for the gateways page.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		$fields = array();
		foreach ( Mode::cases() as $mode ) {
			$names    = self::secret_names( $mode );
			$is_live  = Mode::Live === $mode;
			$fields[] = array(
				'key'         => $names['goid'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'GoID (live)', 'donate-cz' ) : __( 'GoID (test)', 'donate-cz' ),
				'description' => __( 'The 10-digit ID of your GoPay e-shop.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['client_id'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Client ID (live)', 'donate-cz' ) : __( 'Client ID (test)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['client_secret'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Client secret (live)', 'donate-cz' ) : __( 'Client secret (test)', 'donate-cz' ),
				'description' => $is_live ? '' : __( 'Monthly donations need recurring payments enabled by GoPay; ask GoPay support before going live.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * The plugin charges each monthly payment (ON_DEMAND recurrence).
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayMerchantInitiated;
	}

	/**
	 * Creates a payment and returns the GoPay gateway URL.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		return $this->start( $donation, $context, false );
	}

	/**
	 * Starts a monthly donation: the first payment establishes an ON_DEMAND
	 * recurrence; its GoPay ID is the subscription ID at GoPay.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		if ( 'card' !== $initial->gateway_method ) {
			return PaymentResult::error( 'gopay_recurrence_card_only', 'GoPay recurrence works with cards only.' );
		}
		$result = $this->start( $initial, $context, true );
		return $result->is_error() ? $result : PaymentResult::redirect( $result->redirect_url, $result->gateway_payment_id, $result->gateway_payment_id );
	}

	/**
	 * Creates the payment.
	 *
	 * @param Donation       $donation  Donation.
	 * @param PaymentContext $context   Context.
	 * @param bool           $recurring Establish an ON_DEMAND recurrence.
	 */
	private function start( Donation $donation, PaymentContext $context, bool $recurring ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'GoPay is not configured for this mode.' );
		}
		$instruments = self::INSTRUMENTS[ $donation->gateway_method ] ?? array();
		if ( array() === $instruments ) {
			return PaymentResult::error( 'gopay_method', 'Method not offered by GoPay.' );
		}
		$charged     = $donation->charged_amount();
		$description = '' !== $context->description ? $context->description : 'Donation';
		$body        = array(
			'payer'             => array(
				'allowed_payment_instruments' => $instruments,
				'default_payment_instrument'  => $instruments[0],
				'contact'                     => array_filter(
					array(
						'email'      => $context->email,
						'first_name' => mb_substr( $context->first_name, 0, 256 ),
						'last_name'  => mb_substr( $context->last_name, 0, 256 ),
					)
				),
			),
			'target'            => array(
				'type' => 'ACCOUNT',
				'goid' => (int) $this->goid(),
			),
			'amount'            => $charged->amount,
			'currency'          => $charged->currency,
			'order_number'      => self::order_number( $donation->public_id ),
			'order_description' => mb_substr( $description, 0, 256 ),
			'items'             => array(
				array(
					'type'   => 'ITEM',
					'name'   => mb_substr( $description, 0, 256 ),
					'amount' => $charged->amount,
					'count'  => 1,
				),
			),
			'callback'          => array(
				'return_url'       => $context->return_url,
				'notification_url' => $context->notification_url,
			),
			'lang'              => 'cs' === $context->language() ? 'CS' : 'EN',
		);
		if ( $recurring ) {
			// TODO(donate-cz): OVĚŘIT the longest accepted recurrence_date_to (OPEN-QUESTIONS).
			$body['recurrence'] = array(
				'recurrence_cycle'   => 'ON_DEMAND',
				'recurrence_date_to' => gmdate( 'Y-m-d', ( $this->clock )() + 10 * 365 * 86400 ),
			);
		}

		try {
			$response = $this->api( 'POST', '/payments/payment', $body );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$payment = $response->json();
		if ( ! $response->ok() ) {
			return PaymentResult::error( 'gopay_' . self::error_code( $payment ), 'GoPay refused the payment (HTTP ' . $response->status . ').' );
		}
		$id  = self::payment_id( $payment['id'] ?? null );
		$url = is_string( $payment['gw_url'] ?? null ) ? $payment['gw_url'] : '';
		if ( '' === $id || ! $this->is_gateway_url( $url ) ) {
			return PaymentResult::error( 'gopay_unexpected_response', 'Unexpected GoPay response.' );
		}
		return PaymentResult::redirect( $url, $id );
	}

	/**
	 * The donor came back (never a source of truth).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$public_id = Param::text( $request, 'donation' );
		return new ReturnResult( Uuid::is_valid( $public_id ) ? $public_id : '', '1' === Param::text( $request, 'cancelled' ) );
	}

	/**
	 * A notification only names a payment: its state is queried from GoPay.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request (GET ?id=…).
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When the ID is invalid or unknown to GoPay.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'GoPay is not configured.' );
		}
		$id = self::payment_id( $request->get_param( 'id' ) );
		if ( '' === $id ) {
			throw new InvalidNotification( 'Missing GoPay payment id.' );
		}
		return array( $this->status_event( $id ) );
	}

	/**
	 * Asks GoPay for the state of a donation's payment.
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When GoPay cannot be reached or does not know the payment.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$id = self::payment_id( $donation->gateway_payment_id );
		if ( '' === $id ) {
			throw new HttpError( 'The donation has no GoPay payment.' );
		}
		try {
			return $this->status_event( $id );
		} catch ( InvalidNotification $e ) {
			throw new HttpError( $e->getMessage() );
		}
	}

	/**
	 * Loads a payment and maps it.
	 *
	 * @param string $id GoPay payment ID.
	 * @throws InvalidNotification When the payment does not exist or is not ours.
	 * @throws HttpError When GoPay cannot be reached.
	 */
	private function status_event( string $id ): NormalizedEvent {
		$response = $this->api( 'GET', '/payments/payment/' . $id );
		$payment  = $response->json();
		if ( 404 === $response->status || ( ! $response->ok() && 'PAYMENT_NOT_FOUND' === self::error_code( $payment ) ) ) {
			throw new InvalidNotification( 'Unknown GoPay payment.' );
		}
		if ( ! $response->ok() ) {
			throw new HttpError( 'GoPay returned HTTP ' . $response->status . '.' );
		}
		if ( self::payment_id( $payment['id'] ?? null ) !== $id || (string) ( $payment['target']['goid'] ?? '' ) !== $this->goid() ) {
			throw new InvalidNotification( 'GoPay payment of another e-shop.' );
		}

		$state     = is_string( $payment['state'] ?? null ) ? $payment['state'] : '';
		$public_id = self::public_id( $payment['order_number'] ?? null );
		$amount    = is_int( $payment['amount'] ?? null ) ? $payment['amount'] : null;
		$type      = match ( $state ) {
			'PAID'                                               => NormalizedEvent::PAYMENT_PAID,
			'CANCELED'                                           => NormalizedEvent::PAYMENT_CANCELLED,
			'TIMEOUTED'                                          => NormalizedEvent::PAYMENT_EXPIRED,
			'REFUNDED'                                           => NormalizedEvent::PAYMENT_REFUNDED,
			'CREATED', 'PAYMENT_METHOD_CHOSEN', 'AUTHORIZED'     => NormalizedEvent::PAYMENT_PENDING,
			// Partial refunds are recorded by the refund made from the administration.
			default                                              => NormalizedEvent::UNKNOWN,
		};
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'status:' . $id . ':' . substr( (string) preg_replace( '/[^A-Z_]/', '', $state ), 0, 40 ),
			type: null === $public_id ? NormalizedEvent::UNKNOWN : $type,
			donation_public_id: $public_id,
			gateway_payment_id: $id,
			amount: $amount,
			currency: is_string( $payment['currency'] ?? null ) ? $payment['currency'] : null,
			mode: $this->mode,
			refunded_amount: NormalizedEvent::PAYMENT_REFUNDED === $type ? $amount : null,
			payload_hash: hash( 'sha256', $response->body ),
			failure_reason: FailureReason::for_event( $type, 'gopay', $state ),
		);
	}

	/**
	 * Refunds (part of) a paid donation.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount, null = the remaining amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		$remaining = $donation->charged_amount()->amount - $donation->refunded_amount;
		$amount    = $amount_halere ?? $remaining;
		$id        = self::payment_id( $donation->gateway_payment_id );
		if ( $amount <= 0 || $amount > $remaining || '' === $id ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'GoPay is not configured for the mode of this donation.', 'donate-cz' ) );
		}
		try {
			$response = $this->api( 'POST', '/payments/payment/' . $id . '/refund', array( 'amount' => $amount ), true );
		} catch ( HttpError $e ) {
			unset( $e );
			return RefundResult::failed( __( 'GoPay could not be reached. Please try again later.', 'donate-cz' ) );
		}
		$result = $response->json();
		if ( ! $response->ok() || 'FINISHED' !== ( $result['result'] ?? '' ) ) {
			/* translators: %s: error code from GoPay. */
			return RefundResult::failed( sprintf( __( 'GoPay refused the refund (%s).', 'donate-cz' ), self::error_code( $result ) ) );
		}
		return RefundResult::ok( $amount, $id );
	}

	/**
	 * Charges a monthly payment (POST /payments/payment/{parent}/create-recurrence).
	 *
	 * @param Subscription $subscription Running subscription (gateway_subscription_id = first payment).
	 * @param Donation     $renewal      Stored pending renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		$parent = self::payment_id( $subscription->gateway_subscription_id );
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || '' === $parent ) {
			return PaymentResult::error( 'not_configured', 'GoPay is not configured for this mode.' );
		}
		try {
			$response = $this->api(
				'POST',
				'/payments/payment/' . $parent . '/create-recurrence',
				array(
					'amount'            => $renewal->amount->amount,
					'currency'          => $renewal->amount->currency,
					'order_number'      => self::order_number( $renewal->public_id ),
					'order_description' => 'Monthly donation',
				)
			);
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$payment = $response->json();
		$id      = self::payment_id( $payment['id'] ?? null );
		if ( ! $response->ok() || '' === $id ) {
			return PaymentResult::error( 'gopay_' . self::error_code( $payment ), 'GoPay refused the recurring payment (HTTP ' . $response->status . ').' );
		}
		return PaymentResult::started( $id );
	}

	/**
	 * Changes the amount of the next charges (the plugin charges them itself).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		// The plugin charges every instalment with create-recurrence and its own
		// amount; GoPay documents that ON_DEMAND charges may change the amount.
		unset( $amount );
		return $subscription->mode === $this->mode;
	}

	/**
	 * Stops the recurrence (POST /payments/payment/{parent}/void-recurrence).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		$parent = self::payment_id( $subscription->gateway_subscription_id );
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || '' === $parent ) {
			return false;
		}
		try {
			$response = $this->api( 'POST', '/payments/payment/' . $parent . '/void-recurrence' );
		} catch ( HttpError $e ) {
			unset( $e );
			return false;
		}
		return $response->ok() && 'FINISHED' === ( $response->json()['result'] ?? '' );
	}

	/**
	 * Calls the API with a bearer token (one retry with a fresh token).
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path below the API base (built by this class).
	 * @param array<string, mixed> $params JSON body, or form fields when $form.
	 * @param bool                 $form   Send form-urlencoded (refunds).
	 * @throws HttpError On transport errors.
	 */
	private function api( string $method, string $path, array $params = array(), bool $form = false ): HttpResponse {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$headers = array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $this->token( $attempt > 0 ),
			);
			$body    = '';
			if ( 'POST' === $method ) {
				$headers['Content-Type'] = $form ? 'application/x-www-form-urlencoded' : 'application/json';
				$body                    = array() === $params ? '' : ( $form ? http_build_query( $params, '', '&' ) : (string) wp_json_encode( $params ) );
			}
			$response = $this->http->request( $method, $this->base() . $path, $headers, $body );
			if ( 401 !== $response->status ) {
				return $response;
			}
		}
		return $response;
	}

	/**
	 * OAuth2 access token (POST /oauth2/token, cached).
	 *
	 * @param bool $fresh Ignore the cache.
	 * @throws HttpError When no token can be obtained.
	 */
	private function token( bool $fresh ): string {
		$key = self::ID . '|' . $this->mode->value . '|' . $this->credential( 'client_id' ) . '|' . hash( 'sha256', $this->credential( 'client_secret' ) );
		if ( $fresh ) {
			$this->tokens->delete( $key );
		}
		$cached = $this->tokens->get( $key );
		if ( null !== $cached ) {
			return $cached;
		}
		$response = $this->http->request(
			'POST',
			$this->base() . '/oauth2/token',
			array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'Authorization' => 'Basic ' . base64_encode( $this->credential( 'client_id' ) . ':' . $this->credential( 'client_secret' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
			),
			'grant_type=client_credentials&scope=payment-all'
		);
		$data     = $response->json();
		$token    = is_string( $data['access_token'] ?? null ) ? $data['access_token'] : '';
		if ( ! $response->ok() || '' === $token ) {
			throw new HttpError( 'GoPay refused the credentials (HTTP ' . $response->status . ').' );
		}
		$this->tokens->set( $key, $token, max( 60, ( is_int( $data['expires_in'] ?? null ) ? $data['expires_in'] : 1800 ) - 120 ) );
		return $token;
	}

	/**
	 * API base of the current mode.
	 */
	private function base(): string {
		return Mode::Live === $this->mode ? self::API_LIVE : self::API_TEST;
	}

	/**
	 * Whether the gateway URL from the API is GoPay's own (https).
	 *
	 * @param string $url URL.
	 */
	private function is_gateway_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || ! isset( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		return Mode::Live === $this->mode ? 'gate.gopay.cz' === $host : 'gw.sandbox.gopay.com' === $host;
	}

	/**
	 * Order number for GoPay (alphanumeric): the UUID without dashes.
	 *
	 * @param string $public_id Donation UUID.
	 */
	public static function order_number( string $public_id ): string {
		return str_replace( '-', '', $public_id );
	}

	/**
	 * Donation UUID from an order number, or null.
	 *
	 * @param mixed $order_number Order number from GoPay.
	 */
	public static function public_id( mixed $order_number ): ?string {
		if ( ! is_string( $order_number ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $order_number ) ) {
			return null;
		}
		$uuid = substr( $order_number, 0, 8 ) . '-' . substr( $order_number, 8, 4 ) . '-' . substr( $order_number, 12, 4 ) . '-' . substr( $order_number, 16, 4 ) . '-' . substr( $order_number, 20 );
		return Uuid::is_valid( $uuid ) ? $uuid : null;
	}

	/**
	 * Normalized GoPay payment ID ('' when invalid).
	 *
	 * @param mixed $id Raw ID (int from JSON, string from a URL).
	 */
	private static function payment_id( mixed $id ): string {
		$id = is_int( $id ) ? (string) $id : $id;
		return is_string( $id ) && 1 === preg_match( self::PAYMENT_ID, $id ) ? $id : '';
	}

	/**
	 * Error code from a GoPay error body (never the message).
	 *
	 * @param array<string, mixed> $body Decoded body.
	 */
	private static function error_code( array $body ): string {
		$code = $body['errors'][0]['error_name'] ?? $body['errors'][0]['error_code'] ?? $body['error'] ?? 'unknown';
		return is_scalar( $code ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) $code ), 0, 60 ) : 'unknown';
	}

	/**
	 * GoID of the current mode.
	 */
	private function goid(): string {
		return $this->credential( 'goid' );
	}

	/**
	 * A credential of the current mode.
	 *
	 * @param string $name goid, client_id or client_secret.
	 */
	private function credential( string $name ): string {
		$names = self::secret_names( $this->mode );
		return trim( ( $this->secret )( $names[ $name ] ) );
	}
}
