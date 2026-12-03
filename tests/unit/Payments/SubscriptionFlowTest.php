<?php
/**
 * Monthly donations end to end with the mock gateway (M4 acceptance:
 * created, renewed by a simulated webhook, cancelled; states correct).
 *
 * Threat model rows (spec 23.1): forged or replayed renewal, amount
 * manipulation, foreign subscription ID, mode mixing, duplicated charges.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Core\AuditLog;
use DonateCZ\Donations\DonationService;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\CancellationQueue;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\SubscriptionLifecycle;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class SubscriptionFlowTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryTableWriter $audit_rows;
	private SubscriptionService $service;

	/** @var list<string> */
	private array $hooks = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f          = new DonationFlow();
		$this->audit_rows = new MemoryTableWriter();
		$this->service    = new SubscriptionService(
			$this->f->gateways,
			$this->f->processor,
			$this->f->store,
			new AuditLog( $this->audit_rows, static fn(): int => 0, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			static fn(): int => DonationFlow::NOW
		);
		$this->service->register();
		foreach ( array( 'dcz_subscription_activated', 'dcz_subscription_renewed', 'dcz_subscription_payment_failed', 'dcz_subscription_cancelled', 'dcz_subscription_completed', 'dcz_subscription_needs_attention' ) as $hook ) {
			add_action(
				$hook,
				function () use ( $hook ): void {
					$this->hooks[] = $hook;
				}
			);
		}
	}

	private function start(): Subscription {
		$out = $this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		return $this->f->store->only_subscription();
	}

	private function initial(): Donation {
		return $this->f->store->only();
	}

	/**
	 * @param array<string, mixed> $data Notification fields.
	 */
	private function deliver( array $data ): string {
		$body    = (string) json_encode( $data + array( 'mode' => 'test' ) );
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', $this->f->mock->sign( $body ) );
		$result = '';
		foreach ( $this->f->mock->handle_webhook( $request ) as $event ) {
			$result = $this->f->processor->process( $event );
		}
		return $result;
	}

	private function pay_initial(): Subscription {
		$sub     = $this->start();
		$initial = $this->initial();
		$this->assertSame(
			PaymentProcessor::PROCESSED,
			$this->deliver(
				array(
					'event_id'   => 'evt_first',
					'status'     => 'paid',
					'donation'   => $initial->public_id,
					'payment_id' => $initial->gateway_payment_id,
					'amount'     => $initial->charged_amount()->amount,
					'currency'   => 'CZK',
				)
			)
		);
		return $this->reload( $sub );
	}

	private function renew( Subscription $sub, string $event_id, string $payment_id, ?int $amount = null ): string {
		return $this->deliver(
			array(
				'event_id'        => $event_id,
				'status'          => 'renewed',
				'subscription_id' => $sub->gateway_subscription_id,
				'payment_id'      => $payment_id,
				'amount'          => $amount ?? $sub->amount->amount,
				'currency'        => 'CZK',
			)
		);
	}

	private function reload( Subscription $sub ): Subscription {
		$fresh = $this->f->store->find_subscription( $sub->public_id );
		$this->assertNotNull( $fresh );
		return $fresh;
	}

	public function test_monthly_donation_is_created_pending_and_linked(): void {
		$sub     = $this->start();
		$initial = $this->initial();
		$this->assertSame( SubscriptionStatus::Pending, $sub->status );
		$this->assertSame( DonationType::RecurringInitial, $initial->type );
		$this->assertSame( $sub->id, $initial->subscription_id );
		$this->assertSame( $initial->charged_amount()->amount, $sub->amount->amount );
		$this->assertStringStartsWith( 'mock_sub_', (string) $sub->gateway_subscription_id );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $sub->manage_token_hash, 'Management links can be signed and revoked.' );
		$this->assertNull( $sub->next_payment_at );
	}

	public function test_acceptance_created_renewed_and_cancelled(): void {
		$sub = $this->pay_initial();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->assertSame( 1, $sub->installments_paid );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', strtotime( '+1 month', DonationFlow::NOW ) ), $sub->next_payment_at );
		$this->assertSame( DonationStatus::Paid, $this->initial()->status );
		$this->assertSame( array( 'dcz_subscription_activated' ), $this->hooks );

		// The gateway collects the next month (simulated webhook).
		$this->assertSame( PaymentProcessor::PROCESSED, $this->renew( $sub, 'evt_r1', 'mock_pay_2' ) );
		$sub     = $this->reload( $sub );
		$renewal = $this->f->store->find_donation_by_gateway_payment( 'mock', 'mock_pay_2' );
		$this->assertNotNull( $renewal );
		$this->assertSame( DonationType::RecurringRenewal, $renewal->type );
		$this->assertSame( DonationStatus::Paid, $renewal->status );
		$this->assertSame( $sub->id, $renewal->subscription_id );
		$this->assertSame( 0, $renewal->fee_covered_amount );
		$this->assertSame( 2, $sub->installments_paid );
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->assertContains( 'dcz_subscription_renewed', $this->hooks );

		// The donor cancels.
		$this->assertTrue( $this->service->cancel( $sub, SubscriptionService::REASON_DONOR ) );
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( 'donor', $sub->cancel_reason );
		$this->assertNull( $sub->next_payment_at );
		$this->assertNotNull( $sub->cancelled_at );
		$this->assertContains( 'dcz_subscription_cancelled', $this->hooks );
		$this->assertSame( 'subscription.cancelled', $this->audit_rows->rows['audit_log'][0]['action'] ?? null, 'Cancellation is audited.' );

		// A payment the gateway still collected (race with the cancellation) is real
		// money: it is recorded, but the subscription stays cancelled.
		$this->assertSame( PaymentProcessor::PROCESSED, $this->renew( $sub, 'evt_r2', 'mock_pay_3' ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation_by_gateway_payment( 'mock', 'mock_pay_3' )?->status );
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( 2, $sub->installments_paid );
	}

	public function test_replayed_or_repeated_renewal_is_recorded_once(): void {
		$sub = $this->pay_initial();
		$this->assertSame( PaymentProcessor::PROCESSED, $this->renew( $sub, 'evt_r1', 'mock_pay_2' ) );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->renew( $sub, 'evt_r1', 'mock_pay_2' ), 'Same event again.' );
		$this->assertSame( PaymentProcessor::IGNORED, $this->renew( $sub, 'evt_r1b', 'mock_pay_2' ), 'Same payment in another event.' );
		$this->assertCount( 2, $this->f->store->donations );
		$this->assertSame( 2, $this->reload( $sub )->installments_paid );
	}

	public function test_renewal_with_a_different_amount_is_rejected(): void {
		$sub = $this->pay_initial();
		$this->assertSame( PaymentProcessor::ERROR, $this->renew( $sub, 'evt_r1', 'mock_pay_2', 100 ) );
		$this->assertCount( 1, $this->f->store->donations );
		$this->assertSame( 1, $this->reload( $sub )->installments_paid );
	}

	public function test_event_for_a_foreign_subscription_changes_nothing(): void {
		$sub = $this->pay_initial();
		$this->assertSame(
			PaymentProcessor::ERROR,
			$this->deliver(
				array(
					'event_id'        => 'evt_x',
					'status'          => 'renewed',
					'subscription_id' => 'mock_sub_someoneelse',
					'payment_id'      => 'mock_pay_x',
					'amount'          => $sub->amount->amount,
					'currency'        => 'CZK',
				)
			)
		);
		$this->assertCount( 1, $this->f->store->donations );
	}

	public function test_live_event_does_not_touch_a_test_subscription(): void {
		$sub  = $this->pay_initial();
		$body = array(
			'event_id'        => 'evt_live',
			'status'          => 'subscription_cancelled',
			'subscription_id' => $sub->gateway_subscription_id,
			'mode'            => 'live',
		);
		$this->assertSame( PaymentProcessor::ERROR, $this->deliver( $body ) );
		$this->assertSame( SubscriptionStatus::Active, $this->reload( $sub )->status );
	}

	public function test_failed_payments_lead_to_past_due_with_a_notice_each_time(): void {
		$sub  = $this->pay_initial();
		$fail = fn( string $id ): string => $this->deliver(
			array(
				'event_id'        => $id,
				'status'          => 'renewal_failed',
				'subscription_id' => $sub->gateway_subscription_id,
			)
		);
		$this->assertSame( PaymentProcessor::PROCESSED, $fail( 'evt_f1' ) );
		$this->assertSame( SubscriptionStatus::PastDue, $this->reload( $sub )->status );
		$this->assertSame( 1, $this->reload( $sub )->failed_attempts );
		$fail( 'evt_f2' );
		$this->assertSame( 2, $this->reload( $sub )->failed_attempts );
		$this->assertSame( 2, count( array_keys( $this->hooks, 'dcz_subscription_payment_failed', true ) ), 'The donor is told after every failure (owner decision).' );

		// A later successful payment brings it back.
		$this->renew( $this->reload( $sub ), 'evt_r1', 'mock_pay_2' );
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->assertSame( 0, $sub->failed_attempts );
	}

	public function test_gateway_cancellation_ends_the_subscription(): void {
		$sub = $this->pay_initial();
		$this->deliver(
			array(
				'event_id'        => 'evt_c',
				'status'          => 'subscription_cancelled',
				'subscription_id' => $sub->gateway_subscription_id,
			)
		);
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( 'gateway', $sub->cancel_reason );
	}

	public function test_unpaid_first_payment_expires_the_subscription(): void {
		$sub     = $this->start();
		$initial = $this->initial();
		$this->deliver(
			array(
				'event_id'   => 'evt_fail',
				'status'     => 'failed',
				'donation'   => $initial->public_id,
				'payment_id' => $initial->gateway_payment_id,
			)
		);
		$this->assertSame( SubscriptionStatus::Expired, $this->reload( $sub )->status );
		$this->assertSame( array(), $this->hooks, 'No e-mail for a monthly donation that never started.' );
	}

	public function test_agreed_number_of_payments_completes_and_stops_at_the_gateway(): void {
		$sub                     = $this->pay_initial();
		$sub->installments_total = 2;
		$this->f->store->update_subscription( $sub );
		$this->renew( $sub, 'evt_r1', 'mock_pay_2' );
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Completed, $sub->status );
		$this->assertNull( $sub->next_payment_at );
		$this->assertContains( 'dcz_subscription_completed', $this->hooks );
	}

	public function test_cancelling_a_final_subscription_is_harmless(): void {
		$sub = $this->pay_initial();
		$this->assertTrue( $this->service->cancel( $sub, SubscriptionService::REASON_ADMIN ) );
		$this->assertTrue( $this->service->cancel( $sub, SubscriptionService::REASON_ADMIN ), 'Already cancelled.' );
		$this->assertSame( 1, count( array_keys( $this->hooks, 'dcz_subscription_cancelled', true ) ) );
	}

	public function test_cancel_waits_for_a_busy_lock(): void {
		$sub = $this->pay_initial();
		MemoryLock::$held[ 'subscription_' . $sub->public_id ] = true;
		$this->assertFalse( $this->service->cancel( $sub, SubscriptionService::REASON_DONOR ) );
		$this->assertSame( SubscriptionStatus::Active, $this->reload( $sub )->status );
	}

	public function test_failed_renewals_cancel_after_the_limit(): void {
		$sub       = $this->pay_initial();
		$lifecycle = $this->f->processor->subscriptions();
		for ( $i = 0; $i < SubscriptionLifecycle::MAX_FAILED_ATTEMPTS; $i++ ) {
			$lifecycle->renewal_failed( $this->reload( $sub ), 'payment_failed', '2027-01-01 00:00:00' );
		}
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::Cancelled, $sub->status );
		$this->assertSame( 'payment_failed', $sub->cancel_reason );
	}

	public function test_amount_change_applies_from_the_next_payment(): void {
		$sub = $this->pay_initial();
		$old = $sub->amount->amount;
		$this->assertSame( SubscriptionService::AMOUNT_CHANGED, $this->service->change_amount( $sub, Money::of( 80000 ), SubscriptionService::REASON_DONOR ) );
		$this->assertSame( 80000, $this->reload( $sub )->amount->amount );
		$this->assertSame( 'subscription.amount_changed', $this->audit_rows->rows['audit_log'][0]['action'] );
		$this->assertSame( SubscriptionService::AMOUNT_UNCHANGED, $this->service->change_amount( $this->reload( $sub ), Money::of( 80000 ), SubscriptionService::REASON_DONOR ) );

		// A payment the gateway prepared before the change still has the old amount.
		$this->assertSame( PaymentProcessor::PROCESSED, $this->renew( $this->reload( $sub ), 'evt_r1', 'mock_pay_2', $old ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->renew( $this->reload( $sub ), 'evt_r2', 'mock_pay_3', 80000 ) );
		$this->assertSame( PaymentProcessor::ERROR, $this->renew( $this->reload( $sub ), 'evt_r3', 'mock_pay_4', 12300 ), 'Any other amount.' );
		$amounts = array_map( static fn( Donation $d ): int => $d->amount->amount, $this->f->store->subscription_donations( $sub->id ) );
		$this->assertSame( array( 80000, $old, $old ), $amounts, 'Newest first; each renewal records what was paid.' );
	}

	public function test_amount_of_an_ended_subscription_cannot_change(): void {
		$sub = $this->pay_initial();
		$this->service->cancel( $sub, SubscriptionService::REASON_ADMIN );
		$this->assertSame( SubscriptionService::AMOUNT_FAILED, $this->service->change_amount( $sub, Money::of( 80000 ), SubscriptionService::REASON_DONOR ) );
		$this->assertSame( $sub->amount->amount, $this->reload( $sub )->amount->amount );
	}

	public function test_replacing_donation_cancels_the_old_one_only_when_paid(): void {
		$old         = $this->pay_initial();
		$old->status = SubscriptionStatus::PastDue;
		$this->f->store->update_subscription( $old );

		$out = $this->f->service->restart( $old, 70000, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$this->assertNotSame( '', $out->body['redirect'] );
		$new = $this->f->store->find_donation( (string) $out->body['donation'] );
		$this->assertNotNull( $new );
		$this->assertSame( $old->public_id, $new->gateway_extra['replaces'] ?? null );
		$this->assertSame( DonationType::RecurringInitial, $new->type );
		$this->assertSame( 70000, $new->amount->amount );
		$this->assertSame( SubscriptionStatus::PastDue, $this->reload( $old )->status, 'Not cancelled before the new one is paid.' );

		$this->deliver(
			array(
				'event_id'   => 'evt_new',
				'status'     => 'paid',
				'donation'   => $new->public_id,
				'payment_id' => $new->gateway_payment_id,
				'amount'     => 70000,
				'currency'   => 'CZK',
			)
		);
		$old = $this->reload( $old );
		$this->assertSame( SubscriptionStatus::Cancelled, $old->status );
		$this->assertSame( SubscriptionService::REASON_REPLACED, $old->cancel_reason );
		$this->assertSame( 'subscription.cancelled', $this->audit_rows->rows['audit_log'][0]['action'] );
	}

	public function test_renewing_a_cancelled_donation_replaces_nothing(): void {
		$old = $this->pay_initial();
		$this->service->cancel( $old, SubscriptionService::REASON_DONOR );
		$out = $this->f->service->restart( $this->reload( $old ), null, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status );
		$new = $this->f->store->find_donation( (string) $out->body['donation'] );
		$this->assertNotNull( $new );
		$this->assertArrayNotHasKey( 'replaces', $new->gateway_extra );
		$this->assertSame( $old->amount->amount, $new->amount->amount );
		$this->assertSame( $old->donor_id, $new->donor_id );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public static function bad_amounts(): array {
		return array(
			'not whole crowns' => array( 50050 ),
			'below minimum'    => array( 100 ),
			'above maximum'    => array( Money::MAX_AMOUNT + 100 ),
			'zero'             => array( 0 ),
		);
	}

	/**
	 * @dataProvider bad_amounts
	 */
	public function test_restart_refuses_amounts_outside_the_limits( int $amount ): void {
		$old = $this->pay_initial();
		$this->service->cancel( $old, SubscriptionService::REASON_DONOR );
		$out = $this->f->service->restart( $this->reload( $old ), $amount, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 422, $out->status );
		$this->assertCount( 1, $this->f->store->subscriptions, 'Nothing created.' );
	}

	public function test_replacement_for_another_donor_is_ignored(): void {
		$sub      = $this->pay_initial();
		$donation = new Donation( $sub->amount );
		$other    = clone $sub;

		$other->public_id                      = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$other->donor_id                       = 999;
		$donation->gateway_extra['replaces']   = $sub->public_id;
		$donation->gateway_extra['restart_of'] = $sub->public_id;
		$this->service->replace_previous( $other, $donation );
		$this->assertSame( SubscriptionStatus::Active, $this->reload( $sub )->status );
	}

	public function test_retry_policy_comes_from_the_settings(): void {
		$processor = new PaymentProcessor( $this->f->store, $this->f->logger, static fn(): int => DonationFlow::NOW, null, static fn(): array => array( 2, 5 ) );
		$sub       = $this->pay_initial();
		$processor->subscriptions()->renewal_failed( $this->reload( $sub ), 'payment_failed', '2027-01-01 00:00:00' );
		$sub = $this->reload( $sub );
		$this->assertSame( SubscriptionStatus::PastDue, $sub->status );
		$this->assertSame( '2027-01-06 00:00:00', $sub->next_payment_at, 'Five days later.' );
		$processor->subscriptions()->renewal_failed( $sub, 'payment_failed', '2027-01-06 00:00:00' );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->reload( $sub )->status, 'After two attempts.' );

		$odd = new PaymentProcessor( $this->f->store, $this->f->logger, static fn(): int => 0, null, static fn(): array => array( 0, 99 ) );
		$this->assertSame( array( 1, 14 ), $odd->subscriptions()->retry_policy(), 'Clamped.' );
	}

	/**
	 * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
	 */
	public static function roundings(): array {
		return array(
			'down'          => array( 25400, 0, 0, 25000 ),
			'half up'       => array( 25500, 0, 0, 26000 ),
			'already tens'  => array( 30000, 0, 0, 30000 ),
			'up to minimum' => array( 10400, 10500, 0, 11000 ),
			'down to max'   => array( 99900, 0, 99500, 99000 ),
			'at least 10'   => array( 100, 0, 0, 1000 ),
		);
	}

	/**
	 * @dataProvider roundings
	 */
	public function test_monthly_paypal_amounts_are_rounded_to_tens( int $amount, int $min, int $max, int $expected ): void {
		$this->assertSame( $expected, DonationService::round_to_tens( $amount, $min, $max ) );
	}

	/**
	 * Pays the first payment of a donation created by restart().
	 *
	 * @param string $public_id Donation public ID.
	 * @param string $event_id  Event ID.
	 */
	private function pay_restart( string $public_id, string $event_id ): Subscription {
		$donation = $this->f->store->find_donation( $public_id );
		$this->assertNotNull( $donation );
		$this->assertSame(
			PaymentProcessor::PROCESSED,
			$this->deliver(
				array(
					'event_id'   => $event_id,
					'status'     => 'paid',
					'donation'   => $donation->public_id,
					'payment_id' => $donation->gateway_payment_id,
					'amount'     => $donation->charged_amount()->amount,
					'currency'   => 'CZK',
				)
			)
		);
		$this->assertNotNull( $donation->subscription_id );
		$sub = $this->f->store->find_subscription_by_id( $donation->subscription_id );
		$this->assertNotNull( $sub );
		return $sub;
	}

	/**
	 * A service whose gateway refuses every cancellation (mock without a
	 * valid secret), sharing the store and the queue.
	 *
	 * @param CancellationQueue $queue Queue.
	 * @param \Closure(): int   $clock Clock.
	 * @param bool              $works Whether the gateway accepts cancellations.
	 */
	private function service_with( CancellationQueue $queue, \Closure $clock, bool $works ): SubscriptionService {
		$registry = new GatewayRegistry();
		$registry->register( $works ? $this->f->mock : new MockGateway( 'short', 'https://example.org/', Mode::Test ) );
		return new SubscriptionService(
			$registry,
			$this->f->processor,
			$this->f->store,
			new AuditLog( $this->audit_rows, static fn(): int => 0, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			$clock,
			$queue
		);
	}

	/**
	 * The replacing donation is unpaid, the old one still running.
	 *
	 * @return array{0: Subscription, 1: Subscription, 2: Donation}
	 */
	private function pending_replacement(): array {
		$old = $this->pay_initial();
		$out = $this->f->service->restart( $old, 70000, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status );
		$donation = $this->f->store->find_donation( (string) $out->body['donation'] );
		$this->assertNotNull( $donation );
		$this->assertNotNull( $donation->subscription_id );
		$new = $this->f->store->find_subscription_by_id( $donation->subscription_id );
		$this->assertNotNull( $new );
		return array( $old, $new, $donation );
	}

	public function test_repeated_restart_reuses_the_unfinished_payment_page(): void {
		$old   = $this->pay_initial();
		$first = $this->f->service->restart( $old, 70000, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$again = $this->f->service->restart( $this->reload( $old ), 70000, 'iphash', 'cs_CZ', DonationFlow::NOW + 600 );
		$this->assertSame( 200, $again->status );
		$this->assertSame( $first->body['donation'], $again->body['donation'], 'The same unfinished donation.' );
		$this->assertSame( $first->body['redirect'], $again->body['redirect'], 'The same payment page.' );
		$this->assertCount( 2, $this->f->store->donor_subscriptions( $old->donor_id ), 'No third monthly donation.' );

		$other = $this->f->service->restart( $this->reload( $old ), 80000, 'iphash', 'cs_CZ', DonationFlow::NOW + 700 );
		$this->assertNotSame( $first->body['donation'], $other->body['donation'], 'Another amount is another donation.' );

		$late = $this->f->service->restart( $this->reload( $old ), 70000, 'iphash', 'cs_CZ', DonationFlow::NOW + DonationService::RESTART_REUSE_TTL + 1 );
		$this->assertNotSame( $first->body['donation'], $late->body['donation'], 'An old payment page is not reused.' );

		$this->pay_restart( (string) $first->body['donation'], 'evt_paid' );
		$after = $this->f->service->restart( $this->reload( $old ), 70000, 'iphash', 'cs_CZ', DonationFlow::NOW + 800 );
		$this->assertNotSame( $first->body['donation'], $after->body['donation'], 'A paid one is never offered again.' );
	}

	public function test_second_paid_replacement_is_cancelled_and_reported(): void {
		$old    = $this->pay_initial();
		$first  = $this->f->service->restart( $old, 70000, 'iphash', 'cs_CZ', DonationFlow::NOW );
		$second = $this->f->service->restart( $this->reload( $old ), 80000, 'iphash', 'cs_CZ', DonationFlow::NOW );

		$kept = $this->pay_restart( (string) $first->body['donation'], 'evt_a' );
		$this->assertSame( SubscriptionService::REASON_REPLACED, $this->reload( $old )->cancel_reason );
		$this->hooks = array();

		$extra = $this->pay_restart( (string) $second->body['donation'], 'evt_b' );
		$extra = $this->reload( $extra );
		$this->assertSame( SubscriptionStatus::Cancelled, $extra->status );
		$this->assertSame( SubscriptionService::REASON_DUPLICATE, $extra->cancel_reason );
		$this->assertSame( SubscriptionStatus::Active, $this->reload( $kept )->status, 'The first one stays.' );
		$this->assertContains( 'dcz_subscription_needs_attention', $this->hooks, 'The administrator is told.' );
		$actions = array_column( $this->audit_rows->rows['audit_log'], 'action' );
		$this->assertContains( 'subscription.needs_attention', $actions );
	}

	public function test_refused_cancellation_is_retried_then_needs_attention(): void {
		list( $old, $new, $donation ) = $this->pending_replacement();
		$queue                        = new CancellationQueue( new ArrayOptionStore() );
		$now                          = DonationFlow::NOW;
		$clock                        = static function () use ( &$now ): int {
			return $now;
		};
		$refusing                     = $this->service_with( $queue, $clock, false );

		$refusing->replace_previous( $new, $donation );
		$this->assertSame( SubscriptionStatus::Active, $this->reload( $old )->status, 'Gateway-collected: stays until the gateway stops it.' );
		$this->assertArrayHasKey( $old->public_id, $queue->all() );
		$this->assertFalse( $refusing->needs_attention( $this->reload( $old ) ) );

		$this->assertSame( 0, $refusing->retry_cancellations(), 'Not due yet.' );
		$this->assertSame( 0, $queue->all()[ $old->public_id ]['retries'] );

		foreach ( CancellationQueue::DELAYS as $i => $delay ) {
			$this->assertNotContains( 'dcz_subscription_needs_attention', $this->hooks, 'Retry ' . $i . ' still to come.' );
			$now += $delay;
			$refusing->retry_cancellations();
		}
		$this->assertSame( 3, $queue->all()[ $old->public_id ]['retries'], 'Three retries over several hours.' );
		$this->assertTrue( $refusing->needs_attention( $this->reload( $old ) ) );
		$this->assertSame( 1, $refusing->attention_count() );
		$this->assertSame( array( 'dcz_subscription_needs_attention' ), array_values( array_intersect( $this->hooks, array( 'dcz_subscription_needs_attention' ) ) ) );

		$now += 86400;
		$refusing->retry_cancellations();
		$this->assertCount( 1, array_keys( $this->hooks, 'dcz_subscription_needs_attention', true ), 'Alerted once, not every hour.' );

		// The administrator cancels it; the mark goes away.
		$this->service_with( $queue, $clock, true )->cancel( $this->reload( $old ), SubscriptionService::REASON_ADMIN );
		$this->assertSame( array(), $queue->all() );
	}

	public function test_refused_cancellation_succeeds_on_a_retry(): void {
		list( $old, $new, $donation ) = $this->pending_replacement();
		$queue                        = new CancellationQueue( new ArrayOptionStore() );
		$now                          = DonationFlow::NOW;
		$clock                        = static function () use ( &$now ): int {
			return $now;
		};
		$this->service_with( $queue, $clock, false )->replace_previous( $new, $donation );

		$now += CancellationQueue::DELAYS[0];
		$this->assertSame( 1, $this->service_with( $queue, $clock, true )->retry_cancellations() );
		$old = $this->reload( $old );
		$this->assertSame( SubscriptionStatus::Cancelled, $old->status );
		$this->assertSame( SubscriptionService::REASON_REPLACED, $old->cancel_reason );
		$this->assertSame( array(), $queue->all() );
		$this->assertNotContains( 'dcz_subscription_needs_attention', $this->hooks );
	}

	public function test_plugin_charged_donation_is_cancelled_locally_when_the_gateway_refuses(): void {
		list( $old, $new, $donation ) = $this->pending_replacement();
		$old->mode_of_renewal         = RenewalMode::GatewayMerchantInitiated;
		$this->f->store->update_subscription( $old );
		$queue = new CancellationQueue( new ArrayOptionStore() );

		$this->service_with( $queue, static fn(): int => DonationFlow::NOW, false )->replace_previous( $new, $donation );
		$old = $this->reload( $old );
		$this->assertSame( SubscriptionStatus::Cancelled, $old->status, 'GoPay: the plugin charges it, so nothing more is charged.' );
		$this->assertNull( $old->next_payment_at );
		$this->assertSame( array(), $queue->all(), 'No retries needed.' );
	}

	public function test_queue_ignores_bad_entries(): void {
		$options = new ArrayOptionStore();
		$options->set(
			CancellationQueue::OPTION,
			array(
				'not-an-id' => array( 'reason' => 'x' ),
				5           => 'junk',
			)
		);
		$queue = new CancellationQueue( $options );
		$this->assertSame( array(), $queue->all() );
		$queue->add( 'not-an-id', 'replaced', 0 );
		$this->assertSame( array(), $queue->all() );
	}
}
