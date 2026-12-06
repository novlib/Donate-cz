<?php
/**
 * ThePay adapter (REST API, OpenAPI specification).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\LazyUrl;
use DonateCZ\Core\Logger;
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
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;

defined( 'ABSPATH' ) || exit;

/**
 * Card and bank button payments through ThePay (spec 7.5).
 *
 * Implemented from the official OpenAPI specification
 * (docs/vendor/thepay/openapi.yaml, owner supplied 2026-12-03), not from
 * the SDK:
 *  - every request carries merchant_id in the query and the headers
 *    SignatureDate (RFC 7231, accepted within 20 seconds) and Signature =
 *    sha256(merchant_id . password . SignatureDate);
 *  - POST /v1/projects/{project_id}/payments with uid = the donation's
 *    public ID (repeating the same uid, amount and currency returns the
 *    existing payment: 200 instead of 201), answers pay_url;
 *  - notifications are GET requests with project_id, payment_uid and type;
 *    they are no proof of anything, so the adapter always loads the
 *    payment detail (GET .../payments/{uid}) and trusts only that;
 *  - payment methods are loaded from GET .../methods (never hard-coded),
 *    grouped by their tags (card; bank_transfer + online);
 *  - refunds: GET .../refund (available_amount), POST .../refund (201);
 *  - monthly donations: the first payment carries subscription.type =
 *    regular, later payments are charged by the plugin through
 *    POST /v2/.../subscription/regular (200 paid/error or 202
 *    waiting_for_confirmation, result by notification); when
 *    parent.recurring_payments_available is false the subscription ends;
 *  - a Deprecated response header is logged.
 */
final class ThePayGateway implements GatewayInterface {

	public const ID = 'thepay';

	public const API_DEMO = 'https://demo.api.thepay.cz';
	public const API_LIVE = 'https://api.thepay.cz';

	/**
	 * Minimum days between subscription payments: the shortest month, so a
	 * monthly charge is never early.
	 */
	public const PERIOD_DAYS = 28;

	/**
	 * Cache of the payment methods.
	 */
	public const METHODS_TTL       = 43200;
	public const METHODS_RETRY_TTL = 600;

	/**
	 * Plugin method groups and the ThePay tags they need.
	 */
	private const GROUPS = array(
		'card'        => array( 'card' ),
		'bank_button' => array( 'bank_transfer', 'online' ),
	);

	/**
	 * Constructor.
	 *
	 * @param HttpClient                $http            HTTP client.
	 * @param Logger                    $logger          Log (Deprecated headers).
	 * @param Mode                      $mode            Site payment mode (test = ThePay demo).
	 * @param \Closure(string): string  $secret          Secret reader (Settings::get_secret).
	 * @param \Closure(): int           $clock           Unix time.
	 * @param string|LazyUrl            $webhook_url     Notification URL (renewal charges).
	 * @param \Closure(string): ?string $subscription_of Donation public ID → subscription public ID.
	 */
	public function __construct(
		private HttpClient $http,
		private Logger $logger,
		private Mode $mode,
		private \Closure $secret,
		private \Closure $clock,
		private string|LazyUrl $webhook_url,
		private \Closure $subscription_of,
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
		return 'ThePay';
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
	 * Method groups offered by the project (loaded from ThePay and cached).
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		$methods = $this->payment_methods();
		if ( null === $methods ) {
			// Not loaded (yet): the donor picks the method on the ThePay page.
			return array_keys( self::GROUPS );
		}
		$groups = array();
		foreach ( array_keys( self::GROUPS ) as $group ) {
			if ( array() !== self::codes_of( $methods, $group, false ) ) {
				$groups[] = $group;
			}
		}
		return $groups;
	}

	/**
	 * Names of the stored secrets of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{merchant: string, project: string, password: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'merchant' => 'thepay_' . $mode->value . '_merchant_id',
			'project'  => 'thepay_' . $mode->value . '_project_id',
			'password' => 'thepay_' . $mode->value . '_password',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Merchant ID (UUID), project ID (number) and password of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names  = self::secret_names( $this->mode );
		$fields = $this->settings_fields();
		return array(
			Credentials::item( $fields, $names['merchant'], $this->credential( 'merchant' ), 1 === preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $this->credential( 'merchant' ) ) ),
			Credentials::item( $fields, $names['project'], $this->credential( 'project' ), 1 === preg_match( '/^[1-9]\d{0,9}$/D', $this->credential( 'project' ) ) ),
			Credentials::item( $fields, $names['password'], $this->credential( 'password' ), true ),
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
				'label'       => $is_live ? __( 'Merchant ID (live)', 'donate-cz' ) : __( 'Merchant ID (demo)', 'donate-cz' ),
				'description' => $is_live ? __( 'In the ThePay administration under Implementation.', 'donate-cz' ) : __( 'From the ThePay demo administration (demo.admin.thepay.eu), under Implementation.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['project'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Project ID (live)', 'donate-cz' ) : __( 'Project ID (demo)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['password'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'API password (live)', 'donate-cz' ) : __( 'API password (demo)', 'donate-cz' ),
				'description' => __( 'ThePay accepts API calls only from allowed IP addresses: add the IP address of your server in the ThePay administration under Implementation.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * The plugin charges each monthly payment (v2 subscription/regular).
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayMerchantInitiated;
	}

	/**
	 * Creates a payment and returns the ThePay page.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		return $this->start( $donation, $context, false );
	}

	/**
	 * Starts a monthly donation: the first payment is the parent payment of
	 * a regular subscription (its uid = the initial donation's public ID).
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		unset( $subscription );
		$result = $this->start( $initial, $context, true );
		return $result->is_error() ? $result : PaymentResult::redirect( $result->redirect_url, $result->gateway_payment_id, $initial->public_id );
	}

	/**
	 * Creates the payment.
	 *
	 * @param Donation       $donation  Donation.
	 * @param PaymentContext $context   Context.
	 * @param bool           $recurring Parent payment of a subscription.
	 */
	private function start( Donation $donation, PaymentContext $context, bool $recurring ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'ThePay is not configured for this mode.' );
		}
		$group = (string) $donation->gateway_method;
		if ( ! isset( self::GROUPS[ $group ] ) ) {
			return PaymentResult::error( 'thepay_method', 'Method not offered by ThePay.' );
		}
		$charged = $donation->charged_amount();
		$body    = array(
			'amount'                     => (string) $charged->amount,
			'currency_code'              => $charged->currency,
			'uid'                        => $donation->public_id,
			'description_for_customer'   => mb_substr( trim( $context->description ), 0, 255 ),
			'description_for_merchant'   => 'Donate CZ #' . $donation->id,
			'return_url'                 => $context->return_url,
			'notif_url'                  => $context->notification_url,
			'language_code'              => 'cs' === $context->language() ? 'cs' : 'en',
			'is_deposit'                 => true,
			'can_customer_change_method' => true,
			'customer'                   => array(
				'name'    => mb_substr( '' !== trim( $context->first_name ) ? trim( $context->first_name ) : 'Donor', 0, 255 ),
				'surname' => mb_substr( '' !== trim( $context->last_name ) ? trim( $context->last_name ) : 'Donor', 0, 100 ),
				'email'   => $context->email,
			),
		);
		$methods = $this->payment_methods();
		$codes   = null === $methods ? array() : self::codes_of( $methods, $group, $recurring );
		if ( $recurring ) {
			// TODO(donate-cz): OVĚŘIT in the demo which methods really support regular subscriptions (OPEN-QUESTIONS); the recurring_payments tag is trusted.
			if ( array() === $codes ) {
				return PaymentResult::error( 'thepay_no_recurring_method', 'No ThePay method of this group supports subscriptions.' );
			}
			$body['payment_method_code']        = $codes[0];
			$body['can_customer_change_method'] = false;
			$body['subscription']               = array(
				'type'   => 'regular',
				'period' => self::PERIOD_DAYS,
			);
		} elseif ( array() !== $codes ) {
			$body['payment_method_code'] = $codes[0];
		}
		try {
			$response = $this->api( 'POST', '/v1/projects/' . $this->project() . '/payments', $body );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$data = $response->json();
		$url  = is_string( $data['pay_url'] ?? null ) ? $data['pay_url'] : '';
		if ( ! in_array( $response->status, array( 200, 201 ), true ) || ! self::is_gateway_url( $url ) ) {
			return PaymentResult::error( 'thepay_http_' . $response->status, 'ThePay refused the payment (HTTP ' . $response->status . ').' );
		}
		return PaymentResult::redirect( $url, $donation->public_id );
	}

	/**
	 * The donor came back with payment_uid (never a source of truth).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		foreach ( array( 'payment_uid', 'donation' ) as $name ) {
			$value = $request->get_param( $name );
			if ( is_string( $value ) && Uuid::is_valid( $value ) ) {
				return new ReturnResult( $value );
			}
		}
		return new ReturnResult( '' );
	}

	/**
	 * A notification (GET) only names a payment: its detail is always loaded
	 * from ThePay and only that answer is trusted.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When the notification is not for this project.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'ThePay is not configured.' );
		}
		$project = $request->get_param( 'project_id' );
		$uid     = $request->get_param( 'payment_uid' );
		if ( ! is_scalar( $project ) || (string) $project !== $this->project() || ! is_string( $uid ) || ! Uuid::is_valid( $uid ) ) {
			throw new InvalidNotification( 'ThePay notification for another project or payment.' );
		}
		if ( 'state_changed' !== $request->get_param( 'type' ) ) {
			// offset_account_obtained and future types change no state.
			return array();
		}
		$detail = $this->detail( $uid );
		$events = array( $this->event( $uid, $detail ) );
		$ended  = $this->ended_subscription( $uid, $detail );
		if ( null !== $ended ) {
			$events[] = $ended;
		}
		return $events;
	}

	/**
	 * Asks ThePay for the state of a donation's payment.
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When ThePay cannot be reached or does not know the payment.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			throw new HttpError( 'ThePay is not configured for this mode.' );
		}
		try {
			return $this->event( $donation->public_id, $this->detail( $donation->public_id ) );
		} catch ( InvalidNotification $e ) {
			throw new HttpError( $e->getMessage() );
		}
	}

	/**
	 * Maps a payment detail to an event (the state machine of ThePay states).
	 *
	 * @param string                                          $uid    Payment uid (= donation public ID).
	 * @param array{data: array<string, mixed>, hash: string} $detail Detail.
	 */
	public function event( string $uid, array $detail ): NormalizedEvent {
		$data  = $detail['data'];
		$state = is_string( $data['state'] ?? null ) ? $data['state'] : '';
		$type  = self::event_type( $state );
		$total = is_int( $data['amount'] ?? null ) ? $data['amount'] : null;
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'state:' . $uid . ':' . substr( (string) preg_replace( '/[^a-z_]/', '', $state ), 0, 40 ),
			type: $type,
			donation_public_id: $uid,
			gateway_payment_id: $uid,
			amount: $total,
			currency: is_string( $data['currency'] ?? null ) ? $data['currency'] : null,
			mode: $this->mode,
			refunded_amount: NormalizedEvent::PAYMENT_REFUNDED === $type ? $total : null,
			payload_hash: $detail['hash'],
			failure_reason: FailureReason::for_event( $type, 'thepay', $state ),
		);
	}

	/**
	 * Event type of a ThePay payment state.
	 *
	 * @param string $state Enum_PaymentState.
	 */
	public static function event_type( string $state ): string {
		return match ( $state ) {
			'paid', 'partially_refunded'                                  => NormalizedEvent::PAYMENT_PAID,
			'refunded'                                                    => NormalizedEvent::PAYMENT_REFUNDED,
			'expired'                                                     => NormalizedEvent::PAYMENT_EXPIRED,
			'error'                                                       => NormalizedEvent::PAYMENT_FAILED,
			'preauth_cancelled', 'preauth_expired'                        => NormalizedEvent::PAYMENT_CANCELLED,
			'waiting_for_payment', 'waiting_for_confirmation', 'preauthorized' => NormalizedEvent::PAYMENT_PENDING,
			default                                                       => NormalizedEvent::UNKNOWN,
		};
	}

	/**
	 * Ends the subscription when ThePay no longer allows charging its parent.
	 *
	 * @param string                                          $uid    Child payment uid.
	 * @param array{data: array<string, mixed>, hash: string} $detail Detail.
	 */
	private function ended_subscription( string $uid, array $detail ): ?NormalizedEvent {
		$parent = $detail['data']['parent'] ?? null;
		if ( ! is_array( $parent ) || false !== ( $parent['recurring_payments_available'] ?? null ) ) {
			return null;
		}
		$subscription = ( $this->subscription_of )( $uid );
		if ( null === $subscription ) {
			return null;
		}
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'parent-ended:' . $uid,
			type: NormalizedEvent::SUBSCRIPTION_CANCELLED,
			mode: $this->mode,
			payload_hash: $detail['hash'],
			failure_reason: 'payment_failed',
			subscription_public_id: $subscription,
		);
	}

	/**
	 * Payment detail.
	 *
	 * @param string $uid Payment uid.
	 * @return array{data: array<string, mixed>, hash: string}
	 * @throws InvalidNotification When ThePay does not know the payment.
	 * @throws HttpError When ThePay cannot be reached or answers unexpectedly.
	 */
	private function detail( string $uid ): array {
		$response = $this->api( 'GET', '/v1/projects/' . $this->project() . '/payments/' . rawurlencode( $uid ) );
		if ( 404 === $response->status ) {
			throw new InvalidNotification( 'Unknown ThePay payment.' );
		}
		$data = $response->json();
		if ( 200 !== $response->status || ( $data['uid'] ?? null ) !== $uid ) {
			throw new HttpError( 'ThePay returned HTTP ' . $response->status . '.' );
		}
		if ( isset( $data['project_id'] ) && (string) ( is_scalar( $data['project_id'] ) ? $data['project_id'] : '' ) !== $this->project() ) {
			throw new InvalidNotification( 'ThePay payment of another project.' );
		}
		return array(
			'data' => $data,
			'hash' => hash( 'sha256', $response->body ),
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
		if ( $amount <= 0 || $amount > $remaining ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'ThePay is not configured for the mode of this donation.', 'donate-cz' ) );
		}
		$path = '/v1/projects/' . $this->project() . '/payments/' . rawurlencode( $donation->public_id ) . '/refund';
		try {
			$info      = $this->api( 'GET', $path );
			$available = $info->json()['available_amount'] ?? null;
			if ( 200 !== $info->status || ! is_int( $available ) ) {
				/* translators: %s: HTTP status. */
				return RefundResult::failed( sprintf( __( 'ThePay refused the refund (%s).', 'donate-cz' ), 'HTTP ' . $info->status ) );
			}
			if ( $amount > $available ) {
				return RefundResult::failed(
					sprintf(
						/* translators: %s: amount, e.g. 100 Kč. */
						__( 'ThePay can refund at most %s of this payment now. The payment method may not support automatic refunds: return the money in the ThePay administration.', 'donate-cz' ),
						Money::of( $available )->format()
					)
				);
			}
			$response = $this->api(
				'POST',
				$path,
				array(
					'amount' => $amount,
					'reason' => 'Donation refund',
				)
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return RefundResult::failed( __( 'ThePay could not be reached. Please try again later.', 'donate-cz' ) );
		}
		if ( 201 !== $response->status ) {
			/* translators: %s: HTTP status. */
			return RefundResult::failed( sprintf( __( 'ThePay refused the refund (%s).', 'donate-cz' ), 'HTTP ' . $response->status ) );
		}
		return RefundResult::ok( $amount, $donation->public_id );
	}

	/**
	 * Charges a monthly payment of the regular subscription (v2 endpoint).
	 * 200 (paid or error) and 202 (waiting_for_confirmation) only start the
	 * payment: its state is taken from the notification or the status query.
	 *
	 * @param Subscription $subscription Running subscription (gateway_subscription_id = parent uid).
	 * @param Donation     $renewal      Stored pending renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		$parent = (string) $subscription->gateway_subscription_id;
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || ! Uuid::is_valid( $parent ) ) {
			return PaymentResult::error( 'not_configured', 'ThePay is not configured for this mode.' );
		}
		try {
			$response = $this->api(
				'POST',
				'/v2/projects/' . $this->project() . '/payments/' . rawurlencode( $parent ) . '/subscription/regular',
				array(
					'uid'                      => $renewal->public_id,
					'description_for_merchant' => 'Donate CZ #' . $renewal->id,
					'notif_url'                => LazyUrl::resolve( $this->webhook_url ),
				)
			);
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$state = $response->json()['state'] ?? null;
		if ( ( 200 === $response->status && in_array( $state, array( 'paid', 'error' ), true ) ) || ( 202 === $response->status && 'waiting_for_confirmation' === $state ) ) {
			// An error result (and an unavailable parent) arrives as a notification and the status query.
			return PaymentResult::started( $renewal->public_id );
		}
		return PaymentResult::error( 'thepay_http_' . $response->status, 'ThePay refused the subscription payment (HTTP ' . $response->status . ').' );
	}

	/**
	 * Nothing to cancel at ThePay: the plugin stops charging.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		return $subscription->mode === $this->mode;
	}

	/**
	 * A regular subscription has a fixed amount: a new monthly donation
	 * replaces it.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): ?bool {
		unset( $subscription, $amount );
		return null;
	}

	/**
	 * Value of the Signature header.
	 *
	 * @param string $merchant_id    Merchant ID.
	 * @param string $password       API password.
	 * @param string $signature_date SignatureDate header.
	 */
	public static function signature( string $merchant_id, string $password, string $signature_date ): string {
		return hash( 'sha256', $merchant_id . $password . $signature_date );
	}

	/**
	 * RFC 7231 date of a Unix time.
	 *
	 * @param int $time Unix time.
	 */
	public static function signature_date( int $time ): string {
		return gmdate( 'D, d M Y H:i:s', $time ) . ' GMT';
	}

	/**
	 * Payment methods of the project: cached, loaded from ThePay when the
	 * cache is empty, null when they cannot be loaded.
	 *
	 * @return list<array{code: string, tags: list<string>}>|null
	 */
	public function payment_methods(): ?array {
		$key    = 'dcz_thepay_methods_' . $this->mode->value;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && array_key_exists( 'methods', $cached ) ) {
			return is_array( $cached['methods'] ) ? self::clean_methods( $cached['methods'] ) : null;
		}
		if ( ! $this->is_configured() ) {
			return null;
		}
		$methods = null;
		try {
			$response = $this->api( 'GET', '/v1/projects/' . $this->project() . '/methods', array(), '&currency_codes%5B%5D=CZK' );
			$list     = json_decode( $response->body, true, 16 );
			if ( 200 === $response->status && is_array( $list ) && array_is_list( $list ) ) {
				$methods = self::clean_methods( $list );
			}
		} catch ( HttpError $e ) {
			unset( $e );
		}
		set_transient( $key, array( 'methods' => $methods ), null === $methods ? self::METHODS_RETRY_TTL : self::METHODS_TTL );
		return $methods;
	}

	/**
	 * Validated method list.
	 *
	 * @param array<mixed> $items Raw list.
	 * @return list<array{code: string, tags: list<string>}>
	 */
	private static function clean_methods( array $items ): array {
		$methods = array();
		foreach ( $items as $item ) {
			$code = is_array( $item ) ? ( $item['code'] ?? null ) : null;
			if ( ! is_string( $code ) || 1 !== preg_match( '/^[a-z0-9_\-]{1,64}$/D', $code ) ) {
				continue;
			}
			$tags      = is_array( $item['tags'] ?? null ) ? array_values( array_filter( $item['tags'], 'is_string' ) ) : array();
			$methods[] = array(
				'code' => $code,
				'tags' => $tags,
			);
		}
		return $methods;
	}

	/**
	 * Codes of the methods of a plugin group.
	 *
	 * @param list<array{code: string, tags: list<string>}> $methods   Methods.
	 * @param string                                        $group     Group.
	 * @param bool                                          $recurring Only methods tagged recurring_payments.
	 * @return list<string>
	 */
	private static function codes_of( array $methods, string $group, bool $recurring ): array {
		$need = self::GROUPS[ $group ] ?? array( '-' );
		if ( $recurring ) {
			$need[] = 'recurring_payments';
		}
		$codes = array();
		foreach ( $methods as $method ) {
			if ( array() === array_diff( $need, $method['tags'] ) ) {
				$codes[] = $method['code'];
			}
		}
		return $codes;
	}

	/**
	 * Calls the API with the Signature headers and logs Deprecated headers.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path (built by this class).
	 * @param array<string, mixed> $body   JSON body (POST).
	 * @param string               $query  Extra query string (starting with &).
	 * @throws HttpError On transport errors.
	 */
	private function api( string $method, string $path, array $body = array(), string $query = '' ): HttpResponse {
		$merchant = $this->credential( 'merchant' );
		$date     = self::signature_date( ( $this->clock )() );
		$headers  = array(
			'Accept'        => 'application/json',
			'Signature'     => self::signature( $merchant, $this->credential( 'password' ), $date ),
			'SignatureDate' => $date,
		);
		$payload  = '';
		if ( 'POST' === $method ) {
			$headers['Content-Type'] = 'application/json';
			$payload                 = (string) wp_json_encode( $body );
		}
		$base     = Mode::Live === $this->mode ? self::API_LIVE : self::API_DEMO;
		$response = $this->http->request( $method, $base . $path . '?merchant_id=' . rawurlencode( $merchant ) . $query, $headers, $payload );
		$notice   = $response->headers['deprecated'] ?? '';
		if ( '' !== $notice ) {
			$this->logger->warning(
				'thepay',
				'ThePay marks an API endpoint as deprecated; the plugin needs an update.',
				array(
					'endpoint' => $method . ' ' . (string) preg_replace( '#/[0-9a-fA-F\-]{36}#', '/{uid}', $path ),
					'notice'   => substr( sanitize_text_field( $notice ), 0, 300 ),
				)
			);
		}
		return $response;
	}

	/**
	 * Whether a payment page URL belongs to ThePay (https).
	 *
	 * @param string $url URL.
	 */
	private static function is_gateway_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) ) {
			return false;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		// TODO(donate-cz): OVĚŘIT the payment page host of the demo (the specification shows gate.thepay.cz only).
		return 1 === preg_match( '/(^|\.)thepay\.(cz|eu)$/D', $host );
	}

	/**
	 * Project ID of the current mode.
	 */
	private function project(): string {
		return $this->credential( 'project' );
	}

	/**
	 * A credential of the current mode.
	 *
	 * @param string $name merchant, project or password.
	 */
	private function credential( string $name ): string {
		$value = ( $this->secret )( self::secret_names( $this->mode )[ $name ] );
		return 'password' === $name ? $value : trim( $value );
	}
}
