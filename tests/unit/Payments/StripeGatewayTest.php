<?php
/**
 * Stripe adapter.
 *
 * Threat model rows (spec 23.1): forged webhook (signature, timestamp),
 * replay, amount manipulation, open redirect from the API response, secret
 * leakage in errors.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Mode;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class StripeGatewayTest extends WpTestCase {

	private DonationFlow $f;
	private StripeGateway $stripe;

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->stripe = $this->f->with_stripe();
	}

	private static function signed( string $body, string $secret, int $time ): string {
		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}

	public function test_valid_signature_is_accepted(): void {
		$body = '{"id":"evt_1"}';
		StripeGateway::verify_signature( $body, self::signed( $body, 'whsec_x', DonationFlow::NOW ), 'whsec_x', DonationFlow::NOW );
		// Several v1 entries (secret rotation) and unknown schemes are allowed.
		$header = 't=' . DonationFlow::NOW . ',v0=abc,v1=' . str_repeat( '0', 64 ) . ', v1=' . hash_hmac( 'sha256', DonationFlow::NOW . '.' . $body, 'whsec_x' );
		StripeGateway::verify_signature( $body, $header, 'whsec_x', DonationFlow::NOW + 299 );
		$this->addToAssertionCount( 2 );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function invalid_signatures(): array {
		$body = '{"id":"evt_1"}';
		$now  = DonationFlow::NOW;
		return array(
			'tampered body'    => array( '{"id":"evt_2"}', self::signed( $body, 'whsec_x', $now ), $now ),
			'wrong secret'     => array( $body, self::signed( $body, 'whsec_y', $now ), $now ),
			'too old (replay)' => array( $body, self::signed( $body, 'whsec_x', $now - 301 ), $now ),
			'from the future'  => array( $body, self::signed( $body, 'whsec_x', $now + 301 ), $now ),
			'missing header'   => array( $body, '', $now ),
			'no v1'            => array( $body, 't=' . $now . ',v0=' . hash_hmac( 'sha256', $now . '.' . $body, 'whsec_x' ), $now ),
			'no timestamp'     => array( $body, 'v1=' . hash_hmac( 'sha256', $now . '.' . $body, 'whsec_x' ), $now ),
			'garbage'          => array( $body, '<script>', $now ),
		);
	}

	/**
	 * @dataProvider invalid_signatures
	 */
	public function test_invalid_signatures_are_refused( string $body, string $header, int $now ): void {
		$this->expectException( InvalidNotification::class );
		StripeGateway::verify_signature( $body, $header, 'whsec_x', $now );
	}

	public function test_empty_secret_never_verifies(): void {
		$this->expectException( InvalidNotification::class );
		StripeGateway::verify_signature( 'x', self::signed( 'x', '', DonationFlow::NOW ), '', DonationFlow::NOW );
	}

	public function test_configuration_requires_keys_of_the_current_mode(): void {
		$this->assertTrue( $this->stripe->is_configured() );
		$this->assertTrue( StripeGateway::valid_key( 'rk_' . 'test_abcdefgh123', Mode::Test ) );
		$this->assertFalse( StripeGateway::valid_key( 'sk_' . 'live_abcdefgh123', Mode::Test ), 'A live key never works in test mode.' );
		$this->assertFalse( StripeGateway::valid_key( 'pk_test_abcdefgh123', Mode::Test ), 'A publishable key is not a secret key.' );
		$this->assertFalse( StripeGateway::valid_key( "sk_test_abc\ndef12345", Mode::Test ) );

		$other = new DonationFlow( Mode::Live );
		$this->assertFalse( ( new StripeGateway( $other->http, Mode::Live, static fn(): string => '', static fn(): int => 0 ) )->is_configured() );
	}

	public function test_checkout_session_uses_the_server_amount(): void {
		$donation = $this->f->stripe_donation( array( 'amount' => 75000 ) );

		$request = $this->f->http->requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'https://api.stripe.com/v1/checkout/sessions', $request['url'] );
		$this->assertSame( 'Basic ' . base64_encode( DonationFlow::STRIPE_KEY . ':' ), $request['headers']['Authorization'] );
		$this->assertSame( 'dcz-checkout-' . $donation->public_id, $request['headers']['Idempotency-Key'] );

		$form = $this->f->http->form( 0 );
		$this->assertSame( 'payment', $form['mode'] );
		$this->assertSame( '75000', $form['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'czk', $form['line_items'][0]['price_data']['currency'] );
		$this->assertSame( $donation->public_id, $form['client_reference_id'] );
		$this->assertSame( $donation->public_id, $form['metadata']['dcz_donation'] );
		$this->assertSame( $donation->public_id, $form['payment_intent_data']['metadata']['dcz_donation'] );
		$this->assertSame( 'jana@example.org', $form['customer_email'] );
		$this->assertSame( (string) ( DonationFlow::NOW + StripeGateway::SESSION_LIFETIME ), $form['expires_at'] );
		$this->assertSame( 'cs_test_abc123', $donation->gateway_payment_id );
	}

	public function test_covered_fee_is_charged(): void {
		$this->f->routing->save(
			array(
				'card' => array(
					'gateway' => 'stripe',
					'fee_bp'  => 150,
				),
			)
		);
		$donation = $this->f->stripe_donation( array( 'cover_fees' => true ) );
		$this->assertGreaterThan( 0, $donation->fee_covered_amount );
		$this->assertSame( (string) $donation->charged_amount()->amount, $this->f->http->form( 0 )['line_items'][0]['price_data']['unit_amount'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_session_responses(): array {
		return array(
			'foreign redirect' => array(
				array(
					'id'       => 'cs_test_abc',
					'url'      => 'https://evil.example/pay',
					'livemode' => false,
				),
			),
			'look-alike host'  => array(
				array(
					'id'       => 'cs_test_abc',
					'url'      => 'https://checkout.stripe.com.evil.example/pay',
					'livemode' => false,
				),
			),
			'plain http'       => array(
				array(
					'id'       => 'cs_test_abc',
					'url'      => 'http://checkout.stripe.com/pay',
					'livemode' => false,
				),
			),
			'live session'     => array(
				array(
					'id'       => 'cs_test_abc',
					'url'      => 'https://checkout.stripe.com/pay',
					'livemode' => true,
				),
			),
			'bad id'           => array(
				array(
					'id'       => 'cs_test_<x>',
					'url'      => 'https://checkout.stripe.com/pay',
					'livemode' => false,
				),
			),
		);
	}

	/**
	 * @dataProvider bad_session_responses
	 *
	 * @param array<string, mixed> $session API response.
	 */
	public function test_unexpected_api_responses_are_refused( array $session ): void {
		$this->f->http->reply( $session );
		$outcome = $this->f->service->create( $this->f->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 502, $outcome->status );
		$this->assertSame( 'failed', $this->f->store->only()->status->value );
	}

	public function test_api_errors_do_not_leak_details(): void {
		$this->f->http->reply(
			array(
				'error' => array(
					'type'    => 'invalid_request_error',
					'code'    => 'api_key_expired',
					'message' => 'Expired API Key provided: ' . DonationFlow::STRIPE_KEY,
				),
			),
			401
		);
		$outcome = $this->f->service->create( $this->f->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 502, $outcome->status );
		$this->assertStringNotContainsString( 'sk_', (string) json_encode( $outcome->body ) );
		$this->assertStringNotContainsString( 'sk_', (string) json_encode( $this->f->log->rows ) );
		$this->assertStringContainsString( 'stripe_api_key_expired', (string) json_encode( $this->f->log->rows ) );
	}

	public function test_below_the_stripe_minimum_is_refused_without_calling_the_api(): void {
		$this->f->settings->update( array( 'card_min_amount' => 1 ) );
		$this->f->campaigns->add( 8, array( 'min_amount' => 100 ) );
		$outcome = $this->f->service->create(
			$this->f->input(
				array(
					'campaign' => 8,
					'amount'   => 1000,
				)
			),
			'ip',
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertSame( 502, $outcome->status );
		$this->assertSame( array(), $this->f->http->requests );
	}

	public function test_webhook_events_are_normalized(): void {
		$id    = '0b6b7f2c-8a5e-4c1e-9b0a-2f3d4e5f6a7b';
		$cases = array(
			array( 'checkout.session.completed', array(), NormalizedEvent::PAYMENT_PAID ),
			array( 'checkout.session.completed', array( 'payment_status' => 'unpaid' ), NormalizedEvent::PAYMENT_PENDING ),
			array( 'checkout.session.async_payment_succeeded', array(), NormalizedEvent::PAYMENT_PAID ),
			array( 'checkout.session.async_payment_failed', array( 'payment_status' => 'unpaid' ), NormalizedEvent::PAYMENT_FAILED ),
			array( 'checkout.session.expired', array( 'payment_status' => 'unpaid' ), NormalizedEvent::PAYMENT_EXPIRED ),
			array( 'customer.created', array(), NormalizedEvent::UNKNOWN ),
			array( 'checkout.session.completed', array( 'client_reference_id' => 'not-ours' ), NormalizedEvent::UNKNOWN ),
		);
		foreach ( $cases as $i => [ $type, $session, $expected ] ) {
			$events = $this->stripe->handle_webhook( DonationFlow::stripe_request( DonationFlow::stripe_event( $type, $id, $session, 'evt_' . $i ) ) );
			$this->assertCount( 1, $events );
			$this->assertSame( $expected, $events[0]->type, $type );
		}

		$event = $this->stripe->handle_webhook( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $id ) ) )[0];
		$this->assertSame( $id, $event->donation_public_id );
		$this->assertSame( 'cs_test_abc123', $event->gateway_payment_id );
		$this->assertSame( 50000, $event->amount );
		$this->assertSame( 'CZK', $event->currency );
		$this->assertSame( Mode::Test, $event->mode );
		$this->assertSame( 'evt_1', $event->event_id );

		$live             = DonationFlow::stripe_event( 'checkout.session.completed', $id );
		$live['livemode'] = true;
		$this->assertSame( Mode::Live, $this->stripe->handle_webhook( DonationFlow::stripe_request( $live ) )[0]->mode );
	}

	public function test_refund_event_loads_the_donation_from_the_payment_intent(): void {
		$id    = '0b6b7f2c-8a5e-4c1e-9b0a-2f3d4e5f6a7b';
		$event = array(
			'id'       => 'evt_r',
			'type'     => 'charge.refunded',
			'livemode' => false,
			'data'     => array(
				'object' => array(
					'id'              => 'ch_1',
					'payment_intent'  => 'pi_123',
					'amount_refunded' => 20000,
					'currency'        => 'czk',
				),
			),
		);
		$this->f->http->reply(
			array(
				'id'       => 'pi_123',
				'metadata' => array( 'dcz_donation' => $id ),
			)
		);
		$normalized = $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) )[0];
		$this->assertSame( NormalizedEvent::PAYMENT_REFUNDED, $normalized->type );
		$this->assertSame( $id, $normalized->donation_public_id );
		$this->assertSame( 20000, $normalized->refunded_amount );
		$this->assertSame( 'https://api.stripe.com/v1/payment_intents/pi_123', $this->f->http->requests[0]['url'] );

		// A payment that is not ours.
		$this->f->http->reply(
			array(
				'id'       => 'pi_123',
				'metadata' => array(),
			)
		);
		$this->f->http->reply( array( 'data' => array() ) ); // Not a subscription payment either.
		$this->assertSame( NormalizedEvent::UNKNOWN, $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) )[0]->type );
		$this->assertStringContainsString( '/v1/invoice_payments?', $this->f->http->requests[2]['url'] );

		// A path traversal attempt never reaches the API.
		$event['data']['object']['payment_intent'] = 'pi_1/../../customers';
		$requests                                  = count( $this->f->http->requests );
		$this->assertSame( NormalizedEvent::UNKNOWN, $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) )[0]->type );
		$this->assertCount( $requests, $this->f->http->requests );
	}

	public function test_malformed_event_with_valid_signature_is_refused(): void {
		$request = DonationFlow::stripe_request( array( 'id' => 'evt_1' ) );
		$this->expectException( InvalidNotification::class );
		$this->stripe->handle_webhook( $request );
	}

	public function test_fetch_status_maps_the_session(): void {
		$donation = $this->f->stripe_donation();
		$this->f->http->reply(
			array(
				'id'                  => 'cs_test_abc123',
				'payment_status'      => 'paid',
				'status'              => 'complete',
				'amount_total'        => 50000,
				'currency'            => 'czk',
				'livemode'            => false,
				'client_reference_id' => $donation->public_id,
			)
		);
		$event = $this->stripe->fetch_status( $donation );
		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $event->type );
		$this->assertSame( 'status:cs_test_abc123:payment.paid', $event->event_id );

		$this->f->http->reply(
			array(
				'id'                  => 'cs_test_abc123',
				'payment_status'      => 'unpaid',
				'status'              => 'expired',
				'livemode'            => false,
				'client_reference_id' => $donation->public_id,
			)
		);
		$this->assertSame( NormalizedEvent::PAYMENT_EXPIRED, $this->stripe->fetch_status( $donation )->type );
	}

	public function test_refund_calls_the_refunds_api(): void {
		$donation         = $this->f->stripe_donation();
		$donation->status = \DonateCZ\Domain\DonationStatus::Paid;
		$this->f->http->reply(
			array(
				'id'             => 'cs_test_abc123',
				'payment_intent' => 'pi_123',
			)
		);
		$this->f->http->reply(
			array(
				'id'     => 're_1',
				'status' => 'succeeded',
				'amount' => 20000,
			)
		);

		$result = $this->stripe->refund( $donation, 20000 );
		$this->assertTrue( $result->success );
		$this->assertSame( 20000, $result->refunded_amount );
		$this->assertSame( 're_1', $result->gateway_refund_id );
		$form = $this->f->http->form( 2 );
		$this->assertSame( 'pi_123', $form['payment_intent'] );
		$this->assertSame( '20000', $form['amount'] );
		$this->assertSame( 'dcz-refund-' . $donation->public_id . '-0-20000', $this->f->http->requests[2]['headers']['Idempotency-Key'] );

		$this->assertFalse( $this->stripe->refund( $donation, 50001 )->success, 'More than paid.' );
		$this->assertFalse( $this->stripe->refund( $donation, 0 )->success );

		$this->f->http->reply(
			array(
				'id'             => 'cs_test_abc123',
				'payment_intent' => 'pi_123',
			)
		);
		$this->f->http->reply( array( 'error' => array( 'code' => 'charge_already_refunded' ) ), 400 );
		$failed = $this->stripe->refund( $donation, null );
		$this->assertFalse( $failed->success );
		$this->assertStringContainsString( 'charge_already_refunded', $failed->error_message );

		$this->f->http->fail();
		$this->assertFalse( $this->stripe->refund( $donation, null )->success );
	}

	public function test_return_url_never_trusts_parameters(): void {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/stripe' );
		$request->set_param( 'donation', '<script>' );
		$this->assertSame( '', $this->stripe->handle_return( $request )->donation_public_id );
	}

	public function test_stripe_url_check(): void {
		$this->assertTrue( StripeGateway::is_stripe_url( 'https://checkout.stripe.com/c/pay/cs_test_1' ) );
		$this->assertFalse( StripeGateway::is_stripe_url( 'https://stripe.com.evil.example/' ) );
		$this->assertFalse( StripeGateway::is_stripe_url( 'https://evilstripe.com/' ) );
		$this->assertFalse( StripeGateway::is_stripe_url( 'javascript:alert(1)//checkout.stripe.com' ) );
	}

	public function test_settings_fields_use_the_gateway_prefix(): void {
		foreach ( $this->stripe->settings_fields() as $field ) {
			$this->assertStringStartsWith( 'stripe_', $field['key'] );
			$this->assertSame( 'secret', $field['type'] );
		}
	}
}
