<?php
/**
 * Stripe adapter (Checkout Sessions).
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
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Rest\Param;

defined( 'ABSPATH' ) || exit;

/**
 * One-time donations through the hosted Stripe Checkout (spec 7.1).
 *
 * Card data never touches the site (SAQ A). Monthly donations follow in M4.
 *
 * Verified against docs.stripe.com on 2026-12-03: Checkout Session
 * parameters, the Session and Charge objects, the Refunds API, webhook
 * signatures (HMAC-SHA256 over "timestamp.raw_body", 5 minute tolerance)
 * and the minimum charge of 15.00 CZK.
 */
final class StripeGateway implements GatewayInterface {

	public const ID = 'stripe';

	/**
	 * API base URL (fixed host, never from input).
	 */
	public const API = 'https://api.stripe.com/v1/';

	/**
	 * Webhook timestamp tolerance in seconds (Stripe default: 5 minutes).
	 */
	public const SIGNATURE_TOLERANCE = 300;

	/**
	 * Stripe's minimum charge for CZK in haléře (docs.stripe.com/currencies).
	 */
	public const MIN_AMOUNT = 1500;

	/**
	 * Lifetime of a Checkout Session in seconds (Stripe allows 30 min – 24 h).
	 */
	public const SESSION_LIFETIME = 3600;

	private const SESSION_ID       = '/^cs_(test|live)_[A-Za-z0-9]{1,200}$/D';
	private const INTENT_ID        = '/^pi_[A-Za-z0-9]{1,200}$/D';
	private const METADATA_KEY     = 'dcz_donation';
	private const SUBSCRIPTION_KEY = 'dcz_subscription';
	private const SUBSCRIPTION_ID  = '/^sub_[A-Za-z0-9]{1,200}$/D';
	private const INVOICE_ID       = '/^in_[A-Za-z0-9]{1,200}$/D';

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http   HTTP client.
	 * @param Mode                     $mode   Site payment mode.
	 * @param \Closure(string): string $secret Secret reader (Settings::get_secret).
	 * @param \Closure(): int          $clock  Unix time.
	 */
	public function __construct(
		private HttpClient $http,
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
	 * Name shown in the administration.
	 */
	public function label(): string {
		return 'Stripe';
	}

	/**
	 * Supported features.
	 *
	 * @return list<string>
	 */
	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_REFUND, self::FEATURE_TEST_MODE );
	}

	/**
	 * Method groups (Apple Pay and Google Pay are offered by Checkout itself).
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'card' );
	}

	/**
	 * Secret names for a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{key: string, webhook: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'key'     => 'stripe_' . $mode->value . '_secret_key',
			'webhook' => 'stripe_' . $mode->value . '_webhook_secret',
		);
	}

	/**
	 * Whether the API key of the current mode and its webhook secret are set.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Secret or restricted key and webhook signing secret of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names  = self::secret_names( $this->mode );
		$fields = $this->settings_fields();
		return array(
			Credentials::item( $fields, $names['key'], $this->api_key(), self::valid_key( $this->api_key(), $this->mode ) ),
			Credentials::item( $fields, $names['webhook'], $this->webhook_secret(), 1 === preg_match( '/^whsec_[\x21-\x7E]{8,}$/D', $this->webhook_secret() ) ),
		);
	}

	/**
	 * Whether a secret or restricted key belongs to the mode.
	 *
	 * Stripe documents only the prefixes (sk_/rk_ + test_/live_), not the
	 * characters after them. Letters, digits, "_" and "-" are accepted
	 * (until 1.0.3 only letters and digits); characters such as "/" or "."
	 * stay refused.
	 * TODO(donate-cz): OVĚŘIT the key alphabet in the Stripe documentation. OPEN-QUESTIONS 172.
	 *
	 * @param string $key  Key.
	 * @param Mode   $mode Mode.
	 */
	public static function valid_key( string $key, Mode $mode ): bool {
		return 1 === preg_match( '/^(sk|rk)_' . $mode->value . '_[A-Za-z0-9_-]{8,}$/D', $key );
	}

	/**
	 * Settings rendered by the gateway settings page.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		$fields = array();
		foreach ( Mode::cases() as $mode ) {
			$names   = self::secret_names( $mode );
			$is_live = Mode::Live === $mode;
			// TODO(donate-cz): OVĚŘIT the exact restricted key permission names. OPEN-QUESTIONS 44.
			$fields[] = array(
				'key'         => $names['key'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Live secret key', 'donate-cz' ) : __( 'Test secret key', 'donate-cz' ),
				'description' => $is_live
					? __( 'Starts with rk_live_ or sk_live_. A restricted key with write access to Checkout Sessions and Refunds is recommended.', 'donate-cz' )
					: __( 'Starts with rk_test_ or sk_test_.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['webhook'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Live webhook signing secret', 'donate-cz' ) : __( 'Test webhook signing secret', 'donate-cz' ),
				'description' => __( 'Starts with whsec_. Create the webhook endpoint in the Stripe dashboard with the URL below and the events checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired, invoice.paid, invoice.payment_failed, customer.subscription.deleted and charge.refunded.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * Creates a Checkout Session and returns its URL.
	 *
	 * @param Donation       $donation Donation (amount recalculated by the server).
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'Stripe is not configured for this mode.' );
		}
		$charged = $donation->charged_amount();
		if ( $charged->amount < self::MIN_AMOUNT ) {
			return PaymentResult::error( 'amount_too_low', 'Below the Stripe minimum.' );
		}

		$metadata = array(
			self::METADATA_KEY => $donation->public_id,
			'dcz_campaign'     => (string) $donation->campaign_id,
		);
		$params   = array(
			'mode'                => 'payment',
			'line_items'          => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( $charged->currency ),
						'unit_amount'  => $charged->amount,
						'product_data' => array( 'name' => '' !== $context->description ? $context->description : 'Donation' ),
					),
				),
			),
			'success_url'         => $context->return_url,
			'cancel_url'          => $context->cancel_url,
			'client_reference_id' => $donation->public_id,
			'locale'              => 'cs' === $context->language() ? 'cs' : 'auto',
			'expires_at'          => ( $this->clock )() + self::SESSION_LIFETIME,
			'metadata'            => $metadata,
			'payment_intent_data' => array( 'metadata' => $metadata ),
		);
		if ( false !== filter_var( $context->email, FILTER_VALIDATE_EMAIL ) ) {
			$params['customer_email'] = $context->email;
		}

		return $this->checkout( $params, 'dcz-checkout-' . $donation->public_id );
	}

	/**
	 * Creates a Checkout Session and checks the answer.
	 *
	 * @param array<string, mixed> $params          Session parameters.
	 * @param string               $idempotency_key Idempotency key.
	 */
	private function checkout( array $params, string $idempotency_key ): PaymentResult {
		try {
			$response = $this->api( 'POST', 'checkout/sessions', $params, $idempotency_key );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$session = $response->json();
		if ( ! $response->ok() ) {
			return PaymentResult::error( 'stripe_' . self::error_code( $session ), 'Stripe refused the Checkout Session (HTTP ' . $response->status . ').' );
		}

		$id  = is_string( $session['id'] ?? null ) ? $session['id'] : '';
		$url = is_string( $session['url'] ?? null ) ? $session['url'] : '';
		if ( 1 !== preg_match( self::SESSION_ID, $id ) || ! self::is_stripe_url( $url ) || ( Mode::Live === $this->mode ) !== ( true === ( $session['livemode'] ?? null ) ) ) {
			return PaymentResult::error( 'stripe_unexpected_response', 'Unexpected Checkout Session response.' );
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
	 * Verifies and normalizes a webhook.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request with the raw body.
	 * @return list<NormalizedEvent>
	 * An HttpError while loading the payment intent of a refund is passed on,
	 * so the webhook answers 500 and Stripe retries.
	 *
	 * @throws InvalidNotification When the signature or payload is invalid.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'Stripe is not configured.' );
		}
		$body = $request->get_body();
		self::verify_signature( $body, (string) $request->get_header( 'stripe-signature' ), $this->webhook_secret(), ( $this->clock )() );

		$event = json_decode( $body, true, 64 );
		if ( ! is_array( $event ) || ! is_string( $event['id'] ?? null ) || ! is_string( $event['type'] ?? null ) || ! is_bool( $event['livemode'] ?? null ) || ! is_array( $event['data']['object'] ?? null ) ) {
			throw new InvalidNotification( 'Malformed Stripe event.' );
		}

		return array( $this->normalize( $event['id'], $event['type'], $event['livemode'] ? Mode::Live : Mode::Test, $event['data']['object'], hash( 'sha256', $body ) ) );
	}

	/**
	 * Checks the Stripe-Signature header.
	 *
	 * @param string $payload   Raw request body.
	 * @param string $header    Stripe-Signature header ("t=…,v1=…").
	 * @param string $secret    Endpoint signing secret (whsec_…), used as the HMAC key as is.
	 * @param int    $now       Unix time.
	 * @param int    $tolerance Allowed clock difference in seconds.
	 * @throws InvalidNotification When the signature is missing, wrong or too old.
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $now, int $tolerance = self::SIGNATURE_TOLERANCE ): void {
		if ( '' === $secret ) {
			throw new InvalidNotification( 'No signing secret.' );
		}
		$timestamp  = null;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] && 1 === preg_match( '/^\d{1,12}$/D', $pair[1] ) ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$signatures[] = $pair[1];
			}
		}
		if ( null === $timestamp || array() === $signatures ) {
			throw new InvalidNotification( 'Missing Stripe signature.' );
		}
		if ( abs( $now - $timestamp ) > $tolerance ) {
			throw new InvalidNotification( 'Stripe signature timestamp outside the tolerance.' );
		}
		// TODO(donate-cz): OVĚŘIT that the whole whsec_ string is the HMAC key (the official
		// libraries pass it unchanged; the docs do not say so explicitly). OPEN-QUESTIONS 43.
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return;
			}
		}
		throw new InvalidNotification( 'Invalid Stripe signature.' );
	}

	/**
	 * Maps a Stripe object to a normalized event.
	 *
	 * @param string               $event_id     Event ID.
	 * @param string               $type         Stripe event type.
	 * @param Mode                 $mode         Mode of the event.
	 * @param array<string, mixed> $data_object       Event data object.
	 * @param string               $payload_hash Hash of the raw body.
	 * @throws HttpError When the payment intent of a refund cannot be loaded.
	 */
	private function normalize( string $event_id, string $type, Mode $mode, array $data_object, string $payload_hash ): NormalizedEvent {
		$event_id = substr( $event_id, 0, 191 );

		if ( 'charge.refunded' === $type ) {
			$intent    = is_string( $data_object['payment_intent'] ?? null ) ? $data_object['payment_intent'] : '';
			$public_id = '' === $intent ? '' : $this->donation_of_intent( $intent );
			// Payments of subscriptions: the donation is identified by its invoice.
			$invoice = '' === $public_id && '' !== $intent ? $this->invoice_of_intent( $intent ) : '';
			return new NormalizedEvent(
				gateway: self::ID,
				event_id: $event_id,
				type: '' === $public_id && '' === $invoice ? NormalizedEvent::UNKNOWN : NormalizedEvent::PAYMENT_REFUNDED,
				donation_public_id: '' === $public_id ? null : $public_id,
				gateway_payment_id: '' === $invoice ? null : $invoice,
				currency: is_string( $data_object['currency'] ?? null ) ? strtoupper( $data_object['currency'] ) : null,
				mode: $mode,
				refunded_amount: is_int( $data_object['amount_refunded'] ?? null ) ? $data_object['amount_refunded'] : null,
				payload_hash: $payload_hash,
			);
		}

		if ( str_starts_with( $type, 'invoice.' ) || 'customer.subscription.deleted' === $type ) {
			return $this->billing_event( $event_id, $type, $mode, $data_object, $payload_hash );
		}
		if ( 'subscription' === ( $data_object['mode'] ?? null ) && in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) ) {
			// Payments of a subscription come only from invoice.paid (also the first one).
			return $this->subscription_session_event( $event_id, $mode, $data_object, $payload_hash );
		}

		$normalized = match ( $type ) {
			'checkout.session.completed', 'checkout.session.async_payment_succeeded' => 'paid' === ( $data_object['payment_status'] ?? null ) ? NormalizedEvent::PAYMENT_PAID : NormalizedEvent::PAYMENT_PENDING,
			'checkout.session.async_payment_failed' => NormalizedEvent::PAYMENT_FAILED,
			'checkout.session.expired' => NormalizedEvent::PAYMENT_EXPIRED,
			default => NormalizedEvent::UNKNOWN,
		};
		return $this->session_event( $event_id, $normalized, $mode, $data_object, $payload_hash );
	}

	/**
	 * Normalized event of a Checkout Session.
	 *
	 * @param string               $event_id     Event ID.
	 * @param string               $type         Normalized type.
	 * @param Mode                 $mode         Mode.
	 * @param array<string, mixed> $session      Session object.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function session_event( string $event_id, string $type, Mode $mode, array $session, string $payload_hash = '' ): NormalizedEvent {
		$reference = is_string( $session['client_reference_id'] ?? null ) ? $session['client_reference_id'] : '';
		$id        = is_string( $session['id'] ?? null ) ? $session['id'] : '';
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: $event_id,
			type: Uuid::is_valid( $reference ) ? $type : NormalizedEvent::UNKNOWN,
			donation_public_id: Uuid::is_valid( $reference ) ? $reference : null,
			gateway_payment_id: '' === $id ? null : $id,
			amount: is_int( $session['amount_total'] ?? null ) ? $session['amount_total'] : null,
			currency: is_string( $session['currency'] ?? null ) ? strtoupper( $session['currency'] ) : null,
			mode: $mode,
			payload_hash: $payload_hash,
			failure_reason: FailureReason::for_event( $type, 'stripe', ( is_string( $session['status'] ?? null ) ? $session['status'] : '' ) . '_' . ( is_string( $session['payment_status'] ?? null ) ? $session['payment_status'] : '' ) ),
		);
	}

	/**
	 * Donation public ID stored in the metadata of a payment intent.
	 *
	 * Charges do not carry the Checkout metadata, so the payment intent is
	 * loaded from the API (an active, authenticated query).
	 *
	 * @param string $intent Payment intent ID.
	 * @throws HttpError When Stripe cannot be reached.
	 */
	private function donation_of_intent( string $intent ): string {
		if ( 1 !== preg_match( self::INTENT_ID, $intent ) ) {
			return '';
		}
		$response = $this->api( 'GET', 'payment_intents/' . $intent );
		if ( 404 === $response->status ) {
			return '';
		}
		if ( ! $response->ok() ) {
			throw new HttpError( 'Stripe returned HTTP ' . $response->status . ' for a payment intent.' );
		}
		$public_id = $response->json()['metadata'][ self::METADATA_KEY ] ?? '';
		return is_string( $public_id ) && Uuid::is_valid( $public_id ) ? $public_id : '';
	}

	/**
	 * Asks Stripe for the state of the Checkout Session.
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When Stripe cannot be reached or answers with an error.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$session = $this->session( $donation );
		if ( 'subscription' === ( $session['mode'] ?? null ) && 'paid' === ( $session['payment_status'] ?? null ) ) {
			$mode = true === ( $session['livemode'] ?? null ) ? Mode::Live : Mode::Test;
			return $this->subscription_session_event( 'status:' . (string) $donation->gateway_payment_id . ':subscription', $mode, $session, '' );
		}
		$state = match ( true ) {
			'paid' === ( $session['payment_status'] ?? null ) => NormalizedEvent::PAYMENT_PAID,
			'expired' === ( $session['status'] ?? null ) => NormalizedEvent::PAYMENT_EXPIRED,
			default => NormalizedEvent::PAYMENT_PENDING,
		};
		$mode = true === ( $session['livemode'] ?? null ) ? Mode::Live : Mode::Test;
		return $this->session_event( 'status:' . (string) $donation->gateway_payment_id . ':' . $state, $state, $mode, $session );
	}

	/**
	 * Loads the Checkout Session of a donation.
	 *
	 * @param Donation $donation Donation.
	 * @return array<string, mixed>
	 * @throws HttpError When the session cannot be loaded.
	 */
	private function session( Donation $donation ): array {
		$id = (string) $donation->gateway_payment_id;
		if ( 1 !== preg_match( self::SESSION_ID, $id ) ) {
			throw new HttpError( 'The donation has no Checkout Session.' );
		}
		$response = $this->api( 'GET', 'checkout/sessions/' . $id );
		if ( ! $response->ok() ) {
			throw new HttpError( 'Stripe returned HTTP ' . $response->status . ' for a Checkout Session.' );
		}
		return $response->json();
	}

	/**
	 * Refunds (part of) a paid donation.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount, null = the whole remaining amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		$remaining = $donation->charged_amount()->amount - $donation->refunded_amount;
		$amount    = $amount_halere ?? $remaining;
		if ( $amount <= 0 || $amount > $remaining ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'Stripe is not configured for the mode of this donation.', 'donate-cz' ) );
		}

		try {
			$intent = 1 === preg_match( self::INVOICE_ID, (string) $donation->gateway_payment_id ) ? $this->intent_of_invoice( (string) $donation->gateway_payment_id ) : ( $this->session( $donation )['payment_intent'] ?? null );
			if ( ! is_string( $intent ) || 1 !== preg_match( self::INTENT_ID, $intent ) ) {
				return RefundResult::failed( __( 'Stripe has no payment for this donation.', 'donate-cz' ) );
			}
			$response = $this->api(
				'POST',
				'refunds',
				array(
					'payment_intent' => $intent,
					'amount'         => $amount,
					'metadata'       => array( self::METADATA_KEY => $donation->public_id ),
				),
				'dcz-refund-' . $donation->public_id . '-' . $donation->refunded_amount . '-' . $amount
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return RefundResult::failed( __( 'Stripe could not be reached. Please try again later.', 'donate-cz' ) );
		}

		$refund = $response->json();
		$status = $refund['status'] ?? '';
		if ( ! $response->ok() || ! in_array( $status, array( 'succeeded', 'pending' ), true ) ) {
			/* translators: %s: error code from Stripe. */
			return RefundResult::failed( sprintf( __( 'Stripe refused the refund (%s).', 'donate-cz' ), $response->ok() ? (string) $status : self::error_code( $refund ) ) );
		}
		return RefundResult::ok( $amount, is_string( $refund['id'] ?? null ) ? $refund['id'] : '' );
	}

	/**
	 * Stripe Billing collects the monthly payments.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayNative;
	}

	/**
	 * Creates a Checkout Session in subscription mode with an inline monthly
	 * price (no Price objects to manage), spec 7.1.
	 *
	 * @param Subscription   $subscription Subscription (amount = monthly charge).
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'Stripe is not configured for this mode.' );
		}
		if ( $subscription->amount->amount < self::MIN_AMOUNT ) {
			return PaymentResult::error( 'amount_too_low', 'Below the Stripe minimum.' );
		}
		$metadata = array(
			self::SUBSCRIPTION_KEY => $subscription->public_id,
			'dcz_campaign'         => (string) $subscription->campaign_id,
		);
		$params   = array(
			'mode'                => 'subscription',
			'line_items'          => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( $subscription->amount->currency ),
						'unit_amount'  => $subscription->amount->amount,
						'recurring'    => array( 'interval' => 'month' ),
						'product_data' => array( 'name' => '' !== $context->description ? $context->description : 'Monthly donation' ),
					),
				),
			),
			'success_url'         => $context->return_url,
			'cancel_url'          => $context->cancel_url,
			'client_reference_id' => $initial->public_id,
			'locale'              => 'cs' === $context->language() ? 'cs' : 'auto',
			'expires_at'          => ( $this->clock )() + self::SESSION_LIFETIME,
			'metadata'            => $metadata + array( self::METADATA_KEY => $initial->public_id ),
			'subscription_data'   => array( 'metadata' => $metadata ),
		);
		if ( false !== filter_var( $context->email, FILTER_VALIDATE_EMAIL ) ) {
			$params['customer_email'] = $context->email;
		}
		return $this->checkout( $params, 'dcz-subscription-' . $subscription->public_id );
	}

	/**
	 * Stripe collects renewals itself.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		return PaymentResult::error( 'not_supported', 'Stripe collects renewals itself.' );
	}

	/**
	 * Changes the price of the only subscription item (POST /v1/subscriptions/{id}, no proration).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		$id = (string) $subscription->gateway_subscription_id;
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || 1 !== preg_match( self::SUBSCRIPTION_ID, $id ) ) {
			return false;
		}
		try {
			$current = $this->api( 'GET', 'subscriptions/' . $id );
			$items   = $current->json()['items']['data'] ?? null;
			// Plugin subscriptions have exactly one item.
			if ( ! $current->ok() || ! is_array( $items ) || 1 !== count( $items ) || ! is_array( $items[0] ) ) {
				return false;
			}
			$item    = (string) ( $items[0]['id'] ?? '' );
			$product = $items[0]['price']['product'] ?? '';
			$product = is_array( $product ) ? (string) ( $product['id'] ?? '' ) : (string) $product;
			if ( 1 !== preg_match( '/^si_[A-Za-z0-9]{1,250}$/D', $item ) || 1 !== preg_match( '/^prod_[A-Za-z0-9]{1,250}$/D', $product ) ) {
				return false;
			}
			// No proration: the new amount applies from the next invoice.
			$response = $this->api(
				'POST',
				'subscriptions/' . $id,
				array(
					'items'              => array(
						array(
							'id'         => $item,
							'price_data' => array(
								'currency'    => strtolower( $amount->currency ),
								'product'     => $product,
								'unit_amount' => (string) $amount->amount,
								'recurring'   => array( 'interval' => 'month' ),
							),
						),
					),
					'proration_behavior' => 'none',
				),
				// A fresh key: a later change back to an earlier amount must run again.
				'dcz-amount-' . $subscription->public_id . '-' . bin2hex( random_bytes( 8 ) )
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return false;
		}
		return $response->ok() && ( $response->json()['id'] ?? '' ) === $id;
	}

	/**
	 * Cancels the subscription immediately (DELETE /v1/subscriptions/{id}).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		$id = (string) $subscription->gateway_subscription_id;
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || 1 !== preg_match( self::SUBSCRIPTION_ID, $id ) ) {
			return false;
		}
		try {
			$response = $this->api( 'DELETE', 'subscriptions/' . $id );
		} catch ( HttpError $e ) {
			unset( $e );
			return false;
		}
		$status = $response->json()['status'] ?? '';
		// Already cancelled at Stripe counts as done.
		return ( $response->ok() && 'canceled' === $status ) || ( 404 === $response->status );
	}

	/**
	 * Event of a completed Checkout Session in subscription mode: links the
	 * Stripe subscription; the payment itself arrives as invoice.paid.
	 *
	 * @param string               $event_id     Event ID.
	 * @param Mode                 $mode         Mode.
	 * @param array<string, mixed> $session      Session object.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function subscription_session_event( string $event_id, Mode $mode, array $session, string $payload_hash ): NormalizedEvent {
		$public = $session['metadata'][ self::SUBSCRIPTION_KEY ] ?? '';
		$sub_id = is_string( $session['subscription'] ?? null ) ? $session['subscription'] : '';
		$ours   = is_string( $public ) && Uuid::is_valid( $public ) && 1 === preg_match( self::SUBSCRIPTION_ID, $sub_id );
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: $event_id,
			type: $ours ? NormalizedEvent::SUBSCRIPTION_ACTIVATED : NormalizedEvent::UNKNOWN,
			gateway_subscription_id: $ours ? $sub_id : null,
			mode: $mode,
			payload_hash: $payload_hash,
			subscription_public_id: $ours ? $public : null,
		);
	}

	/**
	 * Events of Stripe Billing: invoices and the end of a subscription.
	 *
	 * The subscription and its metadata are read from
	 * invoice.parent.subscription_details (API 2025-03-31.basil and later)
	 * with a fallback to the older top-level fields.
	 *
	 * @param string               $event_id     Event ID.
	 * @param string               $type         Stripe event type.
	 * @param Mode                 $mode         Mode.
	 * @param array<string, mixed> $data_object  Invoice or subscription object.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function billing_event( string $event_id, string $type, Mode $mode, array $data_object, string $payload_hash ): NormalizedEvent {
		if ( 'customer.subscription.deleted' === $type ) {
			$sub_id   = is_string( $data_object['id'] ?? null ) ? $data_object['id'] : '';
			$metadata = is_array( $data_object['metadata'] ?? null ) ? $data_object['metadata'] : array();
		} else {
			$details  = is_array( $data_object['parent']['subscription_details'] ?? null ) ? $data_object['parent']['subscription_details'] : ( is_array( $data_object['subscription_details'] ?? null ) ? $data_object['subscription_details'] : array() );
			$sub_id   = $details['subscription'] ?? $data_object['subscription'] ?? '';
			$sub_id   = is_string( $sub_id ) ? $sub_id : ( is_string( $sub_id['id'] ?? null ) ? $sub_id['id'] : '' );
			$metadata = is_array( $details['metadata'] ?? null ) ? $details['metadata'] : array();
		}
		$public = $metadata[ self::SUBSCRIPTION_KEY ] ?? '';
		$public = is_string( $public ) && Uuid::is_valid( $public ) ? $public : null;
		$sub_id = 1 === preg_match( self::SUBSCRIPTION_ID, $sub_id ) ? $sub_id : null;

		$normalized = match ( $type ) {
			'invoice.paid'                  => NormalizedEvent::SUBSCRIPTION_RENEWED,
			// The first payment failing inside Checkout is not a dunning case.
			'invoice.payment_failed'        => 'subscription_create' === ( $data_object['billing_reason'] ?? '' ) ? NormalizedEvent::UNKNOWN : NormalizedEvent::SUBSCRIPTION_PAYMENT_FAILED,
			'customer.subscription.deleted' => NormalizedEvent::SUBSCRIPTION_CANCELLED,
			default                         => NormalizedEvent::UNKNOWN,
		};
		if ( null === $public && null === $sub_id ) {
			$normalized = NormalizedEvent::UNKNOWN;
		}
		if ( NormalizedEvent::SUBSCRIPTION_RENEWED === $normalized && 0 === ( $data_object['amount_paid'] ?? 0 ) ) {
			$normalized = NormalizedEvent::UNKNOWN;
		}
		$invoice = is_string( $data_object['id'] ?? null ) && 1 === preg_match( self::INVOICE_ID, $data_object['id'] ) ? $data_object['id'] : null;
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: $event_id,
			type: $normalized,
			gateway_payment_id: str_starts_with( $type, 'invoice.' ) ? $invoice : null,
			gateway_subscription_id: $sub_id,
			amount: is_int( $data_object['amount_paid'] ?? null ) ? $data_object['amount_paid'] : null,
			currency: is_string( $data_object['currency'] ?? null ) ? strtoupper( $data_object['currency'] ) : null,
			mode: $mode,
			payload_hash: $payload_hash,
			failure_reason: 'customer.subscription.deleted' === $type ? 'gateway' : 'payment_failed',
			subscription_public_id: $public,
		);
	}

	/**
	 * Paid invoice of a payment intent (GET /v1/invoice_payments).
	 *
	 * @param string $intent Payment intent ID.
	 * @throws HttpError When Stripe cannot be reached.
	 */
	private function invoice_of_intent( string $intent ): string {
		if ( 1 !== preg_match( self::INTENT_ID, $intent ) ) {
			return '';
		}
		$response = $this->api(
			'GET',
			'invoice_payments',
			array(
				'payment' => array(
					'type'           => 'payment_intent',
					'payment_intent' => $intent,
				),
				'limit'   => 1,
			)
		);
		if ( ! $response->ok() ) {
			throw new HttpError( 'Stripe returned HTTP ' . $response->status . ' for invoice payments.' );
		}
		$invoice = $response->json()['data'][0]['invoice'] ?? '';
		$invoice = is_array( $invoice ) ? ( $invoice['id'] ?? '' ) : $invoice;
		return is_string( $invoice ) && 1 === preg_match( self::INVOICE_ID, $invoice ) ? $invoice : '';
	}

	/**
	 * Payment intent of a paid invoice (GET /v1/invoice_payments).
	 *
	 * @param string $invoice Invoice ID.
	 * @throws HttpError When Stripe cannot be reached.
	 */
	private function intent_of_invoice( string $invoice ): ?string {
		$response = $this->api(
			'GET',
			'invoice_payments',
			array(
				'invoice' => $invoice,
				'status'  => 'paid',
				'limit'   => 1,
			)
		);
		if ( ! $response->ok() ) {
			throw new HttpError( 'Stripe returned HTTP ' . $response->status . ' for invoice payments.' );
		}
		$intent = $response->json()['data'][0]['payment']['payment_intent'] ?? null;
		$intent = is_array( $intent ) ? ( $intent['id'] ?? null ) : $intent;
		return is_string( $intent ) ? $intent : null;
	}


	/**
	 * Calls the Stripe API.
	 *
	 * @param string               $method          HTTP method.
	 * @param string               $path            Path below /v1/ (validated by the callers).
	 * @param array<string, mixed> $params          Form parameters.
	 * @param string               $idempotency_key Idempotency key for POST requests.
	 * @throws HttpError On transport failures.
	 */
	private function api( string $method, string $path, array $params = array(), string $idempotency_key = '' ): HttpResponse {
		$headers = array(
			// HTTP Basic with the key as the user name (docs.stripe.com/api/authentication).
			// TODO(donate-cz): OVĚŘIT whether to pin a Stripe-Version header; the account default is used now. OPEN-QUESTIONS 45.
			'Authorization' => 'Basic ' . base64_encode( $this->api_key() . ':' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		);
		$body    = '';
		if ( 'POST' !== $method && array() !== $params ) {
			$path .= '?' . http_build_query( $params, '', '&' );
		}
		if ( 'POST' === $method ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body                    = http_build_query( $params, '', '&' );
			if ( '' !== $idempotency_key ) {
				$headers['Idempotency-Key'] = $idempotency_key;
			}
		}
		return $this->http->request( $method, self::API . $path, $headers, $body );
	}

	/**
	 * Error code from a Stripe error response (never the message).
	 *
	 * @param array<string, mixed> $body Decoded body.
	 */
	private static function error_code( array $body ): string {
		$error = is_array( $body['error'] ?? null ) ? $body['error'] : array();
		$code  = $error['code'] ?? $error['type'] ?? 'unknown';
		return is_string( $code ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', $code ), 0, 60 ) : 'unknown';
	}

	/**
	 * Whether a redirect URL points to Stripe over https.
	 *
	 * @param string $url URL from the API.
	 */
	public static function is_stripe_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || ! isset( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		return 'stripe.com' === $host || str_ends_with( $host, '.stripe.com' );
	}

	/**
	 * API key of the current mode.
	 */
	private function api_key(): string {
		return ( $this->secret )( self::secret_names( $this->mode )['key'] );
	}

	/**
	 * Webhook signing secret of the current mode.
	 */
	private function webhook_secret(): string {
		return ( $this->secret )( self::secret_names( $this->mode )['webhook'] );
	}
}
