<?php
/**
 * Failure reasons of payments and the history of subscription states (M8,
 * OPEN-QUESTIONS 117 and 118).
 *
 * Threat model rows (spec 23.1): no card data or personal data is stored
 * from gateway messages (sensitive data in logs and the database); the
 * reason is set only from a server-side event, never from the return URL.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\SubscriptionHistory;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class FailureReasonTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	private function donation( string $frequency = 'once' ): Donation {
		$out = $this->f->service->create( $this->f->input( array( 'frequency' => $frequency ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$donation = $this->f->store->find_donation_by_id( (int) array_key_last( $this->f->store->donations ) );
		$this->assertNotNull( $donation );
		return $donation;
	}

	public function test_code_is_a_short_machine_word(): void {
		$this->assertSame( 'gopay_canceled', FailureReason::code( ' GoPay CANCELED ' ) );
		$this->assertSame( 'paypal_payer_cannot_pay', FailureReason::for_event( NormalizedEvent::PAYMENT_FAILED, 'paypal', 'PAYER_CANNOT_PAY' ) );
		$this->assertSame( '', FailureReason::for_event( NormalizedEvent::PAYMENT_PAID, 'paypal', 'COMPLETED' ), 'Only failures carry a reason.' );
		$this->assertSame( 'csob_status_6_script', FailureReason::code( 'csob_status_6<script>' ) );
		$this->assertSame( FailureReason::CODE_LENGTH, strlen( FailureReason::code( str_repeat( 'a', 300 ) ) ) );
	}

	public function test_message_carries_no_card_or_personal_data(): void {
		$raw = "<b>Card</b> 4111 1111 1111 1111 declined for jana.novakova@example.org,\n phone +420 777-123-456, see https://pay.example/x?card=4111111111111111\u{0007}";
		$out = FailureReason::message( $raw );
		$this->assertSame( 'Card [number] declined for [e-mail] phone +[number], see [url]', $out );
		$this->assertStringNotContainsString( '4111', $out );
		$this->assertStringNotContainsString( '@', $out );
		$this->assertSame( 'Code 05 at 12:30', FailureReason::message( 'Code 05 at 12:30' ), 'Short numbers stay.' );
		$this->assertSame( FailureReason::MESSAGE_LENGTH, mb_strlen( FailureReason::message( str_repeat( 'ž', 500 ) ) ) );
	}

	public function test_failed_one_time_donation_stores_the_cleaned_reason(): void {
		$donation = $this->donation();
		$this->f->processor->process(
			new NormalizedEvent(
				gateway: 'mock',
				event_id: 'fail-1',
				type: NormalizedEvent::PAYMENT_FAILED,
				donation_public_id: $donation->public_id,
				gateway_payment_id: $donation->gateway_payment_id,
				mode: Mode::Test,
				failure_reason: 'Mock DECLINED',
				failure_message: 'Card 5555 5555 5555 4444 of jana@example.org was declined',
			)
		);
		$stored = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $stored );
		$this->assertSame( DonationStatus::Failed, $stored->status );
		$this->assertSame( 'mock_declined', $stored->failure_code );
		$this->assertSame( 'Card [number] of [e-mail] was declined', $stored->failure_message );
	}

	public function test_status_query_gives_a_code_from_the_gateway_state(): void {
		$donation = $this->donation();
		$payment  = $donation->gateway_payment_id ?? $this->f->mock->payment_id( $donation->public_id );
		$this->f->mock->handle_webhook( $this->webhook( 'cancelled', $payment ) );
		$this->f->processor->process( $this->f->mock->fetch_status( $donation ) );
		$stored = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $stored );
		$this->assertSame( DonationStatus::Cancelled, $stored->status );
		$this->assertSame( 'mock_cancelled', $stored->failure_code );
		$this->assertSame( '', $stored->failure_message );
	}

	public function test_plugin_sets_its_own_codes(): void {
		$abandoned = $this->donation();
		$this->assertTrue( $this->f->processor->abandon( $abandoned->public_id ) );
		$this->assertSame( FailureReason::NOT_PAID_IN_TIME, $this->f->store->find_donation( $abandoned->public_id )?->failure_code );

		$unstarted = $this->donation();
		$this->f->processor->fail_unstarted( $unstarted );
		$this->assertSame( FailureReason::NOT_STARTED, $this->f->store->find_donation( $unstarted->public_id )?->failure_code );
	}

	public function test_every_subscription_status_change_is_recorded(): void {
		$rows    = new MemoryTableWriter();
		$history = new SubscriptionHistory( $this->f->store, new AuditLog( $rows, static fn(): int => 0, static fn(): string => '', static fn(): int => DonationFlow::NOW ), static fn(): int => DonationFlow::NOW );
		$history->register();

		$this->donation( 'monthly' );
		$subscription = $this->f->store->only_subscription();

		// A save without a status change records nothing.
		$subscription->failed_attempts = 1;
		$this->f->store->update_subscription( $subscription );

		$subscription->status = SubscriptionStatus::Active;
		$this->f->store->update_subscription( $subscription );
		$subscription->status = SubscriptionStatus::Cancelled;
		$this->f->store->update_subscription( $subscription );

		$audit = array_values( array_filter( $rows->rows['audit_log'] ?? array(), static fn( array $r ): bool => 'subscription.status_changed' === $r['action'] ) );
		$this->assertSame(
			array( '{"from":"","to":"pending","mode":"test"}', '{"from":"pending","to":"active","mode":"test"}', '{"from":"active","to":"cancelled","mode":"test"}' ),
			array_map( static fn( array $r ): string => (string) $r['context'], $audit )
		);
		$this->assertSame( $subscription->public_id, $audit[0]['entity_id'] );

		$events = array_values( array_filter( $this->f->store->events, static fn( string $key ): bool => str_starts_with( $key, SubscriptionHistory::GATEWAY . '|' ), ARRAY_FILTER_USE_KEY ) );
		$this->assertSame( array( 'subscription.pending', 'subscription.active', 'subscription.cancelled' ), array_column( $events, 'type' ) );
		$this->assertSame( array( 'created', 'from pending', 'from active' ), array_column( $events, 'error' ) );
	}

	/**
	 * Signed mock webhook that sets a payment state.
	 */
	private function webhook( string $status, string $payment ): \WP_REST_Request {
		$body    = (string) wp_json_encode(
			array(
				'event_id'   => 'state_' . $status . '_' . $payment,
				'status'     => $status,
				'payment_id' => $payment,
			)
		);
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', $this->f->mock->sign( $body ) );
		return $request;
	}
}
