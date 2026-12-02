<?php
/**
 * Mock gateway and registry.
 *
 * Threat 23.1 "Forged webhook": a notification with a missing or wrong
 * signature is rejected; the return URL carries no payment state; the mock
 * gateway can never act on live donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Tests\Support\WpTestCase;

final class MockGatewayTest extends WpTestCase {

	private const SECRET    = 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';
	private const PUBLIC_ID = '0b8f9b8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b';

	private function gateway( Mode $mode = Mode::Test ): MockGateway {
		return new MockGateway( self::SECRET, 'https://example.org/wp-json/donate-cz/v1/mock/checkout', $mode );
	}

	private function donation( Mode $mode = Mode::Test ): Donation {
		$d            = new Donation( Money::of( 50000 ) );
		$d->public_id = self::PUBLIC_ID;
		$d->mode      = $mode;
		return $d;
	}

	private function context(): PaymentContext {
		return new PaymentContext( 'https://example.org/thanks', 'https://example.org/cancel', 'https://example.org/wp-json/donate-cz/v1/webhook/mock', 'Campaign', 'jana@example.cz' );
	}

	/**
	 * @return \WP_REST_Request<array<string, mixed>>
	 */
	private function webhook( string $body, ?string $signature ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		if ( null !== $signature ) {
			$request->set_header( 'X-DCZ-Mock-Signature', $signature );
		}
		return $request;
	}

	public function test_create_payment_redirects_to_local_checkout(): void {
		$result = $this->gateway()->create_payment( $this->donation(), $this->context() );
		$this->assertSame( PaymentResult::REDIRECT, $result->kind );
		$this->assertStringStartsWith( 'https://example.org/wp-json/donate-cz/v1/mock/checkout?donation=' . self::PUBLIC_ID, $result->redirect_url );
		$this->assertNotNull( $result->gateway_payment_id );
	}

	public function test_mock_gateway_is_unusable_in_live_mode(): void {
		$gateway = $this->gateway( Mode::Live );
		$this->assertFalse( $gateway->is_configured() );
		$this->assertTrue( $gateway->create_payment( $this->donation(), $this->context() )->is_error() );
		$this->assertTrue( $this->gateway()->create_payment( $this->donation( Mode::Live ), $this->context() )->is_error(), 'A live donation is refused even in test mode.' );
	}

	public function test_short_secret_disables_gateway(): void {
		$this->assertFalse( ( new MockGateway( 'short', 'https://example.org', Mode::Test ) )->is_configured() );
	}

	public function test_valid_signed_webhook_is_normalized(): void {
		$gateway = $this->gateway();
		$body    = (string) json_encode(
			array(
				'event_id' => 'evt_1',
				'status'   => 'paid',
				'donation' => self::PUBLIC_ID,
				'amount'   => 50000,
				'currency' => 'CZK',
				'mode'     => 'test',
			)
		);
		$events  = $gateway->handle_webhook( $this->webhook( $body, $gateway->sign( $body ) ) );

		$this->assertCount( 1, $events );
		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $events[0]->type );
		$this->assertSame( 'evt_1', $events[0]->event_id );
		$this->assertSame( 50000, $events[0]->amount );
		$this->assertSame( Mode::Test, $events[0]->mode );
		$this->assertSame( hash( 'sha256', $body ), $events[0]->payload_hash );
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public static function bad_signatures(): array {
		return array(
			'missing'      => array( null ),
			'empty'        => array( '' ),
			'wrong'        => array( str_repeat( '0', 64 ) ),
			'other secret' => array( hash_hmac( 'sha256', '{"event_id":"evt_1","status":"paid"}', 'other' ) ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_signatures' )]
	public function test_forged_webhook_is_rejected( ?string $signature ): void {
		$this->expectException( InvalidNotification::class );
		$this->gateway()->handle_webhook( $this->webhook( '{"event_id":"evt_1","status":"paid"}', $signature ) );
	}

	public function test_signature_over_different_body_is_rejected(): void {
		$gateway = $this->gateway();
		$this->expectException( InvalidNotification::class );
		$gateway->handle_webhook( $this->webhook( '{"event_id":"evt_1","status":"paid","amount":1}', $gateway->sign( '{"event_id":"evt_1","status":"paid","amount":50000}' ) ) );
	}

	public function test_malformed_but_signed_body_is_rejected(): void {
		$gateway = $this->gateway();
		$this->expectException( InvalidNotification::class );
		$gateway->handle_webhook( $this->webhook( 'not json', $gateway->sign( 'not json' ) ) );
	}

	public function test_return_url_carries_no_payment_state(): void {
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( 'donation', self::PUBLIC_ID );
		$request->set_param( 'status', 'paid' );
		$result = $this->gateway()->handle_return( $request );
		$this->assertSame( self::PUBLIC_ID, $result->donation_public_id );
		$this->assertFalse( property_exists( $result, 'status' ) );

		$request->set_param( 'donation', "1' OR '1'='1" );
		$this->assertSame( '', $this->gateway()->handle_return( $request )->donation_public_id );
	}

	public function test_fetch_status_reflects_verified_notifications_only(): void {
		$gateway  = $this->gateway();
		$donation = $this->donation();
		$gateway->create_payment( $donation, $this->context() );
		$donation->gateway_payment_id = $gateway->payment_id( self::PUBLIC_ID );
		$this->assertSame( NormalizedEvent::PAYMENT_PENDING, $gateway->fetch_status( $donation )->type );

		$body = (string) json_encode(
			array(
				'event_id'   => 'evt_2',
				'status'     => 'paid',
				'payment_id' => $donation->gateway_payment_id,
			)
		);
		$gateway->handle_webhook( $this->webhook( $body, $gateway->sign( $body ) ) );
		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $gateway->fetch_status( $donation )->type );
	}

	public function test_refund_limits(): void {
		$donation                  = $this->donation();
		$donation->refunded_amount = 20000;
		$gateway                   = $this->gateway();
		$this->assertSame( 30000, $gateway->refund( $donation, null )->refunded_amount );
		$this->assertFalse( $gateway->refund( $donation, 30001 )->success );
		$this->assertFalse( $gateway->refund( $donation, 0 )->success );
	}

	public function test_registry_validates_ids_and_filters_configured(): void {
		$registry = new GatewayRegistry();
		$registry->register( $this->gateway() );
		$this->assertSame( $this->gateway()->id(), $registry->get( 'mock' )?->id() );
		$this->assertNull( $registry->get( 'stripe' ) );
		$this->assertCount( 1, $registry->configured() );

		$live = new GatewayRegistry();
		$live->register( $this->gateway( Mode::Live ) );
		$this->assertCount( 0, $live->configured() );

		$this->expectException( \InvalidArgumentException::class );
		$registry->register( $this->gateway() );
	}
}
