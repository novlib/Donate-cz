<?php
/**
 * Comgate adapter (REST API v2.0).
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
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\OrderNumbers;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Rest\Param;

defined( 'ABSPATH' ) || exit;

/**
 * Card and bank button payments through Comgate (spec 7.5).
 *
 * Verified against apidoc.comgate.cz (REST API v2.0, push notifications
 * and payment flow) on 2026-12-03: HTTP Basic merchant:secret, JSON;
 * POST payment.json (price in haléře, label 1-16 characters, refId,
 * method "ALL", fullName, email, lang, initRecurring, test, url_paid,
 * url_cancelled, url_pending) answers code 0 with transId and redirect;
 * GET payment/transId/{transId}.json returns the state (PENDING, PAID,
 * CANCELLED, AUTHORIZED; price and test as strings); the push is a JSON
 * POST carrying the shop secret, answered by any 2xx, retried up to 1000
 * times, and Comgate recommends confirming the state with the API, which
 * the adapter always does; recurring.json charges a further payment of an
 * initRecurring payment synchronously (code 0 = paid, minimum 10 CZK);
 * refund.json refunds (part of) a paid payment.
 *
 * refId is the numeric order number (OrderNumbers, at most 10 digits):
 * Comgate calls refId suitable for a variable symbol and states no length.
 *
 * Monthly donations: the plugin charges each month with recurring.json
 * (RenewalMode::GatewayMerchantInitiated, owner decision M5). Comgate has
 * no series to cancel: the plugin simply stops charging.
 */
final class ComgateGateway implements GatewayInterface {

	public const ID = 'comgate';

	public const API = 'https://payments.comgate.cz/v2.0';

	/**
	 * Smallest recurring charge (10 CZK).
	 */
	public const RECURRING_MIN = 1000;

	private const TRANS_ID = '/^[A-Za-z0-9]{4}(-[A-Za-z0-9]{4}){2,4}$/D';

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http         HTTP client.
	 * @param OrderNumbers             $numbers      Numeric order numbers (refId).
	 * @param \Closure(int): ?string   $public_id_of Donation ID → public ID.
	 * @param Mode                     $mode         Site payment mode.
	 * @param \Closure(string): string $secret       Secret reader (Settings::get_secret).
	 * @param \Closure(): int          $clock        Unix time.
	 */
	public function __construct(
		private HttpClient $http,
		private OrderNumbers $numbers,
		private \Closure $public_id_of,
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
		return 'Comgate';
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
	 * Method groups (the donor picks the instrument on the Comgate page).
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'card', 'bank_button' );
	}

	/**
	 * Names of the stored secrets of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{merchant: string, secret: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'merchant' => 'comgate_' . $mode->value . '_merchant',
			'secret'   => 'comgate_' . $mode->value . '_secret',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Shop ID (digits) and password of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names  = self::secret_names( $this->mode );
		$fields = $this->settings_fields();
		return array(
			Credentials::item( $fields, $names['merchant'], $this->credential( 'merchant' ), 1 === preg_match( '/^\d{1,20}$/D', $this->credential( 'merchant' ) ) ),
			Credentials::item( $fields, $names['secret'], $this->credential( 'secret' ), true ),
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
				'key'         => $names['merchant'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Shop ID (live)', 'donate-cz' ) : __( 'Shop ID (test)', 'donate-cz' ),
				'description' => __( 'In the Comgate client portal under Shop settings, Shop connection.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['secret'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Password (live)', 'donate-cz' ) : __( 'Password (test)', 'donate-cz' ),
				'description' => $is_live ? __( 'Monthly donations need recurring payments enabled by Comgate.', 'donate-cz' ) : __( 'Test payments are sent to the same Comgate shop with the test flag.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * The plugin charges each monthly payment (recurring.json).
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayMerchantInitiated;
	}

	/**
	 * Creates a payment and returns the Comgate page.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		return $this->start( $donation, $context, false );
	}

	/**
	 * Starts a monthly donation: the first payment is an initRecurring
	 * payment whose transId the later charges refer to.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		if ( $subscription->amount->amount < self::RECURRING_MIN ) {
			return PaymentResult::error( 'comgate_recurring_minimum', 'Comgate recurring payments start at 10 CZK.' );
		}
		$result = $this->start( $initial, $context, true );
		return $result->is_error() ? $result : PaymentResult::redirect( $result->redirect_url, $result->gateway_payment_id, $result->gateway_payment_id );
	}

	/**
	 * Creates the payment.
	 *
	 * @param Donation       $donation  Donation.
	 * @param PaymentContext $context   Context.
	 * @param bool           $recurring Mark it as the initial recurring payment.
	 */
	private function start( Donation $donation, PaymentContext $context, bool $recurring ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'Comgate is not configured for this mode.' );
		}
		if ( ! in_array( $donation->gateway_method, $this->methods(), true ) ) {
			return PaymentResult::error( 'comgate_method', 'Method not offered by Comgate.' );
		}
		try {
			$ref = $this->numbers->next( $donation->id, self::ID, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
		} catch ( \Throwable $e ) {
			return PaymentResult::error( 'order_number', $e->getMessage() );
		}
		$charged = $donation->charged_amount();
		$name    = trim( $context->first_name . ' ' . $context->last_name );
		$body    = array(
			'test'          => Mode::Test === $this->mode,
			'price'         => $charged->amount,
			'curr'          => $charged->currency,
			'label'         => self::label_of( $context->description ),
			'refId'         => (string) $ref,
			// TODO(donate-cz): OVĚŘIT method codes that limit the page to cards or bank buttons (OPEN-QUESTIONS).
			'method'        => 'ALL',
			'email'         => $context->email,
			'fullName'      => mb_substr( '' !== $name ? $name : $context->email, 0, 255 ),
			'lang'          => 'cs' === $context->language() ? 'cs' : 'en',
			'url_paid'      => $context->return_url,
			'url_cancelled' => $context->cancel_url,
			'url_pending'   => $context->return_url,
		);
		if ( $recurring ) {
			$body['initRecurring'] = true;
		}
		try {
			$response = $this->api( 'POST', '/payment.json', $body );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$data = $response->json();
		if ( ! $response->ok() || 0 !== ( $data['code'] ?? null ) ) {
			return PaymentResult::error( 'comgate_' . self::code( $data ), 'Comgate refused the payment (HTTP ' . $response->status . ').' );
		}
		$id  = self::trans_id( $data['transId'] ?? null );
		$url = is_string( $data['redirect'] ?? null ) ? $data['redirect'] : '';
		if ( '' === $id || ! self::is_gateway_url( $url ) ) {
			return PaymentResult::error( 'comgate_unexpected_response', 'Unexpected Comgate response.' );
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
	 * A push names a payment: its secret is checked, then the state is
	 * queried from Comgate and only that answer is trusted.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request (JSON POST).
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When the push is not from Comgate for this shop.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'Comgate is not configured.' );
		}
		$data = json_decode( $request->get_body(), true, 8 );
		if ( ! is_array( $data ) ) {
			// Pushes of v2.0 payments are JSON.
			throw new InvalidNotification( 'Malformed Comgate push.' );
		}
		$secret   = is_string( $data['secret'] ?? null ) ? $data['secret'] : '';
		$merchant = is_scalar( $data['merchant'] ?? null ) ? (string) $data['merchant'] : '';
		if ( '' === $secret || ! hash_equals( $this->credential( 'secret' ), $secret ) || $merchant !== $this->credential( 'merchant' ) ) {
			throw new InvalidNotification( 'Invalid Comgate push.' );
		}
		$id = self::trans_id( $data['transId'] ?? null );
		if ( '' === $id ) {
			throw new InvalidNotification( 'Missing Comgate transId.' );
		}
		return array( $this->status_event( $id ) );
	}

	/**
	 * Asks Comgate for the state of a donation's payment.
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When Comgate cannot be reached or does not know the payment.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$id = self::trans_id( $donation->gateway_payment_id );
		if ( '' === $id ) {
			throw new HttpError( 'The donation has no Comgate payment.' );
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
	 * @param string $id Comgate transId.
	 * @throws InvalidNotification When the payment is unknown or of the other mode.
	 * @throws HttpError When Comgate cannot be reached.
	 */
	private function status_event( string $id ): NormalizedEvent {
		$response = $this->api( 'GET', '/payment/transId/' . rawurlencode( $id ) . '.json' );
		$data     = $response->json();
		if ( ! $response->ok() ) {
			throw new HttpError( 'Comgate returned HTTP ' . $response->status . '.' );
		}
		if ( 0 !== ( $data['code'] ?? null ) || self::trans_id( $data['transId'] ?? null ) !== $id ) {
			throw new InvalidNotification( 'Unknown Comgate payment (' . self::code( $data ) . ').' );
		}
		$test = in_array( $data['test'] ?? null, array( true, 'true' ), true );
		if ( ( Mode::Test === $this->mode ) !== $test ) {
			throw new InvalidNotification( 'Comgate payment of the other mode.' );
		}
		$state  = is_string( $data['status'] ?? null ) ? $data['status'] : '';
		$price  = $data['price'] ?? null;
		$amount = is_int( $price ) ? $price : ( is_string( $price ) && 1 === preg_match( '/^\d{1,15}$/D', $price ) ? (int) $price : null );
		$type   = match ( $state ) {
			'PAID'                    => NormalizedEvent::PAYMENT_PAID,
			'CANCELLED'               => NormalizedEvent::PAYMENT_CANCELLED,
			'PENDING', 'AUTHORIZED'   => NormalizedEvent::PAYMENT_PENDING,
			default                   => NormalizedEvent::UNKNOWN,
		};
		$public_id = $this->public_id( $data['refId'] ?? null );
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'status:' . $id . ':' . substr( (string) preg_replace( '/[^A-Z_]/', '', $state ), 0, 40 ),
			type: $type,
			donation_public_id: $public_id,
			gateway_payment_id: $id,
			amount: $amount,
			currency: is_string( $data['curr'] ?? null ) ? $data['curr'] : null,
			mode: $this->mode,
			payload_hash: hash( 'sha256', $response->body ),
			failure_reason: FailureReason::for_event( $type, 'comgate', $state ),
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
		$id        = self::trans_id( $donation->gateway_payment_id );
		if ( $amount <= 0 || $amount > $remaining || '' === $id ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'Comgate is not configured for the mode of this donation.', 'donate-cz' ) );
		}
		try {
			$response = $this->api(
				'POST',
				'/refund.json',
				array(
					'transId' => $id,
					'amount'  => $amount,
					'test'    => Mode::Test === $this->mode,
				)
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return RefundResult::failed( __( 'Comgate could not be reached. Please try again later.', 'donate-cz' ) );
		}
		$data = $response->json();
		if ( ! $response->ok() || 0 !== ( $data['code'] ?? null ) ) {
			/* translators: %s: error code from Comgate. */
			return RefundResult::failed( sprintf( __( 'Comgate refused the refund (%s).', 'donate-cz' ), self::code( $data ) ) );
		}
		return RefundResult::ok( $amount, $id );
	}

	/**
	 * Charges a monthly payment (POST recurring.json, synchronous).
	 *
	 * @param Subscription $subscription Running subscription (gateway_subscription_id = initial transId).
	 * @param Donation     $renewal      Stored pending renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		$initial = self::trans_id( $subscription->gateway_subscription_id );
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || '' === $initial ) {
			return PaymentResult::error( 'not_configured', 'Comgate is not configured for this mode.' );
		}
		if ( $renewal->amount->amount < self::RECURRING_MIN ) {
			return PaymentResult::error( 'comgate_recurring_minimum', 'Comgate recurring payments start at 10 CZK.' );
		}
		try {
			$ref      = $this->numbers->next( $renewal->id, self::ID, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
			$response = $this->api(
				'POST',
				'/recurring.json',
				array(
					'test'            => Mode::Test === $this->mode,
					'price'           => $renewal->amount->amount,
					'curr'            => $renewal->amount->currency,
					'label'           => self::label_of( 'Monthly donation' ),
					'refId'           => (string) $ref,
					'initRecurringId' => $initial,
				)
			);
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		} catch ( \Throwable $e ) {
			return PaymentResult::error( 'order_number', $e->getMessage() );
		}
		$data = $response->json();
		$id   = self::trans_id( $data['transId'] ?? null );
		if ( ! $response->ok() || 0 !== ( $data['code'] ?? null ) || '' === $id ) {
			return PaymentResult::error( 'comgate_' . self::code( $data ), 'Comgate refused the recurring payment (HTTP ' . $response->status . ').' );
		}
		// Paid per the API; recorded once the status query or the push confirms it.
		return PaymentResult::started( $id );
	}

	/**
	 * Nothing to cancel: the plugin stops charging.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		return $subscription->mode === $this->mode;
	}

	/**
	 * The plugin charges every month with its own amount.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		return $subscription->mode === $this->mode && $amount->amount >= self::RECURRING_MIN;
	}

	/**
	 * Calls the API.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path below the API base (built by this class).
	 * @param array<string, mixed> $body   JSON body (POST).
	 * @throws HttpError On transport errors.
	 */
	private function api( string $method, string $path, array $body = array() ): HttpResponse {
		$headers = array(
			'Accept'        => 'application/json',
			'Authorization' => 'Basic ' . base64_encode( $this->credential( 'merchant' ) . ':' . $this->credential( 'secret' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		);
		$payload = '';
		if ( 'POST' === $method ) {
			$headers['Content-Type'] = 'application/json';
			$payload                 = (string) wp_json_encode( $body );
		}
		// TODO(donate-cz): OVĚŘIT the HTTP status of application errors (the body code is checked either way).
		return $this->http->request( $method, self::API . $path, $headers, $payload );
	}

	/**
	 * Donation public ID from a refId (order number), or null.
	 *
	 * @param mixed $ref refId from Comgate.
	 */
	private function public_id( mixed $ref ): ?string {
		$ref = is_int( $ref ) ? (string) $ref : $ref;
		if ( ! is_string( $ref ) || 1 !== preg_match( '/^\d{1,10}$/D', $ref ) ) {
			return null;
		}
		$donation_id = $this->numbers->donation_id( (int) $ref, self::ID );
		return null === $donation_id ? null : ( $this->public_id_of )( $donation_id );
	}

	/**
	 * Label for Comgate (1 to 16 characters).
	 *
	 * @param string $text Description.
	 */
	private static function label_of( string $text ): string {
		$label = trim( mb_substr( trim( $text ), 0, 16 ) );
		return '' !== $label ? $label : 'Donation';
	}

	/**
	 * Whether a redirect URL is Comgate's own (https).
	 *
	 * @param string $url URL.
	 */
	private static function is_gateway_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && 'payments.comgate.cz' === strtolower( (string) ( $parts['host'] ?? '' ) );
	}

	/**
	 * Normalized transId ('' when invalid).
	 *
	 * @param mixed $id Raw transId.
	 */
	private static function trans_id( mixed $id ): string {
		return is_string( $id ) && 1 === preg_match( self::TRANS_ID, $id ) ? $id : '';
	}

	/**
	 * Error code of a response (never the message).
	 *
	 * @param array<string, mixed> $data Decoded body.
	 */
	private static function code( array $data ): string {
		$code = $data['code'] ?? 'unknown';
		return is_scalar( $code ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) $code ), 0, 20 ) : 'unknown';
	}

	/**
	 * A credential of the current mode.
	 *
	 * @param string $name merchant or secret.
	 */
	private function credential( string $name ): string {
		return trim( ( $this->secret )( self::secret_names( $this->mode )[ $name ] ) );
	}
}
