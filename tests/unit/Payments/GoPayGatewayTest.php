<?php
/**
 * GoPay adapter and plugin-charged monthly payments.
 *
 * Threat model rows (spec 23.1): forged notification (unsigned GET – the
 * state is always queried), payment of another e-shop, path injection in
 * the payment ID, open redirect from the API response, duplicated monthly
 * charges, secrets in logs.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\Gateways\GoPayGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Payments\SubscriptionLifecycle;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class GoPayGatewayTest extends WpTestCase {

	private DonationFlow $f;
	private GoPayGateway $gopay;
	private int $now = DonationFlow::NOW;

	protected function setUp(): void {
		parent::setUp();
		$this->f     = new DonationFlow();
		$this->gopay = $this->f->with_gopay();
	}

	private function token(): void {
		$this->f->http->reply(
			array(
				'access_token' => 'AAArt6RuTM69kX',
				'token_type'   => 'bearer',
				'expires_in'   => 1800,
			)
		);
	}

	/**
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function donate( array $overrides = array(), string $id = '3000006529' ): Donation {
		if ( array() === $this->f->token_cache->items ) {
			$this->token();
		}
		$this->f->http->reply(
			array(
				'id'     => (int) $id,
				'state'  => 'CREATED',
				'gw_url' => 'https://gw.sandbox.gopay.com/gw/v3/bCcvmwTKK5hrJx2aGG8ZnFyBJhAvF',
			)
		);
		$out = $this->f->service->create( $this->f->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$donations = array_values( $this->f->store->donations );
		$last      = end( $donations );
		$this->assertIsArray( $last );
		return Donation::from_row( $last );
	}

	/**
	 * GoPay payment as returned by GET /payments/payment/{id}.
	 *
	 * @param Donation             $donation  Donation.
	 * @param string               $state     GoPay state.
	 * @param array<string, mixed> $overrides Field overrides.
	 * @return array<string, mixed>
	 */
	private static function payment( Donation $donation, string $state, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'           => (int) $donation->gateway_payment_id,
				'order_number' => GoPayGateway::order_number( $donation->public_id ),
				'state'        => $state,
				'amount'       => $donation->charged_amount()->amount,
				'currency'     => 'CZK',
				'target'       => array(
					'type' => 'ACCOUNT',
					'goid' => (int) DonationFlow::GOPAY_GOID,
				),
			),
			$overrides
		);
	}

	private static function notification( string $id ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/webhook/gopay' );
		$request->set_param( 'gateway', 'gopay' );
		$request->set_param( 'id', $id );
		return $request;
	}

	public function test_payment_is_created_with_the_amount_in_halere(): void {
		$donation = $this->donate( array( 'amount' => 75000 ) );
		$this->assertSame( '3000006529', $donation->gateway_payment_id );

		$token = $this->f->http->requests[0];
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/oauth2/token', $token['url'] );
		$this->assertSame( 'Basic ' . base64_encode( 'gopay-client:gopay-secret' ), $token['headers']['Authorization'] );
		$this->assertSame( 'grant_type=client_credentials&scope=payment-all', $token['body'] );

		$create = $this->f->http->requests[1];
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/payments/payment', $create['url'] );
		$this->assertSame( 'Bearer AAArt6RuTM69kX', $create['headers']['Authorization'] );
		$body = json_decode( $create['body'], true );
		$this->assertSame( 75000, $body['amount'] );
		$this->assertSame( 'CZK', $body['currency'] );
		$this->assertSame( 8123456789, $body['target']['goid'] );
		$this->assertSame( GoPayGateway::order_number( $donation->public_id ), $body['order_number'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $body['order_number'] );
		$this->assertSame( array( 'PAYMENT_CARD', 'GPAY', 'APPLE_PAY' ), $body['payer']['allowed_payment_instruments'] );
		$this->assertSame( 'https://example.org/wp-json/donate-cz/v1/webhook/mock', $body['callback']['notification_url'] );
		$this->assertArrayNotHasKey( 'recurrence', $body );
		$this->assertSame( 'CS', $body['lang'] );
	}

	public function test_token_is_cached_and_renewed_after_401(): void {
		$this->donate();
		$this->assertCount( 1, $this->f->token_cache->items );
		$this->assertSame( 1680, array_values( $this->f->token_cache->items )[0]['ttl'] );

		// Second payment: no token call.
		$this->donate( array(), '3000006530' );
		$this->assertCount( 3, $this->f->http->requests );

		// The token was revoked: one fresh token and one retry.
		$this->f->http->reply( array( 'errors' => array() ), 401 );
		$this->token();
		$this->f->http->reply(
			array(
				'id'     => 3000006531,
				'gw_url' => 'https://gw.sandbox.gopay.com/gw/x',
			)
		);
		$this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertCount( 6, $this->f->http->requests );
		$this->assertStringEndsWith( '/oauth2/token', $this->f->http->requests[4]['url'] );
	}

	public function test_gateway_url_of_another_host_is_refused(): void {
		$this->token();
		$this->f->http->reply(
			array(
				'id'     => 3000006529,
				'gw_url' => 'https://evil.example/gw',
			)
		);
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $out->status );
		$this->assertStringNotContainsString( 'evil.example', (string) json_encode( $out->body ) );
	}

	public function test_notification_is_verified_by_querying_the_state(): void {
		$donation = $this->donate();
		$this->f->http->reply( self::payment( $donation, 'PAID' ) );
		$events = $this->gopay->handle_webhook( self::notification( '3000006529' ) );

		$query = end( $this->f->http->requests );
		$this->assertSame( 'GET', $query['method'] );
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/payments/payment/3000006529', $query['url'] );
		$this->assertSame( NormalizedEvent::PAYMENT_PAID, $events[0]->type );
		$this->assertSame( $donation->public_id, $events[0]->donation_public_id );

		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $events[0] ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );

		// GoPay repeats the notification: the same state is a duplicate.
		$this->f->http->reply( self::payment( $donation, 'PAID' ) );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->f->processor->process( $this->gopay->handle_webhook( self::notification( '3000006529' ) )[0] ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function states(): array {
		return array(
			'created'   => array( 'CREATED', NormalizedEvent::PAYMENT_PENDING ),
			'chosen'    => array( 'PAYMENT_METHOD_CHOSEN', NormalizedEvent::PAYMENT_PENDING ),
			'cancelled' => array( 'CANCELED', NormalizedEvent::PAYMENT_CANCELLED ),
			'timeout'   => array( 'TIMEOUTED', NormalizedEvent::PAYMENT_EXPIRED ),
			'refunded'  => array( 'REFUNDED', NormalizedEvent::PAYMENT_REFUNDED ),
			'partial'   => array( 'PARTIALLY_REFUNDED', NormalizedEvent::UNKNOWN ),
		);
	}

	/**
	 * @dataProvider states
	 */
	public function test_states_are_mapped( string $state, string $type ): void {
		$donation = $this->donate();
		$this->f->http->reply( self::payment( $donation, $state ) );
		$this->assertSame( $type, $this->gopay->handle_webhook( self::notification( '3000006529' ) )[0]->type );
	}

	public function test_payment_of_another_eshop_is_rejected(): void {
		$donation = $this->donate();
		$this->f->http->reply(
			self::payment(
				$donation,
				'PAID',
				array(
					'target' => array(
						'type' => 'ACCOUNT',
						'goid' => 8999999999,
					),
				)
			)
		);
		$this->expectException( InvalidNotification::class );
		$this->gopay->handle_webhook( self::notification( '3000006529' ) );
	}

	public function test_unknown_payment_is_rejected(): void {
		$this->donate();
		$this->f->http->reply( array( 'errors' => array( array( 'error_name' => 'PAYMENT_NOT_FOUND' ) ) ), 404 );
		$this->expectException( InvalidNotification::class );
		$this->gopay->handle_webhook( self::notification( '3000009999' ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function bad_ids(): array {
		return array(
			'path traversal' => array( '1/../../accounts' ),
			'letters'        => array( 'abc' ),
			'empty'          => array( '' ),
			'too long'       => array( str_repeat( '1', 21 ) ),
		);
	}

	/**
	 * @dataProvider bad_ids
	 */
	public function test_invalid_id_never_reaches_the_api( string $id ): void {
		try {
			$this->gopay->handle_webhook( self::notification( $id ) );
			$this->fail( 'Accepted.' );
		} catch ( InvalidNotification $e ) {
			$this->assertSame( array(), $this->f->http->requests );
		}
	}

	public function test_refund_is_form_encoded(): void {
		$donation         = $this->donate();
		$donation->status = DonationStatus::Paid;
		$this->f->http->reply(
			array(
				'id'     => 3000006529,
				'result' => 'FINISHED',
			)
		);
		$result = $this->gopay->refund( $donation, 20000 );
		$this->assertTrue( $result->success );
		$request = end( $this->f->http->requests );
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/payments/payment/3000006529/refund', $request['url'] );
		$this->assertSame( 'application/x-www-form-urlencoded', $request['headers']['Content-Type'] );
		$this->assertSame( 'amount=20000', $request['body'] );

		$this->f->http->reply(
			array(
				'errors' => array(
					array(
						'error_name' => 'PAYMENT_REFUND_NOT_SUPPORTED',
						'message'    => 'secret detail',
					),
				),
			),
			409
		);
		$failed = $this->gopay->refund( $donation, 1000 );
		$this->assertFalse( $failed->success );
		$this->assertStringContainsString( 'PAYMENT_REFUND_NOT_SUPPORTED', $failed->error_message );
		$this->assertStringNotContainsString( 'secret detail', $failed->error_message );

		$this->assertFalse( $this->gopay->refund( $donation, 999999 )->success, 'More than paid.' );
	}

	public function test_monthly_donation_establishes_an_on_demand_recurrence(): void {
		$this->donate( array( 'frequency' => 'monthly' ) );
		$body = json_decode( $this->f->http->requests[1]['body'], true );
		$this->assertSame( 'ON_DEMAND', $body['recurrence']['recurrence_cycle'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $body['recurrence']['recurrence_date_to'] );

		$sub = $this->f->store->only_subscription();
		$this->assertSame( '3000006529', $sub->gateway_subscription_id );
		$this->assertSame( \DonateCZ\Domain\RenewalMode::GatewayMerchantInitiated, $sub->mode_of_renewal );
	}

	public function test_monthly_bank_transfer_is_not_offered(): void {
		$out = $this->f->service->create(
			$this->f->input(
				array(
					'frequency' => 'monthly',
					'method'    => 'bank_button',
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertNotSame( 200, $out->status );
		$this->assertSame( array(), $this->f->http->requests );
	}

	/**
	 * A paid monthly donation whose next payment is due now.
	 */
	private function active_subscription(): Subscription {
		$initial = $this->donate( array( 'frequency' => 'monthly' ) );
		$this->f->http->reply( self::payment( $initial, 'PAID' ) );
		$this->f->processor->process( $this->gopay->handle_webhook( self::notification( '3000006529' ) )[0] );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->now = (int) strtotime( (string) $sub->next_payment_at . ' UTC' );
		return $sub;
	}

	private function scheduler(): RenewalScheduler {
		return new RenewalScheduler(
			$this->f->store,
			$this->f->gateways,
			$this->f->processor,
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			fn(): int => $this->now
		);
	}

	private function renewal(): Donation {
		foreach ( $this->f->store->donations as $row ) {
			$donation = Donation::from_row( $row );
			if ( DonationType::RecurringRenewal === $donation->type ) {
				$renewal = $donation;
			}
		}
		$this->assertTrue( isset( $renewal ) );
		return $renewal;
	}

	public function test_scheduler_charges_a_due_month_once(): void {
		$sub = $this->active_subscription();
		$due = (string) $sub->next_payment_at;

		$this->f->http->reply(
			array(
				'id'    => 3000007000,
				'state' => 'CREATED',
			)
		);
		$this->assertSame( 1, $this->scheduler()->run() );

		$charge = end( $this->f->http->requests );
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/payments/payment/3000006529/create-recurrence', $charge['url'] );
		$body    = json_decode( $charge['body'], true );
		$renewal = $this->renewal();
		$this->assertSame( $sub->amount->amount, $body['amount'] );
		$this->assertSame( GoPayGateway::order_number( $renewal->public_id ), $body['order_number'] );
		$this->assertSame( '3000007000', $renewal->gateway_payment_id );
		$this->assertSame( DonationStatus::Pending, $renewal->status );
		$this->assertSame( $due, $renewal->gateway_extra['due'] );

		// The next run (and a parallel one) do not charge again.
		$requests = count( $this->f->http->requests );
		$this->assertSame( 0, $this->scheduler()->run() );
		$this->assertCount( $requests, $this->f->http->requests );

		// A day later the result is still unknown: the state is queried, nothing is charged.
		$this->now += 86400;
		$this->f->http->reply( self::payment( $renewal, 'CREATED' ) );
		$this->assertSame( 0, $this->scheduler()->run(), 'Open renewal blocks a new charge.' );
		$this->assertCount( $requests + 1, $this->f->http->requests );
		$this->assertSame( 'GET', end( $this->f->http->requests )['method'] );

		// GoPay reports the child payment as paid.
		$this->f->http->reply( self::payment( $renewal, 'PAID' ) );
		$this->f->processor->process( $this->gopay->handle_webhook( self::notification( '3000007000' ) )[0] );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( 2, $sub->installments_paid );
		$this->assertSame( MonthlySchedule::add_months( $due, $sub->day_of_month ), $sub->next_payment_at );
		$this->assertSame( DonationStatus::Paid, $this->renewal()->status );
	}

	public function test_lost_notification_is_recovered_by_a_status_query(): void {
		$this->active_subscription();
		$this->f->http->reply(
			array(
				'id'    => 3000007000,
				'state' => 'CREATED',
			)
		);
		$this->scheduler()->run();
		$renewal = $this->renewal();

		// No notification arrives. When the subscription is due again (a day later), the scheduler asks GoPay.
		$this->now += 86400;
		$this->f->http->reply( self::payment( $renewal, 'PAID' ) );
		$this->assertSame( 0, $this->scheduler()->run() );
		$this->assertSame( DonationStatus::Paid, $this->renewal()->status );
		$this->assertSame( 2, $this->f->store->only_subscription()->installments_paid );
		$this->assertCount( 2, array_filter( $this->f->store->donations ), 'No second charge for the month.' );
	}

	public function test_interrupted_charge_blocks_and_is_logged(): void {
		$sub         = $this->active_subscription();
		$renewal     = $this->f->processor->subscriptions()->new_renewal( $sub, gmdate( 'Y-m-d H:i:s', $this->now ) );
		$renewal->id = $this->f->store->insert_donation( $renewal );
		$this->now  += RenewalScheduler::STATUS_CHECK_AFTER;
		$requests    = count( $this->f->http->requests );
		$this->assertSame( 0, $this->scheduler()->run() );
		$this->assertCount( $requests, $this->f->http->requests, 'Nothing is charged.' );
		$this->assertStringContainsString( 'no gateway payment ID', (string) json_encode( $this->f->log->rows ) );
	}

	public function test_lock_held_by_another_run_skips_the_subscription(): void {
		$sub = $this->active_subscription();
		MemoryLock::$held[ 'subscription_' . $sub->public_id ] = true;
		$this->assertSame( 0, $this->scheduler()->run() );
		$this->assertCount( 1, array_filter( $this->f->store->donations ) );
	}

	public function test_refused_charge_retries_the_same_month_then_cancels(): void {
		$sub = $this->active_subscription();
		$due = (string) $sub->next_payment_at;

		for ( $attempt = 1; $attempt <= SubscriptionLifecycle::MAX_FAILED_ATTEMPTS; $attempt++ ) {
			$this->f->http->reply( array( 'errors' => array( array( 'error_name' => 'PAYMENT_RECURRENCE_FAILED' ) ) ), 409 );
			$this->assertSame( 0, $this->scheduler()->run() );
			$this->assertSame( $due, $this->renewal()->gateway_extra['due'], 'Every retry is for the same month.' );
			$this->assertSame( DonationStatus::Failed, $this->renewal()->status );
			$sub = $this->f->store->only_subscription();
			if ( $attempt < SubscriptionLifecycle::MAX_FAILED_ATTEMPTS ) {
				$this->assertSame( SubscriptionStatus::PastDue, $sub->status );
				$this->assertSame( $attempt, $sub->failed_attempts );
				$this->now = (int) strtotime( (string) $sub->next_payment_at . ' UTC' );
			}
		}

		// After the last failure the subscription ends (SubscriptionService then voids the recurrence).
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( 'payment_failed', $sub->cancel_reason );
	}

	public function test_cancel_voids_the_recurrence(): void {
		$sub = $this->active_subscription();
		$this->f->http->reply(
			array(
				'id'     => 3000006529,
				'result' => 'FINISHED',
			)
		);
		$this->assertTrue( $this->gopay->cancel_subscription( $sub ) );
		$this->assertSame( 'https://gw.sandbox.gopay.com/api/payments/payment/3000006529/void-recurrence', end( $this->f->http->requests )['url'] );

		$this->f->http->reply( array( 'errors' => array() ), 409 );
		$this->assertFalse( $this->gopay->cancel_subscription( $sub ) );
	}

	public function test_changed_amount_is_charged_from_the_next_renewal(): void {
		$sub      = $this->active_subscription();
		$requests = count( $this->f->http->requests );
		$this->assertTrue( $this->gopay->change_subscription_amount( $sub, Money::of( 80000 ) ) );
		$this->assertCount( $requests, $this->f->http->requests, 'Nothing to tell GoPay: the plugin sets the amount of each charge.' );
		$sub->amount = Money::of( 80000 );
		$this->f->store->update_subscription( $sub );

		$this->f->http->reply(
			array(
				'id'    => 3000007000,
				'state' => 'CREATED',
			)
		);
		$this->assertSame( 1, $this->scheduler()->run() );
		$body = json_decode( end( $this->f->http->requests )['body'], true );
		$this->assertSame( 80000, $body['amount'] );

		$this->f->http->reply( self::payment( $this->renewal(), 'PAID' ) );
		$this->f->processor->process( $this->gopay->handle_webhook( self::notification( '3000007000' ) )[0] );
		$this->assertSame( DonationStatus::Paid, $this->renewal()->status );
		$this->assertSame( 80000, $this->renewal()->amount->amount );
	}

	public function test_live_mode_uses_the_production_api(): void {
		$f     = new DonationFlow( \DonateCZ\Domain\Mode::Live );
		$gopay = $f->with_gopay( \DonateCZ\Domain\Mode::Live );
		$this->assertTrue( $gopay->is_configured() );
		$f->http->reply(
			array(
				'access_token' => 'x',
				'expires_in'   => 1800,
			)
		);
		$f->http->reply(
			array(
				'id'     => 1,
				'gw_url' => 'https://gate.gopay.cz/gw/v3/abc',
			)
		);
		$out = $f->service->create( $f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status );
		$this->assertStringStartsWith( 'https://gate.gopay.cz/api/', $f->http->requests[0]['url'] );
	}

	public function test_secrets_never_appear_in_errors_or_logs(): void {
		$this->f->http->reply( array( 'error' => 'invalid_client' ), 401 );
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $out->status );
		$dump = (string) json_encode( array( $out->body, $this->f->log->rows ) );
		$this->assertStringNotContainsString( 'gopay-secret', $dump );
		$this->assertStringNotContainsString( base64_encode( 'gopay-client:gopay-secret' ), $dump );
	}
}
