<?php
/**
 * Matching of bank movements, the download job, the token monitor and the
 * bank transfers screen (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Admin\BankPage;
use DonateCZ\Banking\BankProviderError;
use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\Matcher;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryBankTransactionStore;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class BankMatchingTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryBankTransactionStore $transactions;
	private FakeHttpClient $bank;
	private FioApiProvider $provider;
	private BankSync $sync;
	private MemoryTableWriter $audit_rows;
	private string $token;
	private int $clock = DonationFlow::NOW;

	/** @var list<array{to: string, subject: string, text: string}> */
	private array $sent = array();

	/** @var list<string> */
	private array $paid = array();

	protected function setUp(): void {
		parent::setUp();
		MemoryLock::$held = array();
		$this->f          = new DonationFlow();
		$this->f->settings->update(
			array(
				'bank_account'  => '2000145399/2010',
				'contact_email' => 'office@example.org',
			)
		);
		$instructions = new TransferInstructions( $this->f->settings, $this->f->campaigns );
		$this->f->gateways->register( new TransferGateway( $instructions, new VariableSymbols( $this->f->store ) ) );

		$this->token = substr( str_repeat( bin2hex( random_bytes( 16 ) ), 2 ), 0, 64 );
		$this->f->settings->set_secret( FioApiProvider::TOKEN_SECRET, $this->token );
		$this->bank         = new FakeHttpClient();
		$this->transactions = new MemoryBankTransactionStore();
		$settings           = $this->f->settings;
		$this->provider     = new FioApiProvider(
			$this->bank,
			$this->f->options,
			static fn(): string => $settings->get_secret( FioApiProvider::TOKEN_SECRET ),
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			fn(): int => $this->clock
		);
		$options            = $this->f->options;
		$this->sync         = new BankSync(
			$this->provider,
			$this->transactions,
			new Matcher( $this->f->store, $this->transactions, $this->f->processor, $this->f->logger ),
			$this->f->logger,
			fn(): int => $this->clock,
			static function ( array $result ) use ( $options ): void {
				$options->set( BankSync::LAST_RUN_OPTION, $result );
			}
		);

		$emails    = new EmailSettings( $this->f->options );
		$transport = function ( string $to, string $subject, string $html, array $headers, string $text ): bool {
			unset( $html, $headers );
			$this->sent[] = array(
				'to'      => $to,
				'subject' => $subject,
				'text'    => $text,
			);
			return true;
		};
		( new Notifications( $emails, new Mailer( $emails, $this->f->logger, $transport, 'Example' ), $this->f->store, $this->f->campaigns, $this->f->settings, static fn( string $utc ): string => substr( $utc, 0, 10 ), static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id, 'Example', null, null, $instructions ) )->register();
		add_action(
			'dcz_donation_paid',
			function ( Donation $d ): void {
				$this->paid[] = $d->public_id;
			}
		);
		$this->audit_rows = new MemoryTableWriter();
	}

	/**
	 * E-mails sent so far.
	 *
	 * @return list<array{to: string, subject: string, text: string}>
	 */
	private function mail(): array {
		return $this->sent;
	}

	/**
	 * A transfer donation.
	 *
	 * @param array<string, mixed> $overrides Input.
	 */
	private function donation( array $overrides = array() ): Donation {
		$outcome = $this->f->service->create( $this->f->input( array( 'method' => 'transfer' ) + $overrides ), 'ip', 'cs', DonationFlow::NOW );
		$this->assertSame( 200, $outcome->status );
		$donation = $this->f->store->find_donation( (string) $outcome->body['donation'] );
		$this->assertNotNull( $donation );
		return $donation;
	}

	/**
	 * Symbol of a donation or of its standing order.
	 *
	 * @param Donation $donation Donation.
	 */
	private function symbol( Donation $donation ): string {
		if ( null !== $donation->variable_symbol ) {
			return $donation->variable_symbol;
		}
		return (string) $this->f->store->find_subscription_by_id( (int) $donation->subscription_id )?->variable_symbol;
	}

	/**
	 * Lets the bank return movements and runs one download (31 s after the last).
	 *
	 * @param list<array<string, mixed>> $payments Movements.
	 * @return array<string, mixed>
	 */
	private function download( array $payments ): array {
		$this->clock += FioApiProvider::INTERVAL;
		$this->bank->reply( FioApiProviderTest::statement( $payments ) );
		return $this->sync->run();
	}

	public function test_transfer_with_symbol_and_amount_is_matched_automatically(): void {
		$donation                  = $this->donation();
		$donation->variable_symbol = '1234567'; // A 7-digit symbol, sent by the bank with leading zeros.
		$this->f->store->update_donation( $donation );
		$this->paid = array();
		$this->sent = array();
		$result     = $this->download( array( FioApiProviderTest::payment( 501, 500.0, '0001234567' ) ) );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 1, $result['new'] );
		$this->assertSame( 1, $result['matched'] );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );
		$this->assertSame( array( $donation->public_id ), $this->paid );
		$tx = $this->transactions->find( 1 );
		$this->assertSame( BankTransaction::STATUS_MATCHED, $tx?->status );
		$this->assertSame( $donation->id, $tx->donation_id );
		$this->assertSame( 'jana@example.org', $this->mail()[0]['to'] ?? '', 'The usual thank-you e-mail.' );
	}

	public function test_amount_mismatch_is_shown_and_not_paid(): void {
		$donation   = $this->donation();
		$this->sent = array();
		$result     = $this->download( array( FioApiProviderTest::payment( 502, 50.0, $this->symbol( $donation ) ) ) );

		$this->assertSame( 1, $result['amount_mismatch'] );
		$this->assertSame( DonationStatus::AwaitingTransfer, $this->f->store->find_donation( $donation->public_id )?->status );
		$tx = $this->transactions->find( 1 );
		$this->assertSame( BankTransaction::STATUS_AMOUNT_MISMATCH, $tx?->status );
		$this->assertSame( $donation->id, $tx->donation_id );
		$this->assertSame( 'Different amount', BankPage::status_label( $tx ) );
		$this->assertCount( 1, $this->mail() );
		$this->assertSame( 'office@example.org', $this->mail()[0]['to'] );
		$this->assertStringContainsString( 'Received: 50 Kč', str_replace( "\u{00A0}", ' ', $this->mail()[0]['text'] ) );
		$this->assertSame( array( 'warning' ), array_slice( BankPage::fetch_message( $result ), 0, 1 ) );
	}

	public function test_duplicate_movement_is_never_processed_twice(): void {
		$donation = $this->donation();
		$payment  = FioApiProviderTest::payment( 503, 500.0, $this->symbol( $donation ) );
		$this->download( array( $payment ) );
		$this->paid = array();

		$again = $this->download( array( $payment ) );
		$this->assertSame( 1, $again['duplicates'] );
		$this->assertSame( 0, $again['new'] );
		$this->assertCount( 1, $this->transactions->rows );
		$this->assertSame( array(), $this->paid, 'No second payment, e-mail or total.' );
	}

	public function test_second_payment_with_the_same_symbol_is_left_to_the_administrator(): void {
		$donation = $this->donation();
		$this->download( array( FioApiProviderTest::payment( 504, 500.0, $this->symbol( $donation ) ) ) );
		$this->paid = array();
		$result     = $this->download( array( FioApiProviderTest::payment( 505, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 1, $result['unmatched'] );
		$this->assertSame( Matcher::REASON_ALREADY_PAID, $this->transactions->find( 2 )?->reason );
		$this->assertSame( array(), $this->paid );
	}

	public function test_names_are_never_evidence(): void {
		$this->donation(
			array(
				'first_name' => 'Pavel',
				'last_name'  => 'Novák',
			)
		);
		$result = $this->download( array( FioApiProviderTest::payment( 506, 500.0 ), FioApiProviderTest::payment( 507, 500.0, '9999999999' ) ) );
		$this->assertSame( 2, $result['unmatched'], 'The payer is "Pavel, Novák" with the right amount, but without the symbol.' );
		$this->assertSame( Matcher::REASON_NO_SYMBOL, $this->transactions->find( 1 )?->reason );
		$this->assertSame( Matcher::REASON_UNKNOWN_SYMBOL, $this->transactions->find( 2 )?->reason );
		$first = $this->transactions->find( 1 );
		$this->assertNotNull( $first );
		$this->assertSame( 'Unmatched: no variable symbol', BankPage::status_label( $first ) );
	}

	public function test_late_transfer_pays_an_abandoned_donation(): void {
		$donation = $this->donation();
		$this->assertTrue( $this->f->processor->abandon( $donation->public_id ) );
		$this->download( array( FioApiProviderTest::payment( 508, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );
	}

	public function test_cancelled_donation_is_not_paid(): void {
		$donation         = $this->donation();
		$donation->status = DonationStatus::Cancelled;
		$this->f->store->update_donation( $donation );
		$result = $this->download( array( FioApiProviderTest::payment( 509, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 1, $result['unmatched'] );
		$this->assertSame( Matcher::REASON_CANCELLED, $this->transactions->find( 1 )?->reason );
	}

	public function test_first_standing_order_payment_activates_the_monthly_donation(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$result   = $this->download( array( FioApiProviderTest::payment( 510, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 1, $result['matched'] );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->find_subscription_by_id( (int) $donation->subscription_id )?->status );

		$next = $this->download( array( FioApiProviderTest::payment( 511, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 1, $next['matched'], 'The next standing order payment is a new instalment.' );
		$this->assertSame( 2, $this->f->store->find_subscription_by_id( (int) $donation->subscription_id )?->installments_paid );
	}

	public function test_rate_limit_message_tells_when_to_try_again(): void {
		$this->download( array() );
		$this->clock += 5;
		$result       = $this->sync->run();
		$this->assertFalse( $result['ok'] );
		$this->assertSame( BankProviderError::RATE_LIMITED, $result['reason'] );
		$this->assertSame( FioApiProvider::INTERVAL - 5, $result['retry_after'] );
		[ $type, $text ] = BankPage::fetch_message( $result );
		$this->assertSame( 'warning', $type );
		$this->assertStringContainsString( 'one download per 30 seconds', $text );
		$this->assertStringContainsString( 'in ' . ( FioApiProvider::INTERVAL - 5 ) . ' seconds', $text );
		$this->assertCount( 1, $this->bank->requests, 'The click did not reach Fio.' );
		$this->assertSame( true, $this->f->options->get( BankSync::LAST_RUN_OPTION )['ok'], 'A refused click does not overwrite the last result.' );
	}

	public function test_storage_failure_loses_nothing(): void {
		$donation                 = $this->donation();
		$this->transactions->fail = true;
		$result                   = $this->download( array( FioApiProviderTest::payment( 512, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 'storage', $result['reason'] );
		$this->assertSame( 'error', BankPage::fetch_message( $result )[0] );

		$this->transactions->fail = false;
		$this->clock             += FioApiProvider::INTERVAL;
		$this->bank->queue[]      = new \DonateCZ\Http\HttpResponse( 200, '' );
		$this->sync->run(); // Rewinds the bank's cursor.
		$retry = $this->download( array( FioApiProviderTest::payment( 512, 500.0, $this->symbol( $donation ) ) ) );
		$this->assertSame( 1, $retry['matched'] );
	}

	public function test_token_never_reaches_the_log(): void {
		$this->clock        += FioApiProvider::INTERVAL;
		$this->bank->queue[] = new \DonateCZ\Http\HttpResponse( 500, 'token ' . $this->token );
		$result              = $this->sync->run();
		$this->assertSame( BankProviderError::INVALID_TOKEN, $result['reason'] );
		$this->assertStringNotContainsString( $this->token, (string) wp_json_encode( $this->f->log->rows ) );
		$this->assertStringNotContainsString( $this->token, (string) wp_json_encode( $this->f->options->get( BankSync::LAST_RUN_OPTION ) ) );
	}

	/**
	 * Token monitor at a given day.
	 *
	 * @param string $expires Expiry date.
	 * @param int    $days    Days after DonationFlow::NOW.
	 */
	private function monitor( string $expires, int $days ): BankTokenMonitor {
		$this->f->settings->update( array( 'fio_token_expires' => $expires ) );
		return new BankTokenMonitor( $this->f->settings, $this->f->options, $this->provider, static fn(): int => DonationFlow::NOW + $days * 86400 );
	}

	public function test_token_warnings_14_and_3_days_before_and_after_expiry(): void {
		$expires = gmdate( 'Y-m-d', DonationFlow::NOW + 30 * 86400 );
		$warned  = array();
		add_action(
			'dcz_bank_token_expiring',
			static function ( int $days, string $expires ) use ( &$warned ): void {
				unset( $expires );
				$warned[] = $days;
			},
			10,
			2
		);
		foreach ( array( 10, 16, 17, 20, 27, 28, 30, 31, 32 ) as $day ) {
			$this->monitor( $expires, $day )->run();
		}
		$this->assertCount( 3, $warned, 'Once at 14 days, once at 3 days, once after expiry.' );
		$this->assertLessThanOrEqual( 14, $warned[0] );
		$this->assertLessThanOrEqual( 3, $warned[1] );
		$this->assertLessThan( 0, $warned[2] );
		$this->assertStringContainsString( 'Fio bank token', implode( ' ', array_column( $this->sent, 'subject' ) ) );

		$this->assertNull( $this->monitor( $expires, 10 )->problem() );
		$this->assertSame( BankTokenMonitor::PROBLEM_EXPIRING, $this->monitor( $expires, 20 )->problem() );
		$this->assertSame( BankTokenMonitor::PROBLEM_EXPIRED, $this->monitor( $expires, 40 )->problem() );
		$this->assertSame( BankTokenMonitor::PROBLEM_NO_EXPIRY, $this->monitor( '', 0 )->problem() );

		// A new date starts the warnings again; thresholds passed together send one.
		$warned = array();
		$this->monitor( gmdate( 'Y-m-d', DonationFlow::NOW + 2 * 86400 ), 0 )->run();
		$this->monitor( gmdate( 'Y-m-d', DonationFlow::NOW + 2 * 86400 ), 1 )->run();
		$this->assertCount( 1, $warned );
	}

	public function test_invalid_token_is_a_permanent_notice(): void {
		$this->clock        += FioApiProvider::INTERVAL;
		$this->bank->queue[] = new \DonateCZ\Http\HttpResponse( 500, '' );
		$this->sync->run();
		$monitor = $this->monitor( gmdate( 'Y-m-d', DonationFlow::NOW + 100 * 86400 ), 0 );
		$this->assertSame( BankTokenMonitor::PROBLEM_INVALID, $monitor->problem() );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		ob_start();
		try {
			$this->page( $monitor )->token_notice();
		} finally {
			$html = (string) ob_get_clean();
		}
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Fio refuses the bank token', $html );

		\DczWpState::$user_caps = array();
		ob_start();
		$this->page( $monitor )->token_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Only for users who can change the token.' );
	}

	public function test_expiry_date_validation(): void {
		$now = DonationFlow::NOW;
		$this->assertTrue( BankTokenMonitor::valid_expiry( gmdate( 'Y-m-d', $now + 180 * 86400 ), $now ) );
		$this->assertFalse( BankTokenMonitor::valid_expiry( gmdate( 'Y-m-d', $now + 182 * 86400 ), $now ), 'At most 180 days.' );
		$this->assertFalse( BankTokenMonitor::valid_expiry( gmdate( 'Y-m-d', $now - 2 * 86400 ), $now ) );
		$this->assertFalse( BankTokenMonitor::valid_expiry( '2026-02-30', $now ) );
		$this->assertFalse( BankTokenMonitor::valid_expiry( 'tomorrow', $now ) );
	}

	/**
	 * The screen.
	 *
	 * @param BankTokenMonitor|null $monitor Monitor.
	 */
	private function page( ?BankTokenMonitor $monitor = null ): BankPage {
		$sync = $this->sync;
		return new BankPage(
			$this->f->settings,
			$this->f->options,
			$this->provider,
			static fn(): BankSync => $sync,
			$monitor ?? $this->monitor( '', 0 ),
			$this->transactions,
			new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ),
			static fn(): int => DonationFlow::NOW
		);
	}

	public function test_token_form_validates_and_never_stores_the_token_in_the_audit(): void {
		$page    = $this->page();
		$expires = gmdate( 'Y-m-d', DonationFlow::NOW + 90 * 86400 );
		$new     = substr( str_repeat( bin2hex( random_bytes( 16 ) ), 2 ), 0, 64 );

		$this->assertSame( 'error', $page->save_token( array( 'token' => 'short' ) )[0] );
		$this->assertSame( 'error', $page->save_token( array( 'token' => $new ) )[0], 'The expiry date is required.' );
		$this->assertSame(
			'error',
			$page->save_token(
				array(
					'token'   => $new,
					'expires' => gmdate( 'Y-m-d', DonationFlow::NOW + 200 * 86400 ),
				)
			)[0]
		);
		$this->assertSame( $this->token, $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ), 'Nothing was saved.' );

		$this->assertSame(
			'success',
			$page->save_token(
				array(
					'token'   => $new,
					'expires' => $expires,
				)
			)[0]
		);
		$this->assertSame( $new, $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ) );
		$this->assertSame( $expires, $this->f->settings->get( 'fio_token_expires' ) );
		$this->assertStringNotContainsString( $new, (string) wp_json_encode( $this->f->options->get( 'dcz_settings' ) ), 'Stored encrypted.' );
		$this->assertStringNotContainsString( $new, (string) wp_json_encode( $this->audit_rows->rows ) );
		$this->assertSame( 'bank.token_saved', $this->audit_rows->rows['audit_log'][0]['action'] );

		$this->assertSame( 'success', $page->save_token( array( 'delete' => '1' ) )[0] );
		$this->assertSame( '', $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ) );
		$this->assertFalse( $this->provider->is_configured() );
	}

	public function test_screen_shows_no_token_and_a_disabled_button_while_waiting(): void {
		$this->download( array( FioApiProviderTest::payment( 520, 12.0, '', '2026-12-01+0100' ) ) );
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::MANAGE_SETTINGS  => true,
		);
		$this->clock            = DonationFlow::NOW; // Rendered "now", before the next allowed request.
		ob_start();
		try {
			$this->page()->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		$this->assertStringNotContainsString( $this->token, $html );
		$this->assertStringContainsString( substr( $this->token, -4 ), $html, 'Only the last 4 characters.' );
		$this->assertStringContainsString( 'disabled', $html );
		$this->assertStringContainsString( '…3333/2010', $html, 'The payer account is shortened.' );
		$this->assertStringNotContainsString( '2900233333', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
	}

	/**
	 * Runs a handler and returns the HTTP status it died with (302 = redirect).
	 *
	 * @param \Closure(): void $handler Handler.
	 */
	private static function status_of( \Closure $handler ): int {
		try {
			$handler();
		} catch ( \DczWpDieException $e ) {
			return $e->status;
		} catch ( \DczRedirectException $e ) {
			unset( $e );
			return 302;
		}
		return 200;
	}

	public function test_handlers_need_a_nonce_and_the_capability(): void {
		$page                   = $this->page();
		$new                    = substr( str_repeat( bin2hex( random_bytes( 16 ) ), 2 ), 0, 64 );
		$_POST                  = array(
			'token'   => $new,
			'expires' => gmdate( 'Y-m-d', DonationFlow::NOW + 30 * 86400 ),
		);
		$_REQUEST               = array();
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::MANAGE_SETTINGS  => true,
		);

		// Forged requests (no nonce, or the nonce of the other form).
		$this->assertSame( 403, self::status_of( static fn() => $page->handle_token() ) );
		$this->assertSame( 403, self::status_of( static fn() => $page->handle_fetch() ) );
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . BankPage::FETCH_ACTION;
		$this->assertSame( 403, self::status_of( static fn() => $page->handle_token() ) );
		$this->assertSame( $this->token, $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ) );
		$this->assertSame( array(), $this->bank->requests, 'No download was triggered.' );

		// A valid nonce without the capability.
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . BankPage::TOKEN_ACTION;
		$this->assertSame( 403, self::status_of( static fn() => $page->handle_token() ), 'Changing the token needs the settings capability.' );
		$this->assertSame( $this->token, $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ) );
		\DczWpState::$user_caps = array();
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . BankPage::FETCH_ACTION;
		$this->assertSame( 403, self::status_of( static fn() => $page->handle_fetch() ) );
		$this->assertSame( array(), $this->bank->requests );

		// Both allowed.
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::MANAGE_SETTINGS  => true,
		);
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . BankPage::TOKEN_ACTION;
		$this->assertSame( 302, self::status_of( static fn() => $page->handle_token() ) );
		$this->assertSame( $new, $this->f->settings->get_secret( FioApiProvider::TOKEN_SECRET ) );
		$_POST                = array();
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . BankPage::FETCH_ACTION;
		$this->clock         += FioApiProvider::INTERVAL;
		$this->bank->reply( FioApiProviderTest::statement( array() ) );
		$this->assertSame( 302, self::status_of( static fn() => $page->handle_fetch() ) );
		$this->assertCount( 1, $this->bank->requests );
		$this->assertStringContainsString( $new, implode( ' ', array_column( $this->bank->requests, 'url' ) ), 'The saved token is used.' );
	}
}
