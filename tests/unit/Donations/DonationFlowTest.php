<?php
/**
 * Creating donations from the public form and paying them through the mock gateway.
 *
 * Threat model rows (spec 23.1): card testing (rate limits, minimum card
 * amount), amount/campaign manipulation, forged and replayed notifications,
 * e-mail abuse (per-address limit), XSS payloads stored as plain text.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Donations;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class DonationFlowTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
	 * @param array<string, mixed> $input Body.
	 */
	private function create( array $input, string $ip = 'ip-hash-1' ): \DonateCZ\Donations\DonationOutcome {
		return $this->f->service->create( $input, $ip, 'cs_CZ', DonationFlow::NOW );
	}

	public function test_valid_request_creates_pending_donation_and_redirects(): void {
		$out = $this->create( $this->f->input() );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$this->assertTrue( $out->body['ok'] );
		$this->assertSame( 'redirect', $out->body['action'] );
		$this->assertStringStartsWith( 'https://example.org/?dcz_mock_checkout=1&donation=', $out->body['redirect'] );

		$d = $this->f->store->only();
		$this->assertSame( $out->body['donation'], $d->public_id );
		$this->assertSame( DonationStatus::Pending, $d->status );
		$this->assertSame( 50000, $d->amount->amount );
		$this->assertSame( 'mock', $d->gateway );
		$this->assertSame( 'card', $d->gateway_method );
		$this->assertSame( Mode::Test, $d->mode );
		$this->assertSame( 'ip-hash-1', $d->ip_hash );
		$this->assertSame( $this->f->mock->payment_id( $d->public_id ), $d->gateway_payment_id );
		$this->assertSame( 'jana@example.org', $this->f->store->donors[1]['email'] );
	}

	public function test_response_never_exposes_internal_ids(): void {
		$out = $this->create( $this->f->input() );
		$this->assertArrayNotHasKey( 'id', $out->body );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $out->body['donation'] );
	}

	public function test_missing_or_invalid_token_is_rejected(): void {
		foreach ( array( null, 'garbage', ( new \DonateCZ\Security\SessionToken( str_repeat( 'x', 32 ) ) )->issue( DonationFlow::NOW - 30 ) ) as $token ) {
			$out = $this->create( $this->f->input( array( 'token' => $token ) ) );
			$this->assertSame( 403, $out->status );
			$this->assertSame( 'session_expired', $out->body['code'] );
		}
		$this->assertSame( array(), $this->f->store->donations );
	}

	public function test_honeypot_and_too_fast_submissions_are_rejected(): void {
		$out = $this->create( $this->f->input( array( 'website' => 'http://spam.example' ) ) );
		$this->assertSame( 400, $out->status );

		$out = $this->create( $this->f->input( array(), 1 ) );
		$this->assertSame( 429, $out->status );
		$this->assertSame( 'too_fast', $out->body['code'] );
		$this->assertSame( array(), $this->f->store->donations );
	}

	public function test_rate_limit_per_ip(): void {
		$this->f->settings->update( array( 'rate_limit_ip' => 2 ) );
		$this->assertSame( 200, $this->create( $this->f->input( array( 'email' => 'a@example.org' ) ) )->status );
		$this->assertSame( 200, $this->create( $this->f->input( array( 'email' => 'b@example.org' ) ) )->status );
		$out = $this->create( $this->f->input( array( 'email' => 'c@example.org' ) ) );
		$this->assertSame( 429, $out->status );
		$this->assertSame( 'rate_limited', $out->body['code'] );
		$this->assertSame( 200, $this->create( $this->f->input( array( 'email' => 'd@example.org' ) ), 'ip-hash-2' )->status, 'Another IP is not blocked.' );
		$this->assertCount( 3, $this->f->store->donations );

		$warnings = array_filter( $this->f->log->rows['log'] ?? array(), static fn( array $r ): bool => 'warning' === $r['level'] );
		$this->assertNotEmpty( $warnings, 'Rate limit hits are logged.' );
	}

	public function test_rate_limit_per_email_stops_mail_bombing_from_many_ips(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, $this->create( $this->f->input(), 'ip-' . $i )->status );
		}
		$this->assertSame( 429, $this->create( $this->f->input(), 'ip-9' )->status );
		$this->assertSame( 429, $this->create( $this->f->input( array( 'email' => ' JANA@example.org ' ) ), 'ip-10' )->status, 'Normalized e-mail.' );
	}

	public function test_global_rate_limit(): void {
		$this->f->settings->update( array( 'rate_limit_global' => 2 ) );
		$this->create( $this->f->input( array( 'email' => 'a@example.org' ) ), 'ip-a' );
		$this->create( $this->f->input( array( 'email' => 'b@example.org' ) ), 'ip-b' );
		$this->assertSame( 429, $this->create( $this->f->input( array( 'email' => 'c@example.org' ) ), 'ip-c' )->status );
	}

	public function test_device_rate_limit_uses_the_session_token(): void {
		$this->f->settings->update( array( 'rate_limit_ip' => 2 ) );
		$token = $this->f->tokens->issue( DonationFlow::NOW - 30 );
		$this->create(
			$this->f->input(
				array(
					'token' => $token,
					'email' => 'a@example.org',
				)
			),
			'ip-a'
		);
		$this->create(
			$this->f->input(
				array(
					'token' => $token,
					'email' => 'b@example.org',
				)
			),
			'ip-b'
		);
		$this->assertSame(
			429,
			$this->create(
				$this->f->input(
					array(
						'token' => $token,
						'email' => 'c@example.org',
					)
				),
				'ip-c'
			)->status,
			'Same device, rotating IPs.'
		);
	}

	public function test_card_payment_below_minimum_is_rejected(): void {
		$this->f->campaigns->add( 8, array( 'min_amount' => 2000 ) );
		$out = $this->create(
			$this->f->input(
				array(
					'campaign' => 8,
					'amount'   => 5000,
				)
			)
		);
		$this->assertSame( 422, $out->status );
		$this->assertArrayHasKey( 'amount', (array) $out->body['fields'] );

		$this->f->settings->update( array( 'card_min_amount' => 20 ) );
		$this->assertSame(
			200,
			$this->create(
				$this->f->input(
					array(
						'campaign' => 8,
						'amount'   => 5000,
					)
				)
			)->status
		);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function manipulated_requests(): array {
		return array(
			'negative amount'         => array( array( 'amount' => -50000 ), 'amount' ),
			'zero amount'             => array( array( 'amount' => 0 ), 'amount' ),
			'float amount'            => array( array( 'amount' => 500.5 ), 'amount' ),
			'amount with haléře'      => array( array( 'amount' => 50050 ), 'amount' ),
			'amount above maximum'    => array( array( 'amount' => 100_000_00 + 100 ), 'amount' ),
			'huge amount'             => array( array( 'amount' => PHP_INT_MAX ), 'amount' ),
			'amount as array'         => array( array( 'amount' => array( 50000 ) ), 'amount' ),
			'amount string with dot'  => array( array( 'amount' => '500.00' ), 'amount' ),
			'unknown method'          => array( array( 'method' => 'bitcoin' ), 'method' ),
			'method as array'         => array( array( 'method' => array( 'card' ) ), 'method' ),
			'unknown frequency'       => array( array( 'frequency' => 'weekly' ), 'frequency' ),
			'no consent'              => array( array( 'consent' => false ), 'consent' ),
			'consent as string false' => array( array( 'consent' => 'false' ), 'consent' ),
			'invalid e-mail'          => array( array( 'email' => 'jana@' ), 'email' ),
			'e-mail with header'      => array( array( 'email' => "jana@example.org\r\nBcc: x@example.org" ), 'email' ),
			'missing name'            => array( array( 'first_name' => '   ' ), 'first_name' ),
			'name too long'           => array( array( 'last_name' => str_repeat( 'á', 101 ) ), 'last_name' ),
			'invalid UTF-8 name'      => array( array( 'first_name' => "\xC3\x28" ), 'first_name' ),
			'invalid phone'           => array( array( 'phone' => '123<script>' ), 'phone' ),
			'invalid company ID'      => array( array( 'ico' => '12345678' ), 'ico' ),
			'receipt without address' => array( array( 'tax_receipt' => true ), 'street' ),
		);
	}

	public function test_a_receipt_request_is_ignored_when_the_recipient_is_not_eligible(): void {
		$this->f->settings->update( array( 'receipts_eligible' => false ) );
		$out = $this->create( $this->f->input( array( 'tax_receipt' => true ) ) );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$this->assertFalse( $this->f->store->only()->tax_receipt_requested );
	}

	public function test_the_date_of_birth_is_kept_only_when_the_setting_is_on_and_a_receipt_is_requested(): void {
		$receipt = array(
			'tax_receipt' => true,
			'street'      => 'Květná 12',
			'city'        => 'Brno',
			'zip'         => '60200',
			'birth_date'  => '1980-05-17',
		);

		// Off by default: the value is ignored.
		$out = $this->create( $this->f->input( $receipt ) );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$this->assertArrayNotHasKey( 'birth_date', $this->f->store->donors[1] );

		$this->f->settings->update( array( 'receipt_birth_date' => true ) );
		foreach ( array( '17. 5. 1980', '1980-02-30', '1899-12-31', '2099-01-01', "1980-05-17\n" ) as $bad ) {
			$this->f->counters->rows = array(); // Not the rate limit under test.
			$out                     = $this->create( $this->f->input( array( 'birth_date' => $bad ) + $receipt ) );
			$this->assertSame( 422, $out->status, $bad );
			$this->assertArrayHasKey( 'birth_date', (array) $out->body['fields'], $bad );
		}

		// Without a receipt request it is not collected at all.
		$this->f->counters->rows = array();
		$out                     = $this->create(
			$this->f->input(
				array(
					'email'      => 'petr@example.org',
					'birth_date' => '1975-01-01',
				)
			)
		);
		$this->assertSame( 200, $out->status );
		$this->assertArrayNotHasKey( 'birth_date', $this->f->store->donors[2] );

		$out = $this->create( $this->f->input( array( 'email' => 'eva@example.org' ) + $receipt ) );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
		$this->assertSame( '1980-05-17', $this->f->store->donors[3]['birth_date'] );
	}

	public function test_monthly_is_rejected_without_a_recurring_method(): void {
		$this->f->without_monthly();
		$out = $this->create( $this->f->input( array( 'frequency' => 'monthly' ) ) );
		$this->assertSame( 422, $out->status );
		$this->assertArrayHasKey( 'frequency', (array) $out->body['fields'] );
		$this->assertSame( array(), $this->f->store->subscriptions );
	}

	/**
	 * @dataProvider manipulated_requests
	 * @param array<string, mixed> $override Changed fields.
	 */
	public function test_manipulated_request_is_rejected( array $override, string $field ): void {
		$out = $this->create( $this->f->input( $override ) );
		$this->assertSame( 422, $out->status );
		$this->assertArrayHasKey( $field, (array) $out->body['fields'] );
		$this->assertSame( array(), $this->f->store->donations, 'Nothing is stored.' );
	}

	public function test_unknown_inactive_or_unpublished_campaign_is_rejected(): void {
		$this->f->campaigns->add( 9, array( 'status' => 'paused' ) );
		$this->f->campaigns->add( 10 )->published = false;
		foreach ( array( 999, '7 OR 1=1', 9, 10, -7, array( 7 ) ) as $i => $campaign ) {
			$out = $this->create(
				$this->f->input(
					array(
						'campaign' => $campaign,
						'email'    => 'c' . $i . '@example.org',
					)
				),
				'ip-' . $i
			);
			$this->assertSame( 422, $out->status, (string) json_encode( $campaign ) );
			$this->assertArrayHasKey( 'campaign', (array) $out->body['fields'] );
		}
	}

	public function test_amount_outside_suggestions_is_rejected_when_custom_amounts_are_off(): void {
		$this->f->campaigns->add( 11, array( 'allow_custom_amount' => false ) );
		$this->assertSame(
			422,
			$this->create(
				$this->f->input(
					array(
						'campaign' => 11,
						'amount'   => 30000,
					)
				)
			)->status
		);
		$this->assertSame(
			200,
			$this->create(
				$this->f->input(
					array(
						'campaign' => 11,
						'amount'   => 20000,
					)
				)
			)->status
		);
	}

	public function test_method_excluded_by_campaign_is_rejected(): void {
		$this->f->campaigns->add( 12, array( 'methods_override' => array( 'qr' ) ) );
		$this->assertSame( 422, $this->create( $this->f->input( array( 'campaign' => 12 ) ) )->status );
	}

	public function test_fee_is_computed_on_the_server_only(): void {
		$this->f->routing->save(
			array(
				'card' => array(
					'fee_bp'    => 150,
					'fee_fixed' => 200,
				),
			)
		);
		$out = $this->create(
			$this->f->input(
				array(
					'cover_fees'         => true,
					'fee'                => 1,
					'fee_covered_amount' => 1,
				)
			)
		);
		$this->assertSame( 200, $out->status );
		$d = $this->f->store->only();
		$this->assertSame( 50000, $d->amount->amount );
		$this->assertSame( 965, $d->fee_covered_amount );
		$this->assertSame( 50965, $d->charged_amount()->amount );
	}

	public function test_options_the_campaign_does_not_allow_are_ignored(): void {
		$this->f->campaigns->add(
			13,
			array(
				'allow_message'       => false,
				'allow_anonymous'     => false,
				'allow_dedication'    => false,
				'tax_receipt_enabled' => false,
			)
		);
		$out = $this->create(
			$this->f->input(
				array(
					'campaign'        => 13,
					'message'         => 'Hello',
					'anonymous'       => true,
					'dedication_type' => 'in_memory',
					'dedication_name' => 'Babička',
					'tax_receipt'     => true,
				)
			)
		);
		$this->assertSame( 200, $out->status );
		$d = $this->f->store->only();
		$this->assertSame( '', $d->message );
		$this->assertFalse( $d->is_anonymous );
		$this->assertSame( '', $d->dedication_type );
		$this->assertFalse( $d->tax_receipt_requested );
	}

	public function test_xss_payloads_are_stored_as_plain_text(): void {
		$this->f->campaigns->add(
			14,
			array(
				'allow_message'    => true,
				'allow_dedication' => true,
			)
		);
		$out = $this->create(
			$this->f->input(
				array(
					'campaign'        => 14,
					'first_name'      => '<img src=x onerror=alert(1)>Jana',
					'message'         => "Ahoj <script>alert('x')</script>\u{202E}gnp.exe",
					'dedication_type' => 'in_honor',
					'dedication_name' => '"><svg onload=alert(1)>Eva',
				)
			)
		);
		$this->assertSame( 200, $out->status );
		$d = $this->f->store->only();
		$this->assertSame( 'Jana', $this->f->store->donors[1]['first_name'] );
		$this->assertStringNotContainsString( '<', $d->message );
		$this->assertStringNotContainsString( "\u{202E}", $d->message, 'Bidi override removed.' );
		$this->assertStringNotContainsString( '<', $d->dedication_name );
	}

	public function test_existing_donor_is_not_overwritten_from_the_public_form(): void {
		$this->create(
			$this->f->input(
				array(
					'first_name' => 'Jana',
					'phone'      => '',
				)
			)
		);
		$this->create(
			$this->f->input(
				array(
					'first_name' => 'Attacker',
					'phone'      => '+420 777 123 456',
				)
			)
		);
		$this->assertCount( 1, $this->f->store->donors );
		$this->assertSame( 'Jana', $this->f->store->donors[1]['first_name'] );
		$this->assertSame( '+420 777 123 456', $this->f->store->donors[1]['phone'], 'Only empty fields are filled.' );
	}

	public function test_mock_gateway_cannot_take_live_donations(): void {
		$live = new DonationFlow( Mode::Live );
		$live->routing->save( array( 'card' => array( 'gateway' => 'mock' ) ) );
		// In live mode the mock gateway is not offered at all.
		$out = $live->service->create( $live->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 422, $out->status );
		$this->assertArrayHasKey( 'method', (array) $out->body['fields'] );
	}

	public function test_signed_paid_notification_marks_donation_paid(): void {
		$this->create( $this->f->input() );
		$d = $this->f->store->only();

		$result = $this->deliver( $this->notification( $d->public_id, 'paid', 50000 ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $result );
		$paid = $this->f->store->only();
		$this->assertSame( DonationStatus::Paid, $paid->status );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', DonationFlow::NOW ), $paid->paid_at );
	}

	public function test_duplicate_notification_is_processed_once(): void {
		$this->create( $this->f->input() );
		$d    = $this->f->store->only();
		$body = $this->notification( $d->public_id, 'paid', 50000, 'evt_same' );

		$changes = 0;
		add_action(
			'dcz_donation_status_changed',
			static function () use ( &$changes ): void {
				++$changes;
			}
		);
		$this->assertSame( PaymentProcessor::PROCESSED, $this->deliver( $body ) );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->deliver( $body ) );
		$this->assertSame( 1, $changes );
	}

	public function test_notification_with_wrong_amount_currency_or_mode_is_rejected(): void {
		$this->create( $this->f->input() );
		$d = $this->f->store->only();

		$this->assertSame( PaymentProcessor::ERROR, $this->deliver( $this->notification( $d->public_id, 'paid', 100 ) ) );
		$this->assertSame( PaymentProcessor::ERROR, $this->deliver( $this->notification( $d->public_id, 'paid', 50000, null, 'EUR' ) ) );
		$this->assertSame( PaymentProcessor::ERROR, $this->deliver( $this->notification( $d->public_id, 'paid', 50000, null, 'CZK', 'live' ) ) );
		$this->assertSame( PaymentProcessor::ERROR, $this->deliver( $this->notification( '00000000-0000-4000-8000-000000000000', 'paid', 50000 ) ) );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status );
	}

	public function test_forged_notification_is_rejected_before_processing(): void {
		$this->create( $this->f->input() );
		$d    = $this->f->store->only();
		$body = $this->notification( $d->public_id, 'paid', 50000 );

		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', hash_hmac( 'sha256', $body, 'wrong-secret' ) );
		$this->expectException( InvalidNotification::class );
		$this->f->mock->handle_webhook( $request );
	}

	public function test_paid_donation_cannot_be_failed_by_a_later_event(): void {
		$this->create( $this->f->input() );
		$d = $this->f->store->only();
		$this->deliver( $this->notification( $d->public_id, 'paid', 50000 ) );
		$this->assertSame( PaymentProcessor::IGNORED, $this->deliver( $this->notification( $d->public_id, 'failed', 50000 ) ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
	}

	public function test_event_for_another_gateway_is_rejected(): void {
		$this->create( $this->f->input() );
		$d     = $this->f->store->only();
		$event = new NormalizedEvent( 'stripe', 'evt_1', NormalizedEvent::PAYMENT_PAID, $d->public_id, null, null, 50000, 'CZK', Mode::Test );
		$this->assertSame( PaymentProcessor::ERROR, $this->f->processor->process( $event ) );
	}

	public function test_mock_checkout_goes_through_signature_verification(): void {
		$this->create( $this->f->input() );
		$d        = $this->f->store->only();
		$checkout = new \DonateCZ\Frontend\MockCheckout( $this->f->mock, $this->f->store, $this->f->processor );
		$this->assertSame( PaymentProcessor::PROCESSED, $checkout->deliver( $d->public_id, 'paid' ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
		$this->assertSame( PaymentProcessor::ERROR, $checkout->deliver( '00000000-0000-4000-8000-000000000000', 'paid' ) );
	}

	public function test_paid_donation_counts_towards_campaign_totals(): void {
		$this->create( $this->f->input() );
		$this->create(
			$this->f->input(
				array(
					'email'  => 'eva@example.org',
					'amount' => 20000,
				)
			)
		);
		$first = \DonateCZ\Domain\Donation::from_row( $this->f->store->donations[1] );
		$this->deliver( $this->notification( $first->public_id, 'paid', 50000 ) );

		$progress = new \DonateCZ\Campaigns\ProgressService( $this->f->store, Mode::Test );
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		$campaign->settings['goal_value'] = 100000;
		$data                             = $progress->progress( $campaign, DonationFlow::NOW );
		$this->assertSame( 50000, $data['raised'] );
		$this->assertSame( 1, $data['donations'] );
		$this->assertSame( 50, $data['percent'] );
		$this->assertSame( 0, ( new \DonateCZ\Campaigns\ProgressService( $this->f->store, Mode::Live ) )->progress( $campaign, DonationFlow::NOW )['raised'], 'Test donations never count in live mode.' );
	}

	/**
	 * Builds a signed mock notification body.
	 */
	private function notification( string $public_id, string $status, int $amount, ?string $event_id = null, string $currency = 'CZK', string $mode = 'test' ): string {
		return (string) json_encode(
			array(
				'event_id'   => $event_id ?? 'evt_' . bin2hex( random_bytes( 4 ) ),
				'status'     => $status,
				'donation'   => $public_id,
				'payment_id' => $this->f->mock->payment_id( $public_id ),
				'amount'     => $amount,
				'currency'   => $currency,
				'mode'       => $mode,
			)
		);
	}

	/**
	 * Verifies and processes a notification body.
	 */
	private function deliver( string $body ): string {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', $this->f->mock->sign( $body ) );
		$result = '';
		foreach ( $this->f->mock->handle_webhook( $request ) as $event ) {
			$result = $this->f->processor->process( $event );
		}
		return $result;
	}
}
