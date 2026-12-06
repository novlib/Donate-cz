<?php
/**
 * Mock gateway for development and tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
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
 * Simulates a redirect gateway with signed notifications (spec 15).
 *
 * It is registered only in debug mode (WP_DEBUG or DCZ_ENABLE_MOCK_GATEWAY)
 * and refuses to work when the site is in live mode, so it can never mark
 * a real donation as paid.
 *
 * Notification format: JSON body
 * {"event_id": "...", "status": "paid|failed|cancelled|refunded", "donation": "<public_id>",
 *  "payment_id": "...", "amount": 50000, "currency": "CZK", "mode": "test"}
 * Monthly donations: status "renewed|renewal_failed|subscription_cancelled"
 * with "subscription": "<public_id>" and "subscription_id" instead of "donation".
 * signed in the header X-DCZ-Mock-Signature with HMAC-SHA256(body, secret).
 */
final class MockGateway implements GatewayInterface {

	public const ID               = 'mock';
	public const SIGNATURE_HEADER = 'x-dcz-mock-signature';

	private const STATUS_EVENTS = array(
		'paid'                   => NormalizedEvent::PAYMENT_PAID,
		'pending'                => NormalizedEvent::PAYMENT_PENDING,
		'failed'                 => NormalizedEvent::PAYMENT_FAILED,
		'cancelled'              => NormalizedEvent::PAYMENT_CANCELLED,
		'refunded'               => NormalizedEvent::PAYMENT_REFUNDED,
		'renewed'                => NormalizedEvent::SUBSCRIPTION_RENEWED,
		'renewal_failed'         => NormalizedEvent::SUBSCRIPTION_PAYMENT_FAILED,
		'subscription_cancelled' => NormalizedEvent::SUBSCRIPTION_CANCELLED,
	);

	/**
	 * Simulated payment states by gateway payment ID.
	 *
	 * @var array<string, string>
	 */
	private array $states = array();

	/**
	 * Constructor.
	 *
	 * @param string $secret       Notification signing secret.
	 * @param string $checkout_url Local URL of the simulated payment page.
	 * @param Mode   $site_mode    Current site mode.
	 */
	public function __construct(
		private string $secret,
		private string $checkout_url,
		private Mode $site_mode,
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
		return __( 'Test gateway (development only)', 'donate-cz' );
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
		return array( 'card' );
	}

	/**
	 * Only usable in test mode with a secret.
	 */
	public function is_configured(): bool {
		return Mode::Test === $this->site_mode && Credentials::complete( $this->credentials() );
	}

	/**
	 * The generated signing secret (nothing to enter; development only).
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		return array(
			array(
				'key'   => 'mock_secret',
				'label' => 'mock_secret',
				'state' => '' === $this->secret ? Credentials::MISSING : ( strlen( $this->secret ) >= 32 ? Credentials::OK : Credentials::INVALID ),
			),
		);
	}

	/**
	 * No settings: the secret is generated automatically.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		return array();
	}

	/**
	 * Redirects to the local simulated payment page.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  Context.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || Mode::Test !== $donation->mode ) {
			return PaymentResult::error( 'mock_disabled', __( 'This payment method is not available.', 'donate-cz' ) );
		}
		$payment_id                    = $this->payment_id( $donation->public_id );
		$this->states[ $payment_id ] ??= 'pending';
		$url                           = $this->checkout_url
			. ( str_contains( $this->checkout_url, '?' ) ? '&' : '?' )
			. http_build_query(
				array(
					'donation' => $donation->public_id,
					'sig'      => $this->sign( $donation->public_id ),
				)
			);
		return PaymentResult::redirect( $url, $payment_id );
	}

	/**
	 * Identifies the donation from the return URL. No state is derived from it.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$public_id = Param::text( $request, 'donation' );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $public_id ) ) {
			$public_id = '';
		}
		$cancelled = Param::text( $request, 'cancelled' );
		return new ReturnResult( $public_id, '1' === $cancelled );
	}

	/**
	 * Verifies the HMAC signature over the raw body and normalizes the event.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification On a missing or wrong signature or malformed body.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'Mock gateway is disabled.' );
		}
		$body      = $request->get_body();
		$signature = (string) $request->get_header( self::SIGNATURE_HEADER );
		if ( '' === $signature || ! hash_equals( hash_hmac( 'sha256', $body, $this->secret ), $signature ) ) {
			throw new InvalidNotification( 'Invalid mock signature.' );
		}
		$data = json_decode( $body, true, 8 );
		if ( ! is_array( $data ) || ! isset( $data['event_id'], $data['status'] ) || ! is_string( $data['event_id'] ) || ! is_string( $data['status'] ) ) {
			throw new InvalidNotification( 'Malformed mock notification.' );
		}

		$payment_id = isset( $data['payment_id'] ) && is_string( $data['payment_id'] ) ? $data['payment_id'] : null;
		if ( null !== $payment_id && isset( self::STATUS_EVENTS[ $data['status'] ] ) ) {
			$this->states[ $payment_id ] = $data['status'];
		}

		return array(
			new NormalizedEvent(
				gateway: self::ID,
				event_id: substr( $data['event_id'], 0, 191 ),
				type: self::STATUS_EVENTS[ $data['status'] ] ?? NormalizedEvent::UNKNOWN,
				donation_public_id: isset( $data['donation'] ) && is_string( $data['donation'] ) ? $data['donation'] : null,
				gateway_payment_id: $payment_id,
				amount: isset( $data['amount'] ) && is_int( $data['amount'] ) ? $data['amount'] : null,
				currency: isset( $data['currency'] ) && is_string( $data['currency'] ) ? $data['currency'] : null,
				mode: Mode::tryFrom( isset( $data['mode'] ) && is_string( $data['mode'] ) ? $data['mode'] : '' ),
				refunded_amount: isset( $data['refunded_amount'] ) && is_int( $data['refunded_amount'] ) ? $data['refunded_amount'] : null,
				payload_hash: hash( 'sha256', $body ),
				gateway_subscription_id: isset( $data['subscription_id'] ) && is_string( $data['subscription_id'] ) ? $data['subscription_id'] : null,
				subscription_public_id: isset( $data['subscription'] ) && is_string( $data['subscription'] ) ? $data['subscription'] : null,
			),
		);
	}

	/**
	 * Returns the simulated state.
	 *
	 * @param Donation $donation Donation.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$payment_id = $donation->gateway_payment_id ?? $this->payment_id( $donation->public_id );
		$state      = $this->states[ $payment_id ] ?? 'pending';
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'status:' . $payment_id . ':' . $state,
			type: self::STATUS_EVENTS[ $state ] ?? NormalizedEvent::UNKNOWN,
			donation_public_id: $donation->public_id,
			gateway_payment_id: $payment_id,
			amount: $donation->charged_amount()->amount,
			currency: $donation->amount->currency,
			mode: Mode::Test,
			failure_reason: FailureReason::for_event( self::STATUS_EVENTS[ $state ] ?? NormalizedEvent::UNKNOWN, 'mock', $state ),
		);
	}

	/**
	 * Simulates a refund.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount or null for the rest.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		$remaining = $donation->amount->amount - $donation->refunded_amount;
		$amount    = $amount_halere ?? $remaining;
		if ( $amount <= 0 || $amount > $remaining ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		return RefundResult::ok( $amount, 'mock_refund_' . bin2hex( random_bytes( 6 ) ) );
	}

	/**
	 * The simulated gateway collects renewals itself.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayNative;
	}

	/**
	 * Simulates a monthly donation start: the donor pays the first instalment
	 * on the simulated payment page.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      Context.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		$first = $this->create_payment( $initial, $context );
		if ( $first->is_error() ) {
			return $first;
		}
		return PaymentResult::redirect( $first->redirect_url, $first->gateway_payment_id, 'mock_sub_' . substr( hash( 'sha256', $subscription->public_id ), 0, 20 ) );
	}

	/**
	 * Renewals are collected by the simulated gateway, not the plugin.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		return PaymentResult::error( 'not_supported', __( 'This payment method is not available.', 'donate-cz' ) );
	}

	/**
	 * Simulates cancellation.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		return $this->is_configured();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		unset( $subscription, $amount );
		return $this->is_configured();
	}

	/**
	 * Signs a notification body (used by the simulated payment page and tests).
	 *
	 * @param string $body Raw body.
	 */
	public function sign( string $body ): string {
		return hash_hmac( 'sha256', $body, $this->secret );
	}

	/**
	 * Deterministic payment ID for a public ID.
	 *
	 * @param string $public_id Public ID.
	 */
	public function payment_id( string $public_id ): string {
		return 'mock_' . substr( hash( 'sha256', $public_id ), 0, 20 );
	}
}
