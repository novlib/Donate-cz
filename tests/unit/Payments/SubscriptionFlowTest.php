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
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\SubscriptionLifecycle;
use DonateCZ\Payments\SubscriptionService;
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
		foreach ( array( 'dcz_subscription_activated', 'dcz_subscription_renewed', 'dcz_subscription_payment_failed', 'dcz_subscription_cancelled', 'dcz_subscription_completed' ) as $hook ) {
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

	public function test_failed_payments_lead_to_past_due_with_one_dunning_notice(): void {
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
		$this->assertSame( 1, count( array_keys( $this->hooks, 'dcz_subscription_payment_failed', true ) ), 'The gateway retries itself: one notice only.' );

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
}
