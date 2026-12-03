<?php
/**
 * Pending payments check and monthly donations paid by hand (M5).
 *
 * Threat model rows (spec 23.1): the payment state changes only through an
 * active status query (never the return URL); a pay link cannot be forged,
 * reused for another donation or used after it expired; a payment that
 * arrives while the donation is being abandoned wins (lock).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\PayLink;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\PendingPayments;
use DonateCZ\Payments\ReminderScheduler;
use DonateCZ\Rest\PayLinkController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class PendingAndReminderTest extends WpTestCase {

	private DonationFlow $f;
	private int $now = DonationFlow::NOW;

	/** @var list<array{0: Subscription, 1: Donation}> */
	private array $reminders = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f         = new DonationFlow();
		$this->now       = DonationFlow::NOW;
		$this->reminders = array();
		add_action(
			'dcz_subscription_reminder',
			function ( Subscription $subscription, Donation $renewal ): void {
				$this->reminders[] = array( $subscription, $renewal );
			},
			10,
			2
		);
	}

	private function pending(): PendingPayments {
		return new PendingPayments( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn(): int => 24, fn(): int => $this->now );
	}

	private function reminder_scheduler( int $missed = 2 ): ReminderScheduler {
		return new ReminderScheduler(
			$this->f->store,
			$this->f->processor,
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			fn(): int => $this->now,
			static fn(): array => array( 3, $missed )
		);
	}

	/**
	 * Creates a donation and moves its creation time back.
	 */
	private function donation( int $age, string $frequency = 'once' ): Donation {
		$out = $this->f->service->create( $this->f->input( array( 'frequency' => $frequency ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$rows = $this->f->store->donations;
		$id   = (int) array_key_last( $rows );

		$this->f->store->donations[ $id ]['created_at'] = gmdate( 'Y-m-d H:i:s', $this->now - $age );
		$donation                                       = $this->f->store->find_donation_by_id( $id );
		$this->assertNotNull( $donation );
		return $donation;
	}

	/**
	 * Lets the mock gateway report a state on the next status query.
	 */
	private function gateway_state( Donation $donation, string $status ): void {
		$body    = (string) wp_json_encode(
			array(
				'event_id'   => 'state_' . $status . '_' . $donation->public_id,
				'status'     => $status,
				'payment_id' => $donation->gateway_payment_id ?? $this->f->mock->payment_id( $donation->public_id ),
			)
		);
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', $this->f->mock->sign( $body ) );
		$this->f->mock->handle_webhook( $request ); // Not processed: only the status query may record it.
	}

	private function state_of( Donation $donation ): DonationStatus {
		$fresh = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $fresh );
		return $fresh->status;
	}

	public function test_pending_payment_is_recorded_from_a_status_query(): void {
		$paid  = $this->donation( 600 );
		$young = $this->donation( 60 );
		$old   = $this->donation( PendingPayments::MAX_AGE + 60 );
		foreach ( array( $paid, $young, $old ) as $donation ) {
			$this->assertNotNull( $donation->gateway_payment_id );
			$this->gateway_state( $donation, 'paid' );
		}

		$result = $this->pending()->run();

		$this->assertSame( 1, $result['checked'] );
		$this->assertSame( DonationStatus::Paid, $this->state_of( $paid ) );
		$this->assertSame( DonationStatus::Pending, $this->state_of( $young ), 'Payments younger than five minutes are left to the gateway.' );
		$this->assertSame( DonationStatus::Abandoned, $this->state_of( $old ), 'After 48 hours there is no status query, only abandonment.' );
	}

	public function test_status_query_rotates_and_tolerates_gateway_errors(): void {
		$first  = $this->donation( 900 );
		$second = $this->donation( 800 );
		$this->pending()->run();
		$this->assertSame( DonationStatus::Pending, $this->state_of( $first ) );
		$touched = $this->f->store->find_donation( $first->public_id );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->now ), $touched?->updated_at, 'The check is remembered for the rotation.' );

		$this->gateway_state( $second, 'failed' );
		$this->now += 600;
		$this->pending()->run();
		$this->assertSame( DonationStatus::Failed, $this->state_of( $second ) );
	}

	public function test_unpaid_donations_are_abandoned_after_the_set_time(): void {
		$stale = $this->donation( 25 * 3600 );
		$fresh = $this->donation( 23 * 3600 );
		$this->assertSame( 1, $this->pending()->run()['abandoned'] );
		$this->assertSame( DonationStatus::Abandoned, $this->state_of( $stale ) );
		$this->assertSame( DonationStatus::Pending, $this->state_of( $fresh ) );

		// A payment that arrives later is still recorded (Abandoned → Paid).
		$this->gateway_state( $stale, 'paid' );
		$this->f->processor->process( $this->f->mock->fetch_status( $stale ) );
		$this->assertSame( DonationStatus::Paid, $this->state_of( $stale ) );
	}

	public function test_abandonment_waits_for_a_busy_donation(): void {
		$stale = $this->donation( 25 * 3600 );
		$lock  = new MemoryLock( 'donation_' . $stale->public_id );
		$this->assertTrue( $lock->acquire() );
		$this->assertFalse( $this->f->processor->abandon( $stale->public_id ) );
		$this->assertSame( DonationStatus::Pending, $this->state_of( $stale ) );
		$lock->release();
		$this->assertTrue( $this->f->processor->abandon( $stale->public_id ) );
		$this->assertFalse( $this->f->processor->abandon( $stale->public_id ), 'Only pending donations are abandoned.' );
	}

	public function test_unpaid_first_monthly_payment_expires_the_subscription(): void {
		$this->donation( 25 * 3600, 'monthly' );
		$this->pending()->run();
		$this->assertSame( SubscriptionStatus::Expired, $this->f->store->only_subscription()->status );
	}

	/**
	 * A running monthly donation paid by hand, next payment in 30 days.
	 */
	private function reminder_subscription(): Subscription {
		$this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$sub                  = $this->f->store->only_subscription();
		$sub->mode_of_renewal = RenewalMode::Reminder;
		$sub->status          = SubscriptionStatus::Active;
		$sub->day_of_month    = 15;
		$sub->next_payment_at = '2027-02-15 10:00:00';
		$this->f->store->update_subscription( $sub );
		$initial         = $this->f->store->only();
		$initial->status = DonationStatus::Paid;
		$this->f->store->update_donation( $initial );
		return $sub;
	}

	private function at( string $utc ): void {
		$this->now = (int) strtotime( $utc . ' UTC' );
	}

	public function test_reminder_is_sent_once_before_the_payment_date(): void {
		$sub = $this->reminder_subscription();

		$this->at( '2027-02-11 10:00:00' );
		$this->assertSame( 0, $this->reminder_scheduler()->run(), 'Too early.' );

		$this->at( '2027-02-12 10:00:00' );
		$this->assertSame( 1, $this->reminder_scheduler()->run() );
		$this->assertSame( 0, $this->reminder_scheduler()->run(), 'Each date gets one reminder.' );
		$this->assertCount( 1, $this->reminders );
		$renewal = $this->reminders[0][1];
		$this->assertSame( DonationType::RecurringRenewal, $renewal->type );
		$this->assertSame( DonationStatus::Pending, $renewal->status );
		$this->assertSame( '2027-02-15 10:00:00', $renewal->gateway_extra['due'] );
		$this->assertTrue( ReminderScheduler::is_open_reminder( $renewal ) );
		$this->assertSame( $sub->amount->amount, $renewal->amount->amount );
	}

	public function test_paid_reminder_moves_the_schedule(): void {
		$this->reminder_subscription();
		$this->at( '2027-02-12 10:00:00' );
		$this->reminder_scheduler()->run();
		$renewal = $this->reminders[0][1];

		$this->gateway_state( $renewal, 'paid' );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $this->f->mock->fetch_status( $renewal ) ) );

		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->assertSame( '2027-03-15 10:00:00', $sub->next_payment_at );
		$this->at( '2027-03-12 10:00:00' );
		$this->assertSame( 1, $this->reminder_scheduler()->run() );
		$this->assertSame( '2027-03-15 10:00:00', $this->reminders[1][1]->gateway_extra['due'] );
	}

	public function test_missed_months_end_the_monthly_donation(): void {
		$cancelled = array();
		add_action(
			'dcz_subscription_cancelled',
			static function ( Subscription $s ) use ( &$cancelled ): void {
				$cancelled[] = $s->cancel_reason;
			}
		);
		$this->reminder_subscription();
		$this->at( '2027-02-12 10:00:00' );
		$this->reminder_scheduler()->run();
		$first = $this->reminders[0][1];

		// The February instalment is not paid; the March reminder marks it missed.
		$this->at( '2027-03-12 10:00:00' );
		$this->assertSame( 1, $this->reminder_scheduler()->run() );
		$this->assertSame( DonationStatus::Abandoned, $this->state_of( $first ) );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::PastDue, $sub->status );
		$this->assertSame( 1, $sub->failed_attempts );
		$this->assertSame( '2027-03-15 10:00:00', $sub->next_payment_at );
		$this->assertSame( '2027-03-15 10:00:00', $this->reminders[1][1]->gateway_extra['due'] );

		// March is not paid either: the second missed month ends it (limit 2).
		$this->at( '2027-04-12 10:00:00' );
		$this->assertSame( 0, $this->reminder_scheduler()->run() );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( array( 'payment_failed' ), $cancelled );
		$this->assertSame( DonationStatus::Abandoned, $this->state_of( $this->reminders[1][1] ) );
		$this->assertCount( 2, $this->reminders );
	}

	public function test_busy_subscription_is_skipped(): void {
		$sub  = $this->reminder_subscription();
		$lock = new MemoryLock( 'subscription_' . $sub->public_id );
		$lock->acquire();
		$this->at( '2027-02-12 10:00:00' );
		$this->assertSame( 0, $this->reminder_scheduler()->run() );
		$lock->release();
		$this->assertSame( 1, $this->reminder_scheduler()->run() );
	}

	public function test_pay_link_signature_and_expiry(): void {
		$links    = new PayLink( str_repeat( 'k', 32 ), 'https://example.org/wp-json/donate-cz/v1/pay', fn(): int => $this->now );
		$donation = $this->donation( 0 );
		$url      = $links->url( $donation );
		$this->assertStringStartsWith( 'https://example.org/wp-json/donate-cz/v1/pay/' . $donation->public_id . '?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertTrue( $links->verify( $donation->public_id, $args['dcz_exp'], $args['dcz_sig'] ) );

		$other = $this->donation( 0 );
		$this->assertFalse( $links->verify( $other->public_id, $args['dcz_exp'], $args['dcz_sig'] ), 'The link belongs to one donation.' );
		$this->assertFalse( $links->verify( $donation->public_id, (string) ( (int) $args['dcz_exp'] + 1 ), $args['dcz_sig'] ), 'The expiry is signed.' );
		$this->assertFalse( $links->verify( $donation->public_id, $args['dcz_exp'], strtoupper( (string) $args['dcz_sig'] ) ) );
		$this->assertFalse( $links->verify( $donation->public_id, array( 'x' ), $args['dcz_sig'] ) );
		$this->assertFalse( $links->verify( 'not-a-uuid', $args['dcz_exp'], $args['dcz_sig'] ) );
		$this->assertFalse( ( new PayLink( str_repeat( 'x', 32 ), 'https://example.org/pay', fn(): int => $this->now ) )->verify( $donation->public_id, $args['dcz_exp'], $args['dcz_sig'] ), 'Another site key fails.' );

		$this->now += PayLink::TTL + 1;
		$this->assertFalse( $links->verify( $donation->public_id, $args['dcz_exp'], $args['dcz_sig'] ), 'Expired.' );

		$this->expectException( \InvalidArgumentException::class );
		new PayLink( 'short', 'https://example.org/pay', fn(): int => $this->now );
	}

	private function controller( PayLink $links ): PayLinkController {
		return new PayLinkController( $links, $this->f->store, $this->f->service, $this->f->limiter, static fn(): string => 'iphash', fn(): int => $this->now, 'https://example.org/' );
	}

	/**
	 * @param PayLinkController     $controller Controller.
	 * @param string                $public_id  Donation public ID.
	 * @param array<string, string> $args       Query.
	 */
	private function open( PayLinkController $controller, string $public_id, array $args ): string {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/pay/' . $public_id );
		$request->set_param( 'donation', $public_id );
		foreach ( $args as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = $controller->handle( $request );
		$this->assertSame( 302, $response->get_status() );
		return (string) ( $response->get_headers()['Location'] ?? '' );
	}

	public function test_pay_link_starts_the_payment_of_the_open_instalment_only(): void {
		$this->reminder_subscription();
		$this->at( '2027-02-12 10:00:00' );
		$this->reminder_scheduler()->run();
		$renewal    = $this->reminders[0][1];
		$links      = new PayLink( str_repeat( 'k', 32 ), 'https://example.org/wp-json/donate-cz/v1/pay', fn(): int => $this->now );
		$controller = $this->controller( $links );
		parse_str( (string) parse_url( $links->url( $renewal ), PHP_URL_QUERY ), $args );
		$this->assertSame( 'publish', ( $controller->route()['permission_callback'] )() ? 'publish' : 'refused' );

		$location = $this->open( $controller, $renewal->public_id, $args );
		$this->assertStringStartsWith( 'https://example.org/?dcz_mock_checkout=1', $location, 'Redirect to the gateway.' );
		$this->assertSame( $location, $this->open( $controller, $renewal->public_id, $args ), 'A second click reuses the payment page.' );
		$this->assertSame( DonationStatus::Pending, $this->state_of( $renewal ), 'Opening the link changes no state.' );

		$this->assertStringContainsString(
			'dcz_pay=invalid',
			$this->open(
				$controller,
				$renewal->public_id,
				array(
					'dcz_exp' => $args['dcz_exp'],
					'dcz_sig' => str_repeat( '0', 64 ),
				)
			)
		);
		$initial = $this->f->store->find_donation_by_id( 1 );
		$this->assertNotNull( $initial );
		parse_str( (string) parse_url( $links->url( $initial ), PHP_URL_QUERY ), $initial_args );
		$this->assertStringContainsString( 'dcz_pay=unavailable', $this->open( $controller, $initial->public_id, $initial_args ), 'Only open reminder instalments can be paid.' );

		$this->gateway_state( $renewal, 'paid' );
		$this->f->processor->process( $this->f->mock->fetch_status( $renewal ) );
		$this->assertStringContainsString( 'dcz_pay=unavailable', $this->open( $controller, $renewal->public_id, $args ), 'Paid already.' );
	}

	public function test_pay_link_is_rate_limited(): void {
		$controller = $this->controller( new PayLink( str_repeat( 'k', 32 ), 'https://example.org/pay', fn(): int => $this->now ) );
		$id         = '00000000-0000-4000-8000-000000000000';
		for ( $i = 0; $i < PayLinkController::LIMIT; $i++ ) {
			$this->assertStringContainsString( 'dcz_pay=invalid', $this->open( $controller, $id, array() ) );
		}
		$this->assertStringContainsString( 'dcz_pay=limited', $this->open( $controller, $id, array() ) );
	}
}
