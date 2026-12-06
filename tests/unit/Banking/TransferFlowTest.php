<?php
/**
 * Bank transfer donations: instructions, e-mails, reminders, abandonment
 * and "mark as paid" (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\TransferPayments;
use DonateCZ\Banking\TransferScheduler;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\StatusUnavailable;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class TransferFlowTest extends WpTestCase {

	private DonationFlow $f;
	private TransferInstructions $instructions;
	private TransferGateway $gateway;

	/** @var list<array{to: string, subject: string, html: string, text: string, attachments: array<string, string>}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek Střecha',
				'bank_account'      => '19-2000145399/0800',
				'bank_name'         => 'Česká spořitelna',
				'transfer_message'  => 'Dar {campaign}',
			)
		);
		$this->instructions = new TransferInstructions( $this->f->settings, $this->f->campaigns );
		$this->gateway      = new TransferGateway( $this->instructions, new VariableSymbols( $this->f->store ) );
		$this->f->gateways->register( $this->gateway );

		$emails        = new EmailSettings( $this->f->options );
		$transport     = function ( string $to, string $subject, string $html, array $headers, string $text, array $attachments = array() ): bool {
			unset( $headers );
			$this->sent[] = array(
				'to'          => $to,
				'subject'     => $subject,
				'html'        => $html,
				'text'        => $text,
				'attachments' => $attachments,
			);
			return true;
		};
		$notifications = new Notifications(
			$emails,
			new Mailer( $emails, $this->f->logger, $transport, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example',
			null,
			null,
			$this->instructions
		);
		$notifications->register();
	}

	/**
	 * Creates a transfer donation.
	 *
	 * @param array<string, mixed> $overrides Input overrides.
	 * @return array<string, mixed> Response body.
	 */
	private function donate( array $overrides = array() ): array {
		$outcome = $this->f->service->create( $this->f->input( array( 'method' => 'transfer' ) + $overrides ), 'ip', 'cs', DonationFlow::NOW );
		$this->assertSame( 200, $outcome->status, (string) json_encode( $outcome->body ) );
		return $outcome->body;
	}

	public function test_one_time_transfer_waits_with_a_variable_symbol(): void {
		$body = $this->donate();
		$this->assertSame( 'transfer', $body['action'] );
		$data = (array) $body['data'];
		$this->assertMatchesRegularExpression( '/^[1-9]\d{9}$/D', $data['variable_symbol'] );
		$this->assertSame( '19-2000145399/0800', $data['account'] );
		$this->assertSame( 'CZ65 0800 0000 1920 0014 5399', $data['iban'] );
		$this->assertSame( 'Česká spořitelna', $data['bank'] );
		$this->assertSame( '500 Kč', str_replace( "\u{00A0}", ' ', $data['amount'] ) );
		$this->assertStringStartsWith( '<svg ', $data['qr_svg'] );
		$this->assertArrayNotHasKey( 'spayd', $data );
		$this->assertFalse( $data['standing_order'] );

		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $donation );
		$this->assertSame( DonationStatus::AwaitingTransfer, $donation->status );
		$this->assertSame( $data['variable_symbol'], $donation->variable_symbol );
		$this->assertSame( TransferGateway::ID, $donation->gateway );
	}

	public function test_instructions_e_mail_has_the_qr_png_and_no_donor_text(): void {
		$body = $this->donate(
			array(
				'first_name' => 'Visit https://spam.example',
				'message'    => 'Buy cheap pills at https://spam.example',
			)
		);
		$this->assertCount( 1, $this->sent );
		$mail = $this->sent[0];
		$this->assertSame( 'jana@example.org', $mail['to'] );
		$vs = ( (array) $body['data'] )['variable_symbol'];
		$this->assertStringContainsString( 'Variable symbol: ' . $vs, $mail['text'] );
		$this->assertStringContainsString( 'CZ65 0800 0000 1920 0014 5399', $mail['text'] );
		$this->assertStringNotContainsString( 'spam.example', $mail['text'], 'No free donor fields in the e-mail (spec 23.1).' );
		$this->assertStringNotContainsString( 'spam.example', $mail['html'] );
		$this->assertArrayHasKey( 'qr-platba.png', $mail['attachments'] );
		$this->assertStringStartsWith( "\x89PNG", $mail['attachments']['qr-platba.png'] );
	}

	public function test_transfer_e_mails_are_limited_per_address(): void {
		$limit = (int) $this->f->settings->get( 'rate_limit_email' );
		for ( $i = 0; $i < $limit; $i++ ) {
			$this->donate( array( 'email' => 'victim@example.org' ) );
		}
		$outcome = $this->f->service->create(
			$this->f->input(
				array(
					'method' => 'transfer',
					'email'  => 'victim@example.org',
				)
			),
			'ip2',
			'cs',
			DonationFlow::NOW
		);
		$this->assertSame( 429, $outcome->status );
		$this->assertCount( $limit, array_filter( $this->sent, static fn( array $m ): bool => 'victim@example.org' === $m['to'] ) );
	}

	public function test_monthly_transfer_is_a_standing_order_with_the_subscription_symbol(): void {
		$body = $this->donate( array( 'frequency' => 'monthly' ) );
		$data = (array) $body['data'];
		$this->assertTrue( $data['standing_order'] );

		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $donation );
		$this->assertNull( $donation->variable_symbol, 'Payments of a standing order carry no symbol of their own.' );
		$subscription = $this->f->store->find_subscription_by_id( (int) $donation->subscription_id );
		$this->assertNotNull( $subscription );
		$this->assertSame( $data['variable_symbol'], $subscription->variable_symbol );
		$this->assertSame( RenewalMode::BankStandingOrder, $subscription->mode_of_renewal );
		$this->assertSame( SubscriptionStatus::Pending, $subscription->status );
		$this->assertStringContainsString( 'standing order', $this->sent[0]['text'] );
		$this->assertSame( $subscription->id, $this->f->store->find_subscription_by_variable_symbol( (string) $subscription->variable_symbol )?->id );
	}

	public function test_variable_symbols_never_collide(): void {
		$first = $this->donate();
		$vs    = ( (array) $first['data'] )['variable_symbol'];
		$this->assertTrue( $this->f->store->variable_symbol_taken( $vs ) );

		$values  = array( (int) $vs, (int) $vs, 1234567891 );
		$symbols = new VariableSymbols(
			$this->f->store,
			10,
			static function () use ( &$values ): int {
				return (int) array_shift( $values );
			}
		);
		$this->assertSame( '1234567891', $symbols->next() );

		$always = new VariableSymbols( $this->f->store, 10, static fn(): int => (int) $vs );
		$this->expectException( \RuntimeException::class );
		$always->next();
	}

	public function test_variable_symbol_length_and_normalization(): void {
		$short = new VariableSymbols( $this->f->store, 6 );
		$this->assertMatchesRegularExpression( '/^[1-9]\d{5}$/D', $short->next() );
		$this->assertMatchesRegularExpression( '/^[1-9]\d{5}$/D', ( new VariableSymbols( $this->f->store, 2 ) )->next(), 'At least 6 digits.' );
		$this->assertSame( '42', VariableSymbols::normalize( '0000000042' ) );
		$this->assertSame( '42', VariableSymbols::normalize( 42 ) );
		$this->assertSame( '', VariableSymbols::normalize( '12a' ) );
		$this->assertSame( '', VariableSymbols::normalize( '12345678901' ) );
		$this->assertSame( '', VariableSymbols::normalize( null ) );
	}

	public function test_without_an_account_the_method_is_unavailable(): void {
		$this->f->settings->update( array( 'bank_account' => '' ) );
		$this->assertFalse( $this->gateway->is_configured() );
		$outcome = $this->f->service->create( $this->f->input( array( 'method' => 'transfer' ) ), 'ip', 'cs', DonationFlow::NOW );
		$this->assertNotSame( 200, $outcome->status );
		$this->assertSame( array(), $this->sent );
	}

	public function test_settings_keep_only_valid_accounts(): void {
		$clean = $this->f->settings->sanitize( array( 'bank_account' => '19-2000145398/0800' ) );
		$this->assertSame( '19-2000145399/0800', $clean['bank_account'], 'An invalid account keeps the stored one.' );
		$clean = $this->f->settings->sanitize( array( 'bank_account' => 'CZ65 0800 0000 1920 0014 5399' ) );
		$this->assertSame( '19-2000145399/0800', $clean['bank_account'], 'An IBAN is stored as the Czech number.' );
		$clean = $this->f->settings->sanitize( array( 'bank_account' => '<script>' ) );
		$this->assertSame( '19-2000145399/0800', $clean['bank_account'] );
	}

	public function test_campaign_account_overrides_the_site_account(): void {
		$this->f->campaigns->add( 8, array( 'bank_account_override' => '2000145399/2010' ) );
		$this->f->campaigns->add( 9, array( 'bank_account_override' => 'not an account' ) );
		$this->assertSame( '2000145399/2010', $this->instructions->account( 8 )?->local() );
		$this->assertSame( '19-2000145399/0800', $this->instructions->account( 9 )?->local(), 'Invalid override falls back.' );
		$this->assertSame( '19-2000145399/0800', $this->instructions->account( null )?->local() );
	}

	public function test_message_template_is_safe_for_spayd(): void {
		$this->f->settings->update( array( 'transfer_message' => "Dar\n{campaign} * VS {vs}" ) );
		$message = $this->instructions->message( 7, '123' );
		$this->assertStringNotContainsString( "\n", $message );
		$this->assertLessThanOrEqual( 60, mb_strlen( $message ) );
		$this->assertStringContainsString( 'VS 123', $message );
	}

	public function test_gateway_never_changes_state_from_outside(): void {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/transfer' );
		$request->set_body( '{"status":"paid"}' );
		try {
			$this->gateway->handle_webhook( $request );
			$this->fail( 'Transfers accept no notifications.' );
		} catch ( InvalidNotification $e ) {
			$this->assertStringContainsString( 'no notifications', $e->getMessage() );
		}
		$this->assertSame( '', $this->gateway->handle_return( new \WP_REST_Request( 'GET', '/' ) )->donation_public_id );
		$this->expectException( StatusUnavailable::class );
		$this->gateway->fetch_status( new Donation( \DonateCZ\Domain\Money::of( 100 ) ) );
	}

	public function test_reminder_once_then_abandoned_and_a_late_payment_still_counts(): void {
		$body       = $this->donate();
		$this->sent = array();
		$audit      = new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW );
		$run        = fn( int $offset ): array => ( new TransferScheduler( $this->f->store, $this->f->processor, $this->f->logger, static fn(): array => array( 7, 14 ), static fn(): int => DonationFlow::NOW + $offset ) )->run();

		$this->assertSame(
			array(
				'abandoned' => 0,
				'reminded'  => 0,
			),
			$run( 6 * 86400 )
		);
		$this->assertSame(
			array(
				'abandoned' => 0,
				'reminded'  => 1,
			),
			$run( 7 * 86400 + 60 )
		);
		$this->assertSame(
			array(
				'abandoned' => 0,
				'reminded'  => 0,
			),
			$run( 8 * 86400 ),
			'Only one reminder.'
		);
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'not received', $this->sent[0]['subject'] );
		$this->assertArrayHasKey( 'qr-platba.png', $this->sent[0]['attachments'] );

		$this->assertSame(
			array(
				'abandoned' => 1,
				'reminded'  => 0,
			),
			$run( 14 * 86400 + 60 )
		);
		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertSame( DonationStatus::Abandoned, $donation?->status );

		$payments = new TransferPayments( $this->f->processor, $audit );
		$this->assertTrue( TransferPayments::can_mark_paid( $donation ) );
		$this->assertTrue( $payments->mark_paid( $donation ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $body['donation'] )?->status );
	}

	public function test_reminders_can_be_turned_off(): void {
		$this->donate();
		$this->sent = array();
		$scheduler  = new TransferScheduler( $this->f->store, $this->f->processor, $this->f->logger, static fn(): array => array( 0, 14 ), static fn(): int => DonationFlow::NOW + 10 * 86400 );
		$this->assertSame(
			array(
				'abandoned' => 0,
				'reminded'  => 0,
			),
			$scheduler->run()
		);
		$this->assertSame( array(), $this->sent );
	}

	public function test_mark_paid_is_idempotent_and_audited(): void {
		$body     = $this->donate();
		$writer   = new MemoryTableWriter();
		$audit    = new AuditLog( $writer, static fn(): int => 5, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW );
		$payments = new TransferPayments( $this->f->processor, $audit );
		$paid     = array();
		add_action(
			'dcz_donation_paid',
			static function ( Donation $d ) use ( &$paid ): void {
				$paid[] = $d->public_id;
			}
		);
		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $donation );
		$this->assertTrue( $payments->mark_paid( $donation ) );
		$this->assertFalse( $payments->mark_paid( $donation ), 'A second click changes nothing.' );
		$fresh = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $fresh );
		$this->assertFalse( $payments->mark_paid( $fresh ) );
		$this->assertSame( array( $body['donation'] ), $paid, 'The paid e-mail and hooks run once.' );
		$this->assertSame( 'donation.marked_paid', $writer->rows['audit_log'][0]['action'] );
		$this->assertSame( 5, $writer->rows['audit_log'][0]['user_id'] );
	}

	public function test_only_transfers_can_be_marked_paid(): void {
		$outcome  = $this->f->service->create( $this->f->input(), 'ip', 'cs', DonationFlow::NOW );
		$donation = $this->f->store->find_donation( (string) $outcome->body['donation'] );
		$this->assertNotNull( $donation );
		$this->assertFalse( TransferPayments::can_mark_paid( $donation ), 'Card payments are confirmed by the gateway only.' );
		$payments = new TransferPayments( $this->f->processor, new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ) );
		$this->assertFalse( $payments->mark_paid( $donation ) );
		$this->assertSame( DonationStatus::Pending, $this->f->store->find_donation( $donation->public_id )?->status );
	}

	public function test_paid_standing_order_activates_the_subscription(): void {
		$body     = $this->donate( array( 'frequency' => 'monthly' ) );
		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $donation );
		$payments = new TransferPayments( $this->f->processor, new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ) );
		$this->assertTrue( $payments->mark_paid( $donation ) );
		$subscription = $this->f->store->find_subscription_by_id( (int) $donation->subscription_id );
		$this->assertSame( SubscriptionStatus::Active, $subscription?->status );
	}

	public function test_transfer_event_from_another_gateway_is_rejected(): void {
		$body     = $this->donate();
		$donation = $this->f->store->find_donation( $body['donation'] );
		$this->assertNotNull( $donation );
		$result = $this->f->processor->process(
			new NormalizedEvent(
				gateway: 'mock',
				event_id: 'forged',
				type: NormalizedEvent::PAYMENT_PAID,
				donation_public_id: $donation->public_id,
				amount: $donation->charged_amount()->amount,
				currency: 'CZK',
			)
		);
		$this->assertSame( 'error', $result );
		$this->assertSame( DonationStatus::AwaitingTransfer, $this->f->store->find_donation( $donation->public_id )?->status );
	}

	public function test_mailer_accepts_only_png_attachments_with_safe_names(): void {
		$got    = array();
		$mailer = new Mailer(
			new EmailSettings( $this->f->options ),
			$this->f->logger,
			static function ( string $to, string $subject, string $html, array $headers, string $text, array $attachments ) use ( &$got ): bool {
				unset( $to, $subject, $html, $headers, $text );
				$got = $attachments;
				return true;
			}
		);
		$png    = "\x89PNG\n\x1A\n";
		$this->assertTrue(
			$mailer->send(
				'jana@example.org',
				'S',
				'<p>x</p>',
				'x',
				'test',
				array(
					'qr-platba.png'  => $png,
					'../../evil.png' => $png,
					'a.png
Bcc: x@y'                            => $png,
					'script.php'     => $png,
					'fake.png'       => '<?php echo 1;',
				)
			)
		);
		$this->assertSame( array( 'qr-platba.png' ), array_keys( $got ) );
	}

	public function test_settings_defaults(): void {
		$defaults = Settings::defaults();
		$this->assertSame( 10, $defaults['variable_symbol_length'] );
		$this->assertSame( 7, $defaults['transfer_reminder_days'] );
		$this->assertSame( 14, $defaults['transfer_abandon_days'] );
	}
}
