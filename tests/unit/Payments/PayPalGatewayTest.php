<?php
/**
 * PayPal adapter (Orders v2, Subscriptions, webhook verification).
 *
 * Threat model rows (spec 23.1): forged webhook (PayPal postback with the
 * unchanged body), capture from the browser (only server-side), amount
 * manipulation, open redirect from the API response, duplicated plans and
 * captures (request IDs), secrets in errors.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class PayPalGatewayTest extends WpTestCase {

	private DonationFlow $f;
	private PayPalGateway $paypal;

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->paypal = $this->f->with_paypal();
	}

	private function token(): void {
		if ( array() === $this->f->token_cache->items ) {
			$this->f->http->reply(
				array(
					'access_token' => 'fake-' . 'paypal-token',
					'token_type'   => 'Bearer',
					'expires_in'   => 32400,
				)
			);
		}
	}

	/**
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function donate( array $overrides = array() ): Donation {
		$this->token();
		$this->f->http->reply(
			array(
				'id'     => '5O190127TN364715T',
				'status' => 'PAYER_ACTION_REQUIRED',
				'links'  => array(
					array(
						'href' => 'https://api-m.sandbox.paypal.com/v2/checkout/orders/5O190127TN364715T',
						'rel'  => 'self',
					),
					array(
						'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=5O190127TN364715T',
						'rel'  => 'payer-action',
					),
				),
			)
		);
		$out = $this->f->service->create( $this->f->input( array( 'method' => 'paypal' ) + $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		return $this->f->store->only();
	}

	/**
	 * @param string               $type  Event type.
	 * @param array<string, mixed> $data  Resource.
	 * @param string               $id    Event ID.
	 */
	private static function webhook( string $type, array $data, string $id = 'WH-58D329510W468432D-8HN650336L201105X' ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/paypal' );
		$request->set_param( 'gateway', 'paypal' );
		$request->set_header( 'content-type', 'application/json' );
		foreach ( array(
			'paypal-auth-algo'         => 'SHA256withRSA',
			'paypal-cert-url'          => 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77',
			'paypal-transmission-id'   => '103e3700-8b0c-11eb-9123-b1b2c1d1e1f1',
			'paypal-transmission-sig'  => 'iCZK8zK6Ki4bNXUdOd1AnGy9GgmvYuNSPdfJdPrGiwrqA==',
			'paypal-transmission-time' => '2026-12-03T10:00:00Z',
		) as $header => $value ) {
			$request->set_header( $header, $value );
		}
		// Unusual spacing: verification must pass the body on byte for byte.
		$request->set_body( '{"id": "' . $id . '", "event_type": "' . $type . '", "resource": ' . json_encode( $data ) . '}' );
		return $request;
	}

	/**
	 * Order after a capture.
	 *
	 * @return array<string, mixed>
	 */
	private static function captured( string $public_id, string $status = 'COMPLETED', string $value = '500.00' ): array {
		return array(
			'id'             => '5O190127TN364715T',
			'status'         => 'COMPLETED',
			'purchase_units' => array(
				array(
					'reference_id' => $public_id,
					'custom_id'    => $public_id,
					'payments'     => array(
						'captures' => array(
							array(
								'id'     => '3C679366HH908993F',
								'status' => $status,
								'amount' => array(
									'currency_code' => 'CZK',
									'value'         => $value,
								),
							),
						),
					),
				),
			),
		);
	}

	public function test_order_is_created_on_the_server(): void {
		$donation = $this->donate();
		$this->assertSame( '5O190127TN364715T', $donation->gateway_payment_id );

		$token = $this->f->http->requests[0];
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v1/oauth2/token', $token['url'] );
		$this->assertSame( 'grant_type=client_credentials', $token['body'] );
		$this->assertSame( 'Basic ' . base64_encode( 'paypal-client:paypal-secret' ), $token['headers']['Authorization'] );

		$create = $this->f->http->requests[1];
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v2/checkout/orders', $create['url'] );
		$this->assertSame( 'dcz-order-' . $donation->public_id, $create['headers']['PayPal-Request-Id'] );
		$body = json_decode( $create['body'], true );
		$this->assertSame( 'CAPTURE', $body['intent'] );
		$this->assertSame(
			array(
				'currency_code' => 'CZK',
				'value'         => '500.00',
			),
			$body['purchase_units'][0]['amount']
		);
		$this->assertSame( $donation->public_id, $body['purchase_units'][0]['custom_id'] );
		$this->assertSame( 'NO_SHIPPING', $body['payment_source']['paypal']['experience_context']['shipping_preference'] );
		$this->assertSame( 'cs-CZ', $body['payment_source']['paypal']['experience_context']['locale'] );
		$this->assertSame( 'Spolek', $body['payment_source']['paypal']['experience_context']['brand_name'] );
	}

	public function test_approval_link_to_another_host_is_refused(): void {
		$this->token();
		$this->f->http->reply(
			array(
				'id'    => '5O190127TN364715T',
				'links' => array(
					array(
						'href' => 'https://paypal.com.evil.example/checkoutnow',
						'rel'  => 'payer-action',
					),
				),
			)
		);
		$out = $this->f->service->create( $this->f->input( array( 'method' => 'paypal' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $out->status );
		$this->assertFalse( PayPalGateway::is_paypal_url( 'http://www.paypal.com/x' ), 'Plain http.' );
		$this->assertTrue( PayPalGateway::is_paypal_url( 'https://www.sandbox.paypal.com/x' ) );
	}

	public function test_approved_order_is_captured_from_the_verified_webhook(): void {
		$donation = $this->donate();
		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		$this->f->http->reply( self::captured( $donation->public_id ), 201 );
		$request = self::webhook(
			'CHECKOUT.ORDER.APPROVED',
			array(
				'id'     => '5O190127TN364715T',
				'status' => 'APPROVED',
			)
		);
		$events  = $this->paypal->handle_webhook( $request );

		$verify = $this->f->http->requests[2];
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature', $verify['url'] );
		$this->assertStringEndsWith( '"webhook_event":' . $request->get_body() . '}', $verify['body'], 'Raw body is passed back unchanged.' );
		$sent = json_decode( $verify['body'], true );
		$this->assertSame( 'WH-1AB23456CD789012E-34F56789GH012345J', $sent['webhook_id'] );
		$this->assertSame( 'SHA256withRSA', $sent['auth_algo'] );

		$capture = $this->f->http->requests[3];
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v2/checkout/orders/5O190127TN364715T/capture', $capture['url'] );
		$this->assertSame( 'dcz-capture-5O190127TN364715T', $capture['headers']['PayPal-Request-Id'] );

		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $events[0]->type );
		$this->assertSame( 50000, $events[0]->amount );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $events[0] ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
	}

	public function test_capture_with_a_lower_amount_is_not_accepted(): void {
		$donation = $this->donate();
		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		$this->f->http->reply( self::captured( $donation->public_id, 'COMPLETED', '5.00' ), 201 );
		$events = $this->paypal->handle_webhook( self::webhook( 'CHECKOUT.ORDER.APPROVED', array( 'id' => '5O190127TN364715T' ) ) );
		$this->assertNotSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $events[0] ) );
		$this->assertNotSame( DonationStatus::Paid, $this->f->store->only()->status );
	}

	public function test_unverified_webhook_is_rejected(): void {
		$this->donate();
		$this->f->http->reply( array( 'verification_status' => 'FAILURE' ) );
		try {
			$this->paypal->handle_webhook( self::webhook( 'PAYMENT.CAPTURE.COMPLETED', array( 'id' => '1' ) ) );
			$this->fail( 'Accepted.' );
		} catch ( InvalidNotification $e ) {
			$this->assertCount( 3, $this->f->http->requests, 'Nothing is captured.' );
		}
	}

	public function test_webhook_without_signature_headers_never_reaches_paypal(): void {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/paypal' );
		$request->set_body( '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.COMPLETED","resource":{}}' );
		$this->expectException( InvalidNotification::class );
		try {
			$this->paypal->handle_webhook( $request );
		} finally {
			$this->assertSame( array(), $this->f->http->requests );
		}
	}

	public function test_status_query_captures_an_approved_order(): void {
		$donation = $this->donate();
		$this->f->http->reply(
			array(
				'id'     => '5O190127TN364715T',
				'status' => 'APPROVED',
			)
		);
		$this->f->http->reply(
			array(
				'name'    => 'UNPROCESSABLE_ENTITY',
				'details' => array( array( 'issue' => 'ORDER_ALREADY_CAPTURED' ) ),
			),
			422
		);
		$this->f->http->reply( self::captured( $donation->public_id ) );
		$event = $this->paypal->fetch_status( $donation );
		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $event->type );
		$this->assertStringStartsWith( 'status:5O190127TN364715T:', $event->event_id );
		$this->assertSame( 'GET', end( $this->f->http->requests )['method'], 'Already captured: the order is read again.' );
	}

	public function test_refund_goes_through_the_capture(): void {
		$donation         = $this->donate();
		$donation->status = DonationStatus::Paid;
		$this->f->http->reply( self::captured( $donation->public_id ) );
		$this->f->http->reply(
			array(
				'id'     => '1JU08902781691411',
				'status' => 'COMPLETED',
			),
			201
		);
		$result = $this->paypal->refund( $donation, 20000 );
		$this->assertTrue( $result->success );
		$request = end( $this->f->http->requests );
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v2/payments/captures/3C679366HH908993F/refund', $request['url'] );
		$this->assertSame(
			array(
				'value'         => '200.00',
				'currency_code' => 'CZK',
			),
			json_decode( $request['body'], true )['amount']
		);
		$this->assertStringStartsWith( 'dcz-refund-', $request['headers']['PayPal-Request-Id'] );
	}

	/**
	 * Creates a monthly PayPal donation (scripts product, plan and subscription).
	 */
	/**
	 * Starts a monthly PayPal donation with scripted PayPal answers.
	 *
	 * @param bool                 $catalog_cached Product and plan already known.
	 * @param array<string, mixed> $overrides      Form field overrides.
	 */
	private function subscribe( bool $catalog_cached = false, array $overrides = array() ): void {
		$this->token();
		if ( ! $catalog_cached ) {
			$this->f->http->reply( array( 'id' => 'PROD-5FD60555F23244316' ), 201 );
			$this->f->http->reply(
				array(
					'id'     => 'P-5ML4271244454362WXNWU5NQ',
					'status' => 'ACTIVE',
				),
				201
			);
		}
		$this->f->http->reply(
			array(
				'id'     => 'I-BW452GLLEP1G',
				'status' => 'APPROVAL_PENDING',
				'links'  => array(
					array(
						'href' => 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-2M539689T3856352J',
						'rel'  => 'approve',
					),
				),
			),
			201
		);
		$out = $this->f->service->create(
			$this->f->input(
				array_merge(
					array(
						'method'    => 'paypal',
						'frequency' => 'monthly',
					),
					$overrides
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
	}

	public function test_monthly_amount_is_rounded_to_whole_tens(): void {
		$this->subscribe( false, array( 'amount' => 25500 ) );
		$this->assertSame( 26000, $this->f->store->only_subscription()->amount->amount );
		$this->assertSame( 26000, $this->f->store->only()->amount->amount );
		$plan = json_decode( $this->f->http->requests[2]['body'], true );
		$this->assertSame( '260.00', $plan['billing_cycles'][0]['pricing_scheme']['fixed_price']['value'] );
		$this->assertSame( 3, $plan['payment_preferences']['payment_failure_threshold'] );
	}

	public function test_one_time_amount_is_not_rounded(): void {
		$this->token();
		$this->f->http->reply(
			array(
				'id'    => '5O190127TN364715T',
				'links' => array(
					array(
						'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=5O190127TN364715T',
						'rel'  => 'payer-action',
					),
				),
			),
			201
		);
		$out = $this->f->service->create(
			$this->f->input(
				array(
					'method' => 'paypal',
					'amount' => 25500,
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertSame( 200, $out->status );
		$this->assertSame( 25500, $this->f->store->only()->amount->amount );
	}

	public function test_price_override_uses_one_base_plan_and_the_failure_threshold(): void {
		$this->f      = new DonationFlow();
		$this->paypal = $this->f->with_paypal( Mode::Test, 5, true );
		$this->subscribe();
		$plan   = json_decode( $this->f->http->requests[2]['body'], true );
		$create = json_decode( $this->f->http->requests[3]['body'], true );
		$this->assertSame( 5, $plan['payment_preferences']['payment_failure_threshold'] );
		$this->assertSame( 'P-5ML4271244454362WXNWU5NQ', $create['plan_id'] );
		$this->assertSame( '500.00', $create['plan']['billing_cycles'][0]['pricing_scheme']['fixed_price']['value'] );
		$this->assertSame( 1, $create['plan']['billing_cycles'][0]['sequence'] );

		// Another amount reuses the base plan.
		$this->subscribe( true, array( 'amount' => 70000 ) );
		$this->assertCount( 5, $this->f->http->requests );
		$again = json_decode( $this->f->http->requests[4]['body'], true );
		$this->assertSame( 'P-5ML4271244454362WXNWU5NQ', $again['plan_id'] );
		$this->assertSame( '700.00', $again['plan']['billing_cycles'][0]['pricing_scheme']['fixed_price']['value'] );
	}

	public function test_refused_price_override_falls_back_to_a_plan_per_amount(): void {
		$this->f      = new DonationFlow();
		$this->paypal = $this->f->with_paypal( Mode::Test, 3, true );
		$this->token();
		$this->f->http->reply( array( 'id' => 'PROD-5FD60555F23244316' ), 201 );
		$this->f->http->reply( array( 'id' => 'P-BASE4271244454362WXNWU5NQ' ), 201 );
		$this->f->http->reply( array( 'name' => 'UNPROCESSABLE_ENTITY' ), 422 );
		$this->f->http->reply( array( 'id' => 'P-AMOUNT271244454362WXNWU5NQ' ), 201 );
		$this->f->http->reply(
			array(
				'id'    => 'I-BW452GLLEP1G',
				'links' => array(
					array(
						'href' => 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-2M539689T3856352J',
						'rel'  => 'approve',
					),
				),
			),
			201
		);
		$out = $this->f->service->create(
			$this->f->input(
				array(
					'method'    => 'paypal',
					'frequency' => 'monthly',
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$fallback = json_decode( $this->f->http->requests[5]['body'], true );
		$this->assertSame( 'P-AMOUNT271244454362WXNWU5NQ', $fallback['plan_id'] );
		$this->assertArrayNotHasKey( 'plan', $fallback );
		$this->assertSame( 'I-BW452GLLEP1G', $this->f->store->only_subscription()->gateway_subscription_id );
	}

	public function test_amount_is_never_changed_in_place(): void {
		$this->subscribe();
		$requests = count( $this->f->http->requests );
		$this->assertNull( $this->paypal->change_subscription_amount( $this->f->store->only_subscription(), Money::of( 80000 ) ) );
		$this->assertCount( $requests, $this->f->http->requests, 'A new monthly donation is started instead.' );
	}

	public function test_monthly_donation_uses_a_cached_plan_per_amount(): void {
		$this->subscribe();
		$sub = $this->f->store->only_subscription();
		$this->assertSame( 'I-BW452GLLEP1G', $sub->gateway_subscription_id );

		$plan = json_decode( $this->f->http->requests[2]['body'], true );
		$this->assertSame( 'PROD-5FD60555F23244316', $plan['product_id'] );
		$this->assertSame( 'MONTH', $plan['billing_cycles'][0]['frequency']['interval_unit'] );
		$this->assertSame( 0, $plan['billing_cycles'][0]['total_cycles'] );
		$this->assertSame(
			array(
				'value'         => '500.00',
				'currency_code' => 'CZK',
			),
			$plan['billing_cycles'][0]['pricing_scheme']['fixed_price']
		);

		$create = json_decode( $this->f->http->requests[3]['body'], true );
		$this->assertSame( 'P-5ML4271244454362WXNWU5NQ', $create['plan_id'] );
		$this->assertSame( $sub->public_id, $create['custom_id'] );

		// The same amount again: no new product or plan.
		$this->subscribe( true );
		$this->assertCount( 5, $this->f->http->requests );
		$this->assertStringEndsWith( '/v1/billing/subscriptions', $this->f->http->requests[4]['url'] );
	}

	/**
	 * @param string               $sale_id   Sale ID.
	 * @param array<string, mixed> $overrides Sale fields.
	 * @return list<NormalizedEvent>
	 */
	private function sale( string $sale_id, array $overrides = array() ): array {
		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		return $this->paypal->handle_webhook(
			self::webhook(
				'PAYMENT.SALE.COMPLETED',
				array_merge(
					array(
						'id'                   => $sale_id,
						'state'                => 'completed',
						'amount'               => array(
							'total'    => '500.00',
							'currency' => 'CZK',
						),
						'billing_agreement_id' => 'I-BW452GLLEP1G',
					),
					$overrides
				),
				'WH-' . $sale_id
			)
		);
	}

	public function test_subscription_payments_pay_the_first_donation_then_renew(): void {
		$this->subscribe();
		$first = $this->sale( '80021663DE681814L' );
		$this->assertSame( NormalizedEvent::SUBSCRIPTION_RENEWED, $first[0]->type );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $first[0] ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->only_subscription()->status );

		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $this->sale( '80021663DE681815L' )[0] ) );
		$renewal = $this->f->store->find_donation_by_gateway_payment( 'paypal', 'sale:80021663DE681815L' );
		$this->assertSame( DonationType::RecurringRenewal, $renewal?->type );
		$this->assertSame( 2, $this->f->store->only_subscription()->installments_paid );

		// A sale with another amount is not recorded.
		$this->assertSame(
			PaymentProcessor::ERROR,
			$this->f->processor->process(
				$this->sale(
					'80021663DE681816L',
					array(
						'amount' => array(
							'total'    => '1.00',
							'currency' => 'CZK',
						),
					)
				)[0]
			)
		);
	}

	public function test_subscription_lifecycle_events(): void {
		$this->subscribe();
		$sub = $this->f->store->only_subscription();
		$this->f->processor->process( $this->sale( '80021663DE681814L' )[0] );

		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		$failed = $this->paypal->handle_webhook(
			self::webhook(
				'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
				array(
					'id'        => 'I-BW452GLLEP1G',
					'custom_id' => $sub->public_id,
				),
				'WH-F'
			)
		);
		$this->f->processor->process( $failed[0] );
		$this->assertSame( SubscriptionStatus::PastDue, $this->f->store->only_subscription()->status );

		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		$cancelled = $this->paypal->handle_webhook(
			self::webhook(
				'BILLING.SUBSCRIPTION.CANCELLED',
				array(
					'id'        => 'I-BW452GLLEP1G',
					'custom_id' => $sub->public_id,
				),
				'WH-C'
			)
		);
		$this->f->processor->process( $cancelled[0] );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->f->store->only_subscription()->status );
	}

	public function test_suspension_after_failed_payments_ends_the_subscription(): void {
		$this->subscribe();
		$sub = $this->f->store->only_subscription();
		$this->f->processor->process( $this->sale( '80021663DE681814L' )[0] );
		$this->f->http->reply( array( 'verification_status' => 'SUCCESS' ) );
		$events = $this->paypal->handle_webhook(
			self::webhook(
				'BILLING.SUBSCRIPTION.SUSPENDED',
				array(
					'id'        => 'I-BW452GLLEP1G',
					'custom_id' => $sub->public_id,
				),
				'WH-S'
			)
		);
		$this->assertSame( NormalizedEvent::SUBSCRIPTION_CANCELLED, $events[0]->type );
		$this->f->processor->process( $events[0] );
		$ended = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Cancelled, $ended->status );
		$this->assertSame( 'payment_failed', $ended->cancel_reason, 'SubscriptionService then cancels it at PayPal.' );
	}

	public function test_cancel_subscription_calls_paypal(): void {
		$this->subscribe();
		$this->f->http->queue[] = new \DonateCZ\Http\HttpResponse( 204, '' );
		$this->assertTrue( $this->paypal->cancel_subscription( $this->f->store->only_subscription() ) );
		$request = end( $this->f->http->requests );
		$this->assertSame( 'https://api-m.sandbox.paypal.com/v1/billing/subscriptions/I-BW452GLLEP1G/cancel', $request['url'] );
		$this->assertArrayHasKey( 'reason', json_decode( $request['body'], true ) );
	}

	public function test_monthly_payments_are_not_refunded_online(): void {
		$this->subscribe();
		$donation         = $this->f->store->only();
		$donation->status = DonationStatus::Paid;
		$this->assertFalse( $this->paypal->refund( $donation, null )->success );
	}

	/**
	 * @return array<string, array{0: mixed, 1: int|null}>
	 */
	public static function amounts(): array {
		return array(
			'two decimals' => array( '500.00', 50000 ),
			'one decimal'  => array( '12.5', 1250 ),
			'whole'        => array( '7', 700 ),
			'exponent'     => array( '1e3', null ),
			'negative'     => array( '-5.00', null ),
			'three dec.'   => array( '1.234', null ),
			'number'       => array( 5, null ),
		);
	}

	/**
	 * @dataProvider amounts
	 */
	public function test_amount_parsing( mixed $value, ?int $expected ): void {
		$this->assertSame( $expected, PayPalGateway::halere( $value ) );
	}

	public function test_value_formatting(): void {
		$this->assertSame( '0.05', PayPalGateway::value( 5 ) );
		$this->assertSame( '1234.50', PayPalGateway::value( 123450 ) );
	}
}
