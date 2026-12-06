<?php
/**
 * PayPal adapter (REST: Orders v2 and Subscriptions v1).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationType;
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
 * PayPal donations (spec 7.2).
 *
 * One-time: an order (intent CAPTURE) that the donor approves at PayPal;
 * the plugin captures it on the server, from the return or from the
 * CHECKOUT.ORDER.APPROVED webhook, never from the browser.
 *
 * Monthly: a product and one plan per amount (cached in the option
 * dcz_paypal_catalog), then a subscription with custom_id = our public ID.
 * PayPal collects the payments (PAYMENT.SALE.COMPLETED).
 *
 * Webhooks are verified by POST /v1/notifications/verify-webhook-signature
 * with the raw body passed back unchanged (PayPal requires this).
 *
 * Verified against developer.paypal.com on 2026-12-03: OAuth2 token call,
 * the Orders create body and experience_context fields, the "approve" link,
 * PayPal-Request-Id, products, plans with fixed_price, subscriptions with
 * custom_id, the cancel call, the verify-webhook-signature fields and the
 * event names. Not found in the documentation and marked OVĚŘIT: the capture
 * response fields, the PAYMENT.SALE.COMPLETED payload and CZK decimals.
 */
final class PayPalGateway implements GatewayInterface {

	public const ID = 'paypal';

	public const API_LIVE = 'https://api-m.paypal.com';
	public const API_TEST = 'https://api-m.sandbox.paypal.com';

	public const CATALOG_OPTION = 'dcz_paypal_catalog';

	private const ORDER_ID        = '/^[A-Z0-9]{1,36}$/D';
	private const SUBSCRIPTION_ID = '/^I-[A-Z0-9]{1,40}$/D';
	private const RESOURCE_ID     = '/^[A-Z0-9-]{1,64}$/D';

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http    HTTP client.
	 * @param TokenCache               $tokens  Access token cache.
	 * @param OptionStore              $options Plan cache.
	 * @param Mode                     $mode    Site payment mode.
	 * @param \Closure(string): string $secret  Secret reader (Settings::get_secret).
	 * @param string                   $brand   Brand name shown at PayPal (organization).
	 * @param int                      $failure_threshold Failed payments after which PayPal suspends (new plans).
	 * @param bool                     $price_override    Price each subscription with a plan override instead of a plan per amount (setting, off by default).
	 */
	public function __construct(
		private HttpClient $http,
		private TokenCache $tokens,
		private OptionStore $options,
		private Mode $mode,
		private \Closure $secret,
		private string $brand = '',
		private int $failure_threshold = 3,
		private bool $price_override = false,
	) {
		$this->failure_threshold = max( 1, min( 10, $failure_threshold ) );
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
		return 'PayPal';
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
		return array( 'paypal' );
	}

	/**
	 * Names of the stored secrets of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{client_id: string, client_secret: string, webhook_id: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'client_id'     => 'paypal_' . $mode->value . '_client_id',
			'client_secret' => 'paypal_' . $mode->value . '_client_secret',
			'webhook_id'    => 'paypal_' . $mode->value . '_webhook_id',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Client ID, secret and webhook ID of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$out = array();
		foreach ( self::secret_names( $this->mode ) as $name => $key ) {
			$out[] = Credentials::item( $this->settings_fields(), $key, $this->credential( $name ), true );
		}
		return $out;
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
				'key'         => $names['client_id'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Client ID (live)', 'donate-cz' ) : __( 'Client ID (sandbox)', 'donate-cz' ),
				'description' => __( 'From the REST API app in the PayPal developer dashboard.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['client_secret'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Secret (live)', 'donate-cz' ) : __( 'Secret (sandbox)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['webhook_id'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Webhook ID (live)', 'donate-cz' ) : __( 'Webhook ID (sandbox)', 'donate-cz' ),
				'description' => __( 'Add a webhook with the URL below to the app and subscribe to CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DECLINED, PAYMENT.CAPTURE.REFUNDED, BILLING.SUBSCRIPTION.ACTIVATED, BILLING.SUBSCRIPTION.CANCELLED, BILLING.SUBSCRIPTION.EXPIRED, BILLING.SUBSCRIPTION.SUSPENDED, BILLING.SUBSCRIPTION.PAYMENT.FAILED and PAYMENT.SALE.COMPLETED. Then paste its ID here.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * PayPal collects the monthly payments.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayNative;
	}

	/**
	 * Creates an order and returns the approval URL.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'PayPal is not configured for this mode.' );
		}
		$charged = $donation->charged_amount();
		$body    = array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array(
				array(
					'reference_id' => $donation->public_id,
					'custom_id'    => $donation->public_id,
					'invoice_id'   => 'dcz-' . $donation->public_id,
					'description'  => mb_substr( '' !== $context->description ? $context->description : 'Donation', 0, 127 ),
					'amount'       => array(
						'currency_code' => $charged->currency,
						'value'         => self::value( $charged->amount ),
					),
				),
			),
			'payment_source' => array(
				'paypal' => array(
					'experience_context' => array_filter(
						array(
							'brand_name'          => mb_substr( $this->brand, 0, 127 ),
							'locale'              => 'cs' === $context->language() ? 'cs-CZ' : 'en-US',
							'shipping_preference' => 'NO_SHIPPING',
							'user_action'         => 'PAY_NOW',
							'return_url'          => $context->return_url,
							'cancel_url'          => $context->cancel_url,
						)
					),
				),
			),
		);
		try {
			$response = $this->api( 'POST', '/v2/checkout/orders', $body, 'dcz-order-' . $donation->public_id );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$order = $response->json();
		if ( ! $response->ok() ) {
			return PaymentResult::error( 'paypal_' . self::error_code( $order ), 'PayPal refused the order (HTTP ' . $response->status . ').' );
		}
		$id  = is_string( $order['id'] ?? null ) ? $order['id'] : '';
		$url = self::approval_link( $order );
		if ( 1 !== preg_match( self::ORDER_ID, $id ) || '' === $url ) {
			return PaymentResult::error( 'paypal_unexpected_response', 'Unexpected PayPal order response.' );
		}
		return PaymentResult::redirect( $url, $id );
	}

	/**
	 * Starts a subscription on a plan for the monthly amount.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment (paid by the first PAYMENT.SALE.COMPLETED).
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'PayPal is not configured for this mode.' );
		}
		try {
			$override = $this->price_override;
			$plan     = $override ? $this->plan( 0, $subscription->amount->currency, $subscription->amount->amount ) : $this->plan( $subscription->amount->amount, $subscription->amount->currency );
			$body     = array(
				'plan_id'             => $plan,
				'custom_id'           => $subscription->public_id,
				// TODO(donate-cz): OVĚŘIT – application_context is marked deprecated without a documented replacement (OPEN-QUESTIONS).
				'application_context' => array_filter(
					array(
						'brand_name'          => mb_substr( $this->brand, 0, 127 ),
						'locale'              => 'cs' === $context->language() ? 'cs-CZ' : 'en-US',
						'shipping_preference' => 'NO_SHIPPING',
						'user_action'         => 'SUBSCRIBE_NOW',
						'return_url'          => $context->return_url,
						'cancel_url'          => $context->cancel_url,
					)
				),
			);
			if ( false !== filter_var( $context->email, FILTER_VALIDATE_EMAIL ) ) {
				$body['subscriber'] = array( 'email_address' => $context->email );
			}
			if ( $override ) {
				// One plan per currency, priced per subscription (owner decision, OPEN-QUESTIONS 62).
				// TODO(donate-cz): OVĚŘIT in the sandbox that a create-time plan override prices only
				// this subscription; until then the setting stays off by default (OPEN-QUESTIONS 73).
				$body['plan'] = array(
					'billing_cycles' => array(
						array(
							'sequence'       => 1,
							'total_cycles'   => 0,
							'pricing_scheme' => array(
								'fixed_price' => array(
									'value'         => self::value( $subscription->amount->amount ),
									'currency_code' => $subscription->amount->currency,
								),
							),
						),
					),
				);
			}
			$response = $this->api( 'POST', '/v1/billing/subscriptions', $body, 'dcz-subscription-' . $subscription->public_id );
			if ( $override && $response->status >= 400 && $response->status < 500 ) {
				// Refused override: fall back to a plan for this amount.
				unset( $body['plan'] );
				$body['plan_id'] = $this->plan( $subscription->amount->amount, $subscription->amount->currency );
				$response        = $this->api( 'POST', '/v1/billing/subscriptions', $body, 'dcz-subscription-' . $subscription->public_id . '-plan' );
			}
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$data = $response->json();
		if ( ! $response->ok() ) {
			return PaymentResult::error( 'paypal_' . self::error_code( $data ), 'PayPal refused the subscription (HTTP ' . $response->status . ').' );
		}
		$id  = is_string( $data['id'] ?? null ) ? $data['id'] : '';
		$url = self::approval_link( $data );
		if ( 1 !== preg_match( self::SUBSCRIPTION_ID, $id ) || '' === $url ) {
			return PaymentResult::error( 'paypal_unexpected_response', 'Unexpected PayPal subscription response.' );
		}
		return PaymentResult::redirect( $url, null, $id );
	}

	/**
	 * PayPal collects renewals itself.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		return PaymentResult::error( 'not_supported', 'PayPal collects renewals itself.' );
	}

	/**
	 * Not done in place: a revision needs the payer's consent at PayPal.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): ?bool {
		// A revision needs the payer's consent at PayPal; the plugin starts a
		// new subscription instead, which the donor approves the usual way.
		unset( $subscription, $amount );
		return null;
	}

	/**
	 * Cancels a subscription (POST /v1/billing/subscriptions/{id}/cancel).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		$id = (string) $subscription->gateway_subscription_id;
		if ( ! $this->is_configured() || $subscription->mode !== $this->mode || 1 !== preg_match( self::SUBSCRIPTION_ID, $id ) ) {
			return false;
		}
		try {
			$response = $this->api( 'POST', '/v1/billing/subscriptions/' . $id . '/cancel', array( 'reason' => 'Cancelled by the donor or the organization.' ) );
		} catch ( HttpError $e ) {
			unset( $e );
			return false;
		}
		return 204 === $response->status || $response->ok();
	}

	/**
	 * The donor came back (never a source of truth; the status query captures).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$public_id = Param::text( $request, 'donation' );
		return new ReturnResult( Uuid::is_valid( $public_id ) ? $public_id : '', '1' === Param::text( $request, 'cancelled' ) );
	}

	/**
	 * Verifies a webhook through PayPal and normalizes it.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request with the raw body.
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When PayPal does not confirm the signature.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'PayPal is not configured.' );
		}
		$body  = $request->get_body();
		$event = json_decode( $body, true, 64 );
		if ( ! is_array( $event ) || ! is_string( $event['id'] ?? null ) || ! is_string( $event['event_type'] ?? null ) || ! is_array( $event['resource'] ?? null ) ) {
			throw new InvalidNotification( 'Malformed PayPal event.' );
		}
		$this->verify( $request, $body );
		return array( $this->normalize( substr( $event['id'], 0, 191 ), $event['event_type'], $event['resource'], hash( 'sha256', $body ) ) );
	}

	/**
	 * Asks PayPal to verify the transmission signature.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $body    Raw body (JSON object, checked).
	 * @throws InvalidNotification When the headers are missing or PayPal answers anything but SUCCESS.
	 */
	private function verify( \WP_REST_Request $request, string $body ): void {
		$fields = array();
		foreach ( array(
			'auth_algo'         => 'paypal-auth-algo',
			'cert_url'          => 'paypal-cert-url',
			'transmission_id'   => 'paypal-transmission-id',
			'transmission_sig'  => 'paypal-transmission-sig',
			'transmission_time' => 'paypal-transmission-time',
		) as $field => $header ) {
			$value = trim( (string) $request->get_header( $header ) );
			if ( '' === $value || strlen( $value ) > 2000 ) {
				throw new InvalidNotification( 'Missing PayPal signature headers.' );
			}
			$fields[ $field ] = $value;
		}
		$fields['webhook_id'] = $this->credential( 'webhook_id' );

		// The event goes back byte for byte: re-encoding can break verification.
		$payload = substr( (string) wp_json_encode( $fields ), 0, -1 ) . ',"webhook_event":' . $body . '}';
		try {
			$response = $this->api( 'POST', '/v1/notifications/verify-webhook-signature', array(), '', $payload );
		} catch ( HttpError $e ) {
			throw new InvalidNotification( 'PayPal verification unavailable.' );
		}
		if ( ! $response->ok() || 'SUCCESS' !== ( $response->json()['verification_status'] ?? '' ) ) {
			throw new InvalidNotification( 'PayPal did not confirm the signature.' );
		}
	}

	/**
	 * Maps a verified event.
	 *
	 * @param string               $event_id     Event ID.
	 * @param string               $type         PayPal event type.
	 * @param array<string, mixed> $data         Event resource.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function normalize( string $event_id, string $type, array $data, string $payload_hash ): NormalizedEvent {
		switch ( $type ) {
			case 'CHECKOUT.ORDER.APPROVED':
				// The donor approved but may never return: capture now.
				$order = is_string( $data['id'] ?? null ) ? $data['id'] : '';
				if ( 1 !== preg_match( self::ORDER_ID, $order ) ) {
					break;
				}
				return $this->order_event( $event_id, $this->capture_order( $order ), $payload_hash );

			case 'PAYMENT.CAPTURE.COMPLETED':
			case 'PAYMENT.CAPTURE.DECLINED':
			case 'PAYMENT.CAPTURE.DENIED':
				$order = $data['supplementary_data']['related_ids']['order_id'] ?? '';
				if ( ! is_string( $order ) || 1 !== preg_match( self::ORDER_ID, $order ) ) {
					break;
				}
				return $this->capture_event( $event_id, $order, $data, 'PAYMENT.CAPTURE.COMPLETED' === $type ? null : NormalizedEvent::PAYMENT_FAILED, $payload_hash );

			case 'PAYMENT.CAPTURE.REFUNDED':
				// TODO(donate-cz): OVĚŘIT custom_id and seller_payable_breakdown.total_refunded_amount in the refund resource (OPEN-QUESTIONS).
				$public = $data['custom_id'] ?? '';
				$total  = self::halere( $data['seller_payable_breakdown']['total_refunded_amount']['value'] ?? null );
				if ( ! is_string( $public ) || ! Uuid::is_valid( $public ) || null === $total ) {
					break;
				}
				return new NormalizedEvent(
					gateway: self::ID,
					event_id: $event_id,
					type: NormalizedEvent::PAYMENT_REFUNDED,
					donation_public_id: $public,
					currency: self::currency( $data['seller_payable_breakdown']['total_refunded_amount'] ?? null ),
					mode: $this->mode,
					refunded_amount: $total,
					payload_hash: $payload_hash,
				);

			case 'PAYMENT.SALE.COMPLETED':
				// TODO(donate-cz): OVĚŘIT the sale fields (id, billing_agreement_id, custom, amount.total, amount.currency) in a sandbox event (OPEN-QUESTIONS).
				$sale   = is_string( $data['id'] ?? null ) && 1 === preg_match( self::RESOURCE_ID, $data['id'] ) ? $data['id'] : null;
				$sub_id = is_string( $data['billing_agreement_id'] ?? null ) && 1 === preg_match( self::SUBSCRIPTION_ID, $data['billing_agreement_id'] ) ? $data['billing_agreement_id'] : null;
				$public = is_string( $data['custom'] ?? null ) && Uuid::is_valid( $data['custom'] ) ? $data['custom'] : null;
				if ( null === $sale || ( null === $sub_id && null === $public ) ) {
					break;
				}
				return new NormalizedEvent(
					gateway: self::ID,
					event_id: $event_id,
					type: NormalizedEvent::SUBSCRIPTION_RENEWED,
					gateway_payment_id: 'sale:' . $sale,
					gateway_subscription_id: $sub_id,
					amount: self::halere( $data['amount']['total'] ?? null ),
					currency: is_string( $data['amount']['currency'] ?? null ) ? strtoupper( $data['amount']['currency'] ) : null,
					mode: $this->mode,
					payload_hash: $payload_hash,
					subscription_public_id: $public,
				);

			case 'BILLING.SUBSCRIPTION.ACTIVATED':
			case 'BILLING.SUBSCRIPTION.CANCELLED':
			case 'BILLING.SUBSCRIPTION.EXPIRED':
			case 'BILLING.SUBSCRIPTION.SUSPENDED':
			case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
				$sub_id = is_string( $data['id'] ?? null ) && 1 === preg_match( self::SUBSCRIPTION_ID, $data['id'] ) ? $data['id'] : null;
				$public = is_string( $data['custom_id'] ?? null ) && Uuid::is_valid( $data['custom_id'] ) ? $data['custom_id'] : null;
				if ( null === $sub_id ) {
					break;
				}
				return new NormalizedEvent(
					gateway: self::ID,
					event_id: $event_id,
					// PayPal suspends after payment_failure_threshold failures: the plugin
					// ends the subscription, and SubscriptionService cancels it at PayPal.
					type: match ( $type ) {
						'BILLING.SUBSCRIPTION.ACTIVATED'     => NormalizedEvent::SUBSCRIPTION_ACTIVATED,
						'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => NormalizedEvent::SUBSCRIPTION_PAYMENT_FAILED,
						default                               => NormalizedEvent::SUBSCRIPTION_CANCELLED,
					},
					gateway_subscription_id: $sub_id,
					mode: $this->mode,
					payload_hash: $payload_hash,
					failure_reason: in_array( $type, array( 'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED' ), true ) ? 'payment_failed' : 'gateway',
					subscription_public_id: $public,
				);
		}
		return new NormalizedEvent( gateway: self::ID, event_id: $event_id, type: NormalizedEvent::UNKNOWN, mode: $this->mode, payload_hash: $payload_hash );
	}

	/**
	 * State of a donation's order; an approved order is captured.
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When PayPal cannot be reached.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$order = (string) $donation->gateway_payment_id;
		if ( 1 !== preg_match( self::ORDER_ID, $order ) ) {
			// Subscriptions: the first payment arrives as PAYMENT.SALE.COMPLETED.
			return new NormalizedEvent( gateway: self::ID, event_id: 'status:' . $donation->public_id . ':pending', type: NormalizedEvent::PAYMENT_PENDING, donation_public_id: $donation->public_id, mode: $this->mode );
		}
		$response = $this->api( 'GET', '/v2/checkout/orders/' . $order );
		if ( ! $response->ok() ) {
			throw new HttpError( 'PayPal returned HTTP ' . $response->status . ' for an order.' );
		}
		$data = $response->json();
		if ( 'APPROVED' === ( $data['status'] ?? '' ) ) {
			$data = $this->capture_order( $order );
		}
		return $this->order_event( 'status:' . $order, $data, '' );
	}

	/**
	 * Captures an approved order (idempotent through PayPal-Request-Id).
	 *
	 * @param string $order Order ID.
	 * @return array<string, mixed> Order after the capture.
	 * @throws HttpError When PayPal cannot be reached.
	 */
	private function capture_order( string $order ): array {
		$response = $this->api( 'POST', '/v2/checkout/orders/' . $order . '/capture', array(), 'dcz-capture-' . $order, '{}' );
		$data     = $response->json();
		if ( 422 === $response->status && 'ORDER_ALREADY_CAPTURED' === self::error_code( $data ) ) {
			$response = $this->api( 'GET', '/v2/checkout/orders/' . $order );
			$data     = $response->json();
		}
		if ( ! $response->ok() ) {
			throw new HttpError( 'PayPal returned HTTP ' . $response->status . ' for a capture.' );
		}
		return $data;
	}

	/**
	 * Event from an order object (after GET or capture).
	 *
	 * TODO(donate-cz): OVĚŘIT purchase_units[].payments.captures[] in the capture response (OPEN-QUESTIONS).
	 *
	 * @param string               $event_id     Event ID (the state is appended for status queries).
	 * @param array<string, mixed> $order        Order.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function order_event( string $event_id, array $order, string $payload_hash ): NormalizedEvent {
		$id      = is_string( $order['id'] ?? null ) && 1 === preg_match( self::ORDER_ID, $order['id'] ) ? $order['id'] : '';
		$unit    = is_array( $order['purchase_units'][0] ?? null ) ? $order['purchase_units'][0] : array();
		$capture = is_array( $unit['payments']['captures'][0] ?? null ) ? $unit['payments']['captures'][0] : array();
		$status  = (string) ( $order['status'] ?? '' );
		$forced  = 'VOIDED' === $status ? NormalizedEvent::PAYMENT_CANCELLED : null;
		if ( '' === $id ) {
			return new NormalizedEvent( gateway: self::ID, event_id: $event_id, type: NormalizedEvent::UNKNOWN, mode: $this->mode, payload_hash: $payload_hash );
		}
		$event = $this->capture_event( $event_id, $id, $capture + array( 'custom_id' => $unit['custom_id'] ?? $unit['reference_id'] ?? null ), $forced, $payload_hash );
		if ( str_starts_with( $event_id, 'status:' ) ) {
			$event = new NormalizedEvent(
				gateway: $event->gateway,
				event_id: substr( $event_id . ':' . $event->type, 0, 191 ),
				type: $event->type,
				donation_public_id: $event->donation_public_id,
				gateway_payment_id: $event->gateway_payment_id,
				amount: $event->amount,
				currency: $event->currency,
				mode: $event->mode,
				failure_reason: $event->failure_reason,
			);
		}
		return $event;
	}

	/**
	 * Event from a capture.
	 *
	 * @param string               $event_id     Event ID.
	 * @param string               $order        Order ID (our gateway_payment_id).
	 * @param array<string, mixed> $capture      Capture resource.
	 * @param string|null          $forced       Type to use instead of the capture status.
	 * @param string               $payload_hash Hash of the raw body.
	 */
	private function capture_event( string $event_id, string $order, array $capture, ?string $forced, string $payload_hash ): NormalizedEvent {
		$type = $forced ?? match ( $capture['status'] ?? '' ) {
			'COMPLETED'                      => NormalizedEvent::PAYMENT_PAID,
			'DECLINED', 'FAILED'             => NormalizedEvent::PAYMENT_FAILED,
			default                          => NormalizedEvent::PAYMENT_PENDING,
		};
		$public = is_string( $capture['custom_id'] ?? null ) && Uuid::is_valid( $capture['custom_id'] ) ? $capture['custom_id'] : null;
		// Capture status_details.reason when PayPal gives one, else the status.
		$reason = is_string( $capture['status_details']['reason'] ?? null ) ? $capture['status_details']['reason'] : ( is_string( $capture['status'] ?? null ) ? $capture['status'] : 'voided' );
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: $event_id,
			type: $type,
			donation_public_id: $public,
			gateway_payment_id: $order,
			amount: self::halere( $capture['amount']['value'] ?? null ),
			currency: self::currency( $capture['amount'] ?? null ),
			mode: $this->mode,
			payload_hash: $payload_hash,
			failure_reason: FailureReason::for_event( $type, 'paypal', $reason ),
		);
	}

	/**
	 * Refunds (part of) a one-time donation through its capture.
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
		$order = (string) $donation->gateway_payment_id;
		if ( DonationType::OneTime !== $donation->type || 1 !== preg_match( self::ORDER_ID, $order ) ) {
			return RefundResult::failed( __( 'Payments of monthly PayPal donations can only be refunded in the PayPal account.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'PayPal is not configured for the mode of this donation.', 'donate-cz' ) );
		}
		try {
			$response = $this->api( 'GET', '/v2/checkout/orders/' . $order );
			$capture  = $response->json()['purchase_units'][0]['payments']['captures'][0]['id'] ?? '';
			if ( ! $response->ok() || ! is_string( $capture ) || 1 !== preg_match( self::RESOURCE_ID, $capture ) ) {
				return RefundResult::failed( __( 'PayPal has no payment for this donation.', 'donate-cz' ) );
			}
			$response = $this->api(
				'POST',
				'/v2/payments/captures/' . $capture . '/refund',
				array(
					'amount'    => array(
						'value'         => self::value( $amount ),
						'currency_code' => $donation->amount->currency,
					),
					'custom_id' => $donation->public_id,
				),
				'dcz-refund-' . $donation->public_id . '-' . $donation->refunded_amount . '-' . $amount
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return RefundResult::failed( __( 'PayPal could not be reached. Please try again later.', 'donate-cz' ) );
		}
		$refund = $response->json();
		$status = $refund['status'] ?? '';
		if ( ! $response->ok() || ! in_array( $status, array( 'COMPLETED', 'PENDING' ), true ) ) {
			/* translators: %s: error code from PayPal. */
			return RefundResult::failed( sprintf( __( 'PayPal refused the refund (%s).', 'donate-cz' ), $response->ok() ? (string) $status : self::error_code( $refund ) ) );
		}
		return RefundResult::ok( $amount, is_string( $refund['id'] ?? null ) ? $refund['id'] : '' );
	}

	/**
	 * Plan for a monthly amount: created once, then reused (spec 7.2). With
	 * $amount 0 the base plan of the currency for price overrides, created
	 * with $price as its own price. The failure threshold is part of the key,
	 * so a changed setting applies to plans created afterwards.
	 *
	 * @param int    $amount   Amount in haléře (0 = base plan).
	 * @param string $currency Currency.
	 * @param int    $price    Price of a new base plan in haléře.
	 * @throws HttpError When the product or plan cannot be created.
	 */
	private function plan( int $amount, string $currency, int $price = 0 ): string {
		$catalog = $this->options->get( self::CATALOG_OPTION, array() );
		$catalog = is_array( $catalog ) ? $catalog : array();
		$scope   = $this->mode->value . '|' . hash( 'sha256', $this->credential( 'client_id' ) );
		$key     = $currency . ':' . ( 0 === $amount ? 'base' : (string) $amount ) . ( 3 === $this->failure_threshold ? '' : ':f' . $this->failure_threshold );
		$amount  = 0 === $amount ? $price : $amount;
		$plan    = $catalog[ $scope ]['plans'][ $key ] ?? '';
		if ( is_string( $plan ) && 1 === preg_match( '/^P-[A-Z0-9]{1,40}$/D', $plan ) ) {
			return $plan;
		}

		$product = $catalog[ $scope ]['product'] ?? '';
		if ( ! is_string( $product ) || 1 !== preg_match( '/^PROD-[A-Z0-9]{1,40}$/D', $product ) ) {
			$response = $this->api(
				'POST',
				'/v1/catalogs/products',
				array(
					'name' => mb_substr( '' !== $this->brand ? $this->brand . ' – donations' : 'Donations', 0, 127 ),
					'type' => 'SERVICE',
				),
				'dcz-product-' . substr( hash( 'sha256', $scope ), 0, 32 )
			);
			$product  = $response->json()['id'] ?? '';
			if ( ! $response->ok() || ! is_string( $product ) || 1 !== preg_match( '/^PROD-[A-Z0-9]{1,40}$/D', $product ) ) {
				throw new HttpError( 'PayPal product could not be created (HTTP ' . $response->status . ').' );
			}
			$catalog[ $scope ]['product'] = $product;
			$this->options->set( self::CATALOG_OPTION, $catalog, false );
		}

		$response = $this->api(
			'POST',
			'/v1/billing/plans',
			array(
				'product_id'          => $product,
				'name'                => 'Monthly donation ' . self::value( $amount ) . ' ' . $currency,
				'status'              => 'ACTIVE',
				'billing_cycles'      => array(
					array(
						'frequency'      => array(
							'interval_unit'  => 'MONTH',
							'interval_count' => 1,
						),
						'tenure_type'    => 'REGULAR',
						'sequence'       => 1,
						'total_cycles'   => 0,
						'pricing_scheme' => array(
							'fixed_price' => array(
								'value'         => self::value( $amount ),
								'currency_code' => $currency,
							),
						),
					),
				),
				'payment_preferences' => array(
					'auto_bill_outstanding'     => true,
					'payment_failure_threshold' => $this->failure_threshold,
				),
			),
			'dcz-plan-' . substr( hash( 'sha256', $scope . '|' . $key ), 0, 32 )
		);
		$plan     = $response->json()['id'] ?? '';
		if ( ! $response->ok() || ! is_string( $plan ) || 1 !== preg_match( '/^P-[A-Z0-9]{1,40}$/D', $plan ) ) {
			throw new HttpError( 'PayPal plan could not be created (HTTP ' . $response->status . ').' );
		}
		$catalog[ $scope ]['plans'][ $key ] = $plan;
		$this->options->set( self::CATALOG_OPTION, $catalog, false );
		return $plan;
	}

	/**
	 * Calls the API with a bearer token (one retry with a fresh token).
	 *
	 * @param string               $method          HTTP method.
	 * @param string               $path            Path (built by this class).
	 * @param array<string, mixed> $params          JSON body.
	 * @param string               $idempotency_key PayPal-Request-Id.
	 * @param string|null          $raw             Raw JSON body instead of $params.
	 * @throws HttpError On transport errors or missing credentials.
	 */
	private function api( string $method, string $path, array $params = array(), string $idempotency_key = '', ?string $raw = null ): HttpResponse {
		$response = null;
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$headers = array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $this->token( $attempt > 0 ),
			);
			$body    = '';
			if ( 'POST' === $method ) {
				$headers['Content-Type'] = 'application/json';
				$body                    = $raw ?? (string) wp_json_encode( array() === $params ? new \stdClass() : $params );
				if ( '' !== $idempotency_key ) {
					$headers['PayPal-Request-Id'] = $idempotency_key;
				}
			}
			$response = $this->http->request( $method, $this->base() . $path, $headers, $body );
			if ( 401 !== $response->status ) {
				return $response;
			}
		}
		return $response;
	}

	/**
	 * OAuth2 access token (POST /v1/oauth2/token, cached).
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
			$this->base() . '/v1/oauth2/token',
			array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'Authorization' => 'Basic ' . base64_encode( $this->credential( 'client_id' ) . ':' . $this->credential( 'client_secret' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
			),
			'grant_type=client_credentials'
		);
		$data     = $response->json();
		$token    = is_string( $data['access_token'] ?? null ) ? $data['access_token'] : '';
		if ( ! $response->ok() || '' === $token ) {
			throw new HttpError( 'PayPal refused the credentials (HTTP ' . $response->status . ').' );
		}
		$this->tokens->set( $key, $token, max( 60, min( 28800, ( is_int( $data['expires_in'] ?? null ) ? $data['expires_in'] : 3600 ) - 300 ) ) );
		return $token;
	}

	/**
	 * API base of the current mode.
	 */
	private function base(): string {
		// TODO(donate-cz): OVĚŘIT – the live base URL is not spelled out in the docs read (OPEN-QUESTIONS).
		return Mode::Live === $this->mode ? self::API_LIVE : self::API_TEST;
	}

	/**
	 * Approval link of an order or subscription ("approve" or "payer-action"), PayPal hosts only.
	 *
	 * @param array<string, mixed> $data Response.
	 */
	private static function approval_link( array $data ): string {
		foreach ( is_array( $data['links'] ?? null ) ? $data['links'] : array() as $link ) {
			$rel  = is_array( $link ) ? ( $link['rel'] ?? '' ) : '';
			$href = is_array( $link ) && is_string( $link['href'] ?? null ) ? $link['href'] : '';
			if ( in_array( $rel, array( 'approve', 'payer-action' ), true ) && self::is_paypal_url( $href ) ) {
				return $href;
			}
		}
		return '';
	}

	/**
	 * Whether a URL points to PayPal over https.
	 *
	 * @param string $url URL.
	 */
	public static function is_paypal_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || ! isset( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		return 'paypal.com' === $host || str_ends_with( $host, '.paypal.com' );
	}

	/**
	 * Haléře to a PayPal decimal string ("500.00").
	 *
	 * TODO(donate-cz): OVĚŘIT that PayPal accepts two decimals for CZK (not listed as zero-decimal; OPEN-QUESTIONS).
	 *
	 * @param int $amount Haléře.
	 */
	public static function value( int $amount ): string {
		return sprintf( '%d.%02d', intdiv( $amount, 100 ), $amount % 100 );
	}

	/**
	 * PayPal decimal string to haléře, or null when malformed.
	 *
	 * @param mixed $value Value from PayPal.
	 */
	public static function halere( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{1,10})(?:\.(\d{1,2}))?$/D', $value, $m ) ) {
			return null;
		}
		return (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '0', 2, '0' );
	}

	/**
	 * Currency of a PayPal money object.
	 *
	 * @param mixed $money Money object.
	 */
	private static function currency( mixed $money ): ?string {
		return is_array( $money ) && is_string( $money['currency_code'] ?? null ) ? strtoupper( $money['currency_code'] ) : null;
	}

	/**
	 * Error name from a PayPal error body (never the message).
	 *
	 * @param array<string, mixed> $body Decoded body.
	 */
	private static function error_code( array $body ): string {
		$code = $body['details'][0]['issue'] ?? $body['name'] ?? $body['error'] ?? 'unknown';
		return is_string( $code ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '', $code ), 0, 60 ) : 'unknown';
	}

	/**
	 * A credential of the current mode.
	 *
	 * @param string $name client_id, client_secret or webhook_id.
	 */
	private function credential( string $name ): string {
		$names = self::secret_names( $this->mode );
		return trim( ( $this->secret )( $names[ $name ] ) );
	}
}
