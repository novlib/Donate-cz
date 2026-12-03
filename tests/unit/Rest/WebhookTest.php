<?php
/**
 * Webhook endpoint and payment processing end to end (Stripe, mocked HTTP).
 *
 * Threat model rows (spec 23.1): forged webhook, replay / duplicate
 * delivery, amount manipulation, test/live mix-up, DoS (body size),
 * privilege escalation (permission_callback).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Rest;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class WebhookTest extends WpTestCase {

	private DonationFlow $f;
	private WebhookController $webhooks;

	/** @var list<string> */
	private array $paid = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
		$this->f->with_stripe();
		$this->webhooks = new WebhookController( $this->f->gateways, $this->f->processor, $this->f->logger, $this->f->limiter, static fn(): string => str_repeat( 'b', 64 ), static fn(): int => DonationFlow::NOW );
		add_action(
			'dcz_donation_paid',
			function ( $donation ): void {
				$this->paid[] = $donation->public_id;
			}
		);
	}

	/**
	 * A checkout.session.completed event.
	 *
	 * @param string               $public_id Donation.
	 * @param array<string, mixed> $session   Session overrides.
	 * @param string               $event_id  Event ID.
	 * @return array<string, mixed>
	 */
	private function completed( string $public_id, array $session = array(), string $event_id = 'evt_1' ): array {
		return DonationFlow::stripe_event( 'checkout.session.completed', $public_id, $session, $event_id );
	}

	public function test_route_accepts_get_and_post_with_a_callback(): void {
		$route = $this->webhooks->route();
		$this->assertSame( 'GET, POST', $route['methods'], 'GoPay notifies with GET.' );
		$this->assertIsCallable( $route['permission_callback'] );
		$this->assertNotSame( '__return_true', $route['permission_callback'] );
	}

	public function test_gopay_get_notification_is_checked_by_a_status_query(): void {
		$this->f->with_gopay();
		$this->f->http->reply(
			array(
				'access_token' => 'tok',
				'expires_in'   => 1800,
			)
		);
		$this->f->http->reply( array( 'errors' => array( array( 'error_name' => 'PAYMENT_NOT_FOUND' ) ) ), 404 );
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/webhook/gopay' );
		$request->set_param( 'gateway', 'gopay' );
		$request->set_param( 'id', '3000006529' );
		$this->assertSame( 400, $this->webhooks->handle( $request )->get_status(), 'No content type needed for GET; unknown payment refused.' );
		$this->assertSame( 'GET', end( $this->f->http->requests )['method'] );

		// A GET with a body still needs a JSON or form content type.
		$request->set_body( 'x' );
		$this->assertSame( 415, $this->webhooks->handle( $request )->get_status() );
	}

	public function test_signed_notification_marks_the_donation_paid_once(): void {
		$d        = $this->f->stripe_donation();
		$response = $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
		$this->assertSame( array( $d->public_id ), $this->paid );

		// Stripe delivers the same event again: nothing changes, no second e-mail.
		$this->assertSame( 200, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) )->get_status() );
		// A different event for the same payment is ignored as well.
		$this->assertSame( 200, $this->webhooks->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.async_payment_succeeded', $d->public_id, array(), 'evt_2' ) ) )->get_status() );
		$this->assertSame( array( $d->public_id ), $this->paid );
		$this->assertSame( 'processed', $this->f->store->events['stripe|evt_1']['status'] );
		$this->assertSame( $d->id, $this->f->store->events['stripe|evt_1']['donation_id'] );
		$this->assertSame( array( 'donation_' . $d->public_id, 'donation_' . $d->public_id ), MemoryLock::$taken );
	}

	public function test_forged_signature_changes_nothing(): void {
		$d        = $this->f->stripe_donation();
		$response = $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ), 'whsec_attacker' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( 'received' => false ), $response->get_data() );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
		$this->assertSame( array(), $this->f->store->events );
	}

	public function test_replayed_old_notification_is_refused(): void {
		$d = $this->f->stripe_donation();
		$this->assertSame( 400, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ), DonationFlow::STRIPE_WEBHOOK, DonationFlow::NOW - 3600 ) )->get_status() );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
	}

	public function test_manipulated_amount_or_currency_is_refused(): void {
		$d = $this->f->stripe_donation();
		$this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id, array( 'amount_total' => 100 ), 'evt_a' ) ) );
		$this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id, array( 'currency' => 'eur' ), 'evt_b' ) ) );
		$this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id, array( 'id' => 'cs_test_other' ), 'evt_c' ) ) );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
		$this->assertSame( 'amount or currency mismatch', $this->f->store->events['stripe|evt_a']['error'] );
		$this->assertSame( 'payment id mismatch', $this->f->store->events['stripe|evt_c']['error'] );
		$this->assertSame( array(), $this->paid );
	}

	public function test_live_event_cannot_pay_a_test_donation(): void {
		$d                 = $this->f->stripe_donation();
		$event             = $this->completed( $d->public_id );
		$event['livemode'] = true;
		$this->webhooks->handle( DonationFlow::stripe_request( $event ) );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
		$this->assertSame( 'mode mismatch', $this->f->store->events['stripe|evt_1']['error'] );
	}

	public function test_unpaid_completion_waits_for_the_async_result(): void {
		$d = $this->f->stripe_donation();
		$this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id, array( 'payment_status' => 'unpaid' ) ) ) );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
		$this->webhooks->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.async_payment_failed', $d->public_id, array( 'payment_status' => 'unpaid' ), 'evt_f' ) ) );
		$this->assertSame( DonationStatus::Failed, $this->f->store->only()->status );
	}

	public function test_request_limits(): void {
		$request = DonationFlow::stripe_request( array( 'id' => 'x' ) );
		$request->set_param( 'gateway', 'unknown' );
		$this->assertSame( 404, $this->webhooks->handle( $request )->get_status() );

		$big = DonationFlow::stripe_request( array( 'pad' => str_repeat( 'a', WebhookController::MAX_BODY ) ) );
		$this->assertSame( 413, $this->webhooks->handle( $big )->get_status() );

		$xml = DonationFlow::stripe_request( array( 'id' => 'x' ) );
		$xml->set_header( 'content-type', 'text/xml' );
		$this->assertSame( 415, $this->webhooks->handle( $xml )->get_status() );
	}

	public function test_repeated_invalid_notifications_are_throttled(): void {
		$d = $this->f->stripe_donation();
		for ( $i = 0; $i < WebhookController::INVALID_LIMIT; $i++ ) {
			$this->assertSame( 400, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ), 'whsec_bad' ) )->get_status() );
		}
		$this->assertSame( 429, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) )->get_status() );
		$this->assertStringContainsString( 'Refused an invalid notification', (string) json_encode( $this->f->log->rows ) );
		$this->assertStringNotContainsString( DonationFlow::STRIPE_WEBHOOK, (string) json_encode( $this->f->log->rows ) );
	}

	public function test_temporary_failure_lets_the_gateway_retry(): void {
		$d = $this->f->stripe_donation();
		MemoryLock::$held[ 'donation_' . $d->public_id ] = true; // Another request holds the donation.
		$this->assertSame( 500, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) )->get_status() );
		$this->assertSame( array(), $this->f->store->events, 'The event is not remembered, so the retry is processed.' );

		MemoryLock::$held = array();
		$this->assertSame( 200, $this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) )->get_status() );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
	}

	public function test_refunds_follow_the_cumulative_total(): void {
		$d = $this->f->stripe_donation();
		$this->webhooks->handle( DonationFlow::stripe_request( $this->completed( $d->public_id ) ) );

		$refunds = array();
		add_action(
			'dcz_donation_refunded',
			static function ( $donation, int $amount ) use ( &$refunds ): void {
				$refunds[] = $amount;
			},
			10,
			2
		);
		$refund = function ( int $total, string $event_id ) use ( $d ): string {
			return $this->f->processor->process(
				new NormalizedEvent( gateway: 'stripe', event_id: $event_id, type: NormalizedEvent::PAYMENT_REFUNDED, donation_public_id: $d->public_id, currency: 'CZK', mode: Mode::Test, refunded_amount: $total )
			);
		};

		$this->assertSame( PaymentProcessor::PROCESSED, $refund( 20000, 'r1' ) );
		$this->assertSame( DonationStatus::PartiallyRefunded, $this->f->store->only()->status );
		$this->assertSame( PaymentProcessor::IGNORED, $refund( 20000, 'r2' ), 'Same total from another notification.' );
		$this->assertSame( PaymentProcessor::ERROR, $refund( 50001, 'r3' ), 'More than paid.' );
		$this->assertSame( PaymentProcessor::PROCESSED, $refund( 50000, 'r4' ) );
		$this->assertSame( DonationStatus::Refunded, $this->f->store->only()->status );
		$this->assertSame( 50000, $this->f->store->only()->refunded_amount );
		$this->assertSame( array( 20000, 30000 ), $refunds );
		$this->assertSame( PaymentProcessor::IGNORED, $refund( 50000, 'r5' ) );
	}

	public function test_refund_of_an_unpaid_donation_is_ignored(): void {
		$d      = $this->f->stripe_donation();
		$result = $this->f->processor->process( new NormalizedEvent( gateway: 'stripe', event_id: 'r1', type: NormalizedEvent::PAYMENT_REFUNDED, donation_public_id: $d->public_id, currency: 'CZK', mode: Mode::Test, refunded_amount: 100 ) );
		$this->assertSame( PaymentProcessor::IGNORED, $result );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
	}
}
