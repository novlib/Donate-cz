<?php
/**
 * Statement import, standing orders and resolving movements by hand (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Admin\BankBoard;
use DonateCZ\Admin\DonationsPage;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\Import\StatementImport;
use DonateCZ\Banking\Matcher;
use DonateCZ\Banking\Reconciliation;
use DonateCZ\Banking\StandingOrderMonitor;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Payments\RefundService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryBankTransactionStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class StandingOrderTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryBankTransactionStore $transactions;
	private StatementImport $import;
	private Reconciliation $reconciliation;
	private MemoryTableWriter $audit_rows;
	private AuditLog $audit;
	private int $clock = DonationFlow::NOW;

	/** @var list<array{to: string, subject: string, text: string}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
		$this->f->settings->update(
			array(
				'bank_account'  => '2000145399/2010',
				'contact_email' => 'office@example.org',
			)
		);
		$instructions = new TransferInstructions( $this->f->settings, $this->f->campaigns );
		$this->f->gateways->register( new TransferGateway( $instructions, new VariableSymbols( $this->f->store ) ) );
		$this->transactions   = new MemoryBankTransactionStore();
		$matcher              = new Matcher( $this->f->store, $this->transactions, $this->f->processor, $this->f->logger );
		$this->import         = new StatementImport( $this->transactions, $matcher, $this->f->logger, fn(): int => $this->clock );
		$this->audit_rows     = new MemoryTableWriter();
		$this->audit          = new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => 'ip', fn(): int => $this->clock );
		$this->reconciliation = new Reconciliation( $this->f->store, $this->transactions, $matcher, $this->f->campaigns, $this->audit, fn(): int => $this->clock );

		$emails    = new EmailSettings( $this->f->options );
		$transport = function ( string $to, string $subject, string $html, array $headers, string $text ): bool {
			unset( $html, $headers );
			$this->sent[] = array(
				'to'      => $to,
				'subject' => $subject,
				'text'    => str_replace( "\u{00A0}", ' ', $text ),
			);
			return true;
		};
		( new Notifications( $emails, new Mailer( $emails, $this->f->logger, $transport, 'Example' ), $this->f->store, $this->f->campaigns, $this->f->settings, static fn( string $utc ): string => substr( $utc, 0, 10 ), static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id, 'Example', static fn( Subscription $s ): string => 'https://example.org/manage/' . $s->public_id, null, $instructions ) )->register();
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
	 * The standing order of a monthly donation.
	 *
	 * @param Donation $donation Initial donation.
	 */
	private function subscription( Donation $donation ): Subscription {
		$subscription = $this->f->store->find_subscription_by_id( (int) $donation->subscription_id );
		$this->assertNotNull( $subscription );
		return $subscription;
	}

	/**
	 * Imports a GPC statement with incoming payments.
	 *
	 * @param list<array{0: string, 1: int, 2?: string}> $payments Variable symbol, amount in haléře, date DDMMRR.
	 * @return array<string, mixed>
	 */
	private function statement( array $payments ): array {
		$items = array();
		foreach ( $payments as $index => $payment ) {
			$items[] = StatementImportTest::gpc_item(
				array(
					'vs'       => $payment[0],
					'amount'   => $payment[1],
					'date'     => $payment[2] ?? '241226',
					'document' => (string) ( $index + 1 ),
				)
			);
		}
		return $this->import->import( 'gpc', StatementImportTest::gpc( $items ), null, '' );
	}

	public function test_imported_statement_is_matched_once(): void {
		$donation = $this->donation();
		$file     = array( array( (string) $donation->variable_symbol, 50000 ) );
		$result   = $this->statement( $file );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( 1, $result['matched'] );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );

		$this->sent = array();
		$again      = $this->statement( $file );
		$this->assertSame( 1, $again['duplicates'] );
		$this->assertSame( 0, $again['new'] );
		$this->assertSame( array(), $this->mail(), 'No second thank-you e-mail.' );
	}

	public function test_every_standing_order_payment_is_an_instalment(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$symbol   = (string) $this->subscription( $donation )->variable_symbol;
		$this->statement( array( array( $symbol, 50000, '241226' ) ) );
		$first = $this->subscription( $donation );
		$this->assertSame( SubscriptionStatus::Active, $first->status );

		$this->statement( array( array( $symbol, 50000, '241226' ), array( $symbol, 50000, '240127' ) ) );
		$after = $this->subscription( $donation );
		$this->assertSame( 2, $after->installments_paid, 'The repeated December line is a duplicate, January is new.' );
		$renewals = array_filter( $this->f->store->subscription_donations( $after->id ), static fn( Donation $d ): bool => DonationType::RecurringRenewal === $d->type );
		$this->assertCount( 1, $renewals );
		$this->assertSame( DonationStatus::Paid, array_values( $renewals )[0]->status );
		$this->assertSame( TransferGateway::ID, array_values( $renewals )[0]->gateway );
		$this->assertGreaterThan( (string) $first->next_payment_at, (string) $after->next_payment_at );
	}

	public function test_missed_payments_past_due_then_cancelled_then_late_payment_reported(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$symbol   = (string) $this->subscription( $donation )->variable_symbol;
		$this->statement( array( array( $symbol, 50000 ) ) );
		$due     = (string) $this->subscription( $donation )->next_payment_at;
		$monitor = new StandingOrderMonitor( $this->f->store, $this->f->processor->subscriptions(), fn(): int => $this->clock );

		// Six days after the due date nothing happens yet.
		$this->clock = (int) strtotime( $due . ' UTC' ) + 6 * 86400;
		$this->assertSame( 0, $monitor->run() );

		$this->sent  = array();
		$this->clock = (int) strtotime( $due . ' UTC' ) + 8 * 86400;
		$this->assertSame( 1, $monitor->run() );
		$this->assertSame( 0, $monitor->run(), 'Once per missed payment.' );
		$late = $this->subscription( $donation );
		$this->assertSame( SubscriptionStatus::PastDue, $late->status );
		$mail = $this->mail();
		$this->assertCount( 2, $mail, 'The donor and the administrator.' );
		$this->assertSame( 'jana@example.org', $mail[0]['to'] );
		$this->assertStringContainsString( 'check your standing order', $mail[0]['text'] );
		$this->assertStringContainsString( 'Variable symbol: ' . $symbol, $mail[0]['text'] );
		$this->assertStringContainsString( '2000145399/2010', $mail[0]['text'] );
		$this->assertSame( 'office@example.org', $mail[1]['to'] );

		$this->sent  = array();
		$this->clock = (int) strtotime( (string) $late->next_payment_at . ' UTC' ) + 8 * 86400;
		$this->assertSame( 1, $monitor->run() );
		$cancelled = $this->subscription( $donation );
		$this->assertSame( SubscriptionStatus::Cancelled, $cancelled->status );
		$this->assertSame( StandingOrderMonitor::REASON, $cancelled->cancel_reason );
		$mail = $this->mail();
		$this->assertSame( 'jana@example.org', $mail[0]['to'] );
		$this->assertStringContainsString( 'please cancel it in your internet banking', $mail[0]['text'] );
		$this->assertStringContainsString( 'last two payments', $mail[0]['text'] );
		$this->assertStringContainsString( 'https://example.org/manage/' . $cancelled->public_id, $mail[0]['text'], 'Renew link.' );

		// The donor did not cancel the order in the bank: the money is recorded and reported.
		$this->sent = array();
		$result     = $this->statement( array( array( $symbol, 50000, '240327' ) ) );
		$this->assertSame( 1, $result['matched'] );
		$this->assertSame( Matcher::REASON_ENDED, $this->transactions->find( 2 )?->reason );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->subscription( $donation )->status, 'It stays cancelled.' );
		$admin = array_values( array_filter( $this->mail(), static fn( array $m ): bool => 'office@example.org' === $m['to'] ) );
		$this->assertNotEmpty( $admin );
		$this->assertStringContainsString( 'ended standing order', $admin[0]['subject'] );
	}

	public function test_a_late_payment_makes_a_past_due_standing_order_active(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$symbol   = (string) $this->subscription( $donation )->variable_symbol;
		$this->statement( array( array( $symbol, 50000 ) ) );
		$this->clock = (int) strtotime( (string) $this->subscription( $donation )->next_payment_at . ' UTC' ) + 8 * 86400;
		( new StandingOrderMonitor( $this->f->store, $this->f->processor->subscriptions(), fn(): int => $this->clock ) )->run();
		$this->assertSame( SubscriptionStatus::PastDue, $this->subscription( $donation )->status );

		$this->statement( array( array( $symbol, 50000, '050227' ) ) );
		$active = $this->subscription( $donation );
		$this->assertSame( SubscriptionStatus::Active, $active->status );
		$this->assertSame( 0, $active->failed_attempts );
	}

	public function test_standing_order_with_another_amount_waits_for_the_administrator(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$symbol   = (string) $this->subscription( $donation )->variable_symbol;
		$this->statement( array( array( $symbol, 50000 ) ) );
		$this->sent = array();
		$result     = $this->statement( array( array( $symbol, 70000, '240127' ) ) );
		$this->assertSame( 1, $result['amount_mismatch'] );
		$this->assertSame( 1, $this->subscription( $donation )->installments_paid, 'Nothing recorded yet.' );
		$this->assertStringContainsString( 'Received: 700 Kč', $this->mail()[0]['text'] ?? '' );

		$this->assertSame( Reconciliation::OK, $this->reconciliation->accept( 2 ) );
		$this->assertSame( 2, $this->subscription( $donation )->installments_paid );
		$this->assertSame( 50000, $this->subscription( $donation )->amount->amount, 'The monthly amount itself is unchanged.' );
		$this->assertSame( Reconciliation::NOT_OPEN, $this->reconciliation->accept( 2 ), 'Accepted once.' );
		$this->assertSame( 'bank.amount_accepted', $this->audit_rows->rows['audit_log'][0]['action'] );
	}

	public function test_an_approved_amount_counts_only_for_bank_standing_orders(): void {
		$donation = $this->donation( array( 'frequency' => 'monthly' ) );
		$symbol   = (string) $this->subscription( $donation )->variable_symbol;
		$this->statement( array( array( $symbol, 50000 ) ) );
		$this->statement( array( array( '', 1, '240127' ) ) );
		$tx = $this->transactions->find( 2 );
		$this->assertNotNull( $tx );
		$matcher = new Matcher( $this->f->store, $this->transactions, $this->f->processor, $this->f->logger );

		// The same subscription as if a gateway collected it: the flag is ignored.
		$subscription                  = $this->subscription( $donation );
		$subscription->mode_of_renewal = \DonateCZ\Domain\RenewalMode::GatewayNative;
		$this->f->store->update_subscription( $subscription );
		$this->assertNull( $matcher->renew( $subscription, $tx, true ), 'A 1-haléř payment is refused.' );
		$this->assertSame( 1, $this->subscription( $donation )->installments_paid );

		$subscription->mode_of_renewal = \DonateCZ\Domain\RenewalMode::BankStandingOrder;
		$this->f->store->update_subscription( $subscription );
		$this->assertNotNull( $matcher->renew( $subscription, $tx, true ), 'The refused attempt does not block the movement.' );
		$this->assertSame( 2, $this->subscription( $donation )->installments_paid );
		$this->assertNull( $matcher->renew( $subscription, $tx, true ), 'A movement pays once.' );
		$this->assertSame( 2, $this->subscription( $donation )->installments_paid );
	}

	public function test_assigning_and_accepting_one_time_transfers(): void {
		$donation = $this->donation();
		$other    = $this->donation();
		$this->statement( array( array( '', 50000 ), array( '999', 45000 ) ) );

		$this->assertSame( Reconciliation::NOT_FOUND, $this->reconciliation->assign( 1, '123456', false ) );
		$this->assertSame( Reconciliation::NOT_FOUND, $this->reconciliation->assign( 1, '<script>', false ) );
		$this->assertSame( Reconciliation::OK, $this->reconciliation->assign( 1, (string) $donation->id, false ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );
		$this->assertSame( Reconciliation::NOT_OPEN, $this->reconciliation->assign( 1, (string) $other->id, false ), 'A movement pays one donation.' );
		$this->assertSame( Reconciliation::NOT_ALLOWED, $this->reconciliation->assign( 2, $donation->public_id, true ), 'Already paid.' );

		$this->assertSame( Reconciliation::AMOUNT, $this->reconciliation->assign( 2, $other->public_id, false ) );
		$this->assertSame( Reconciliation::OK, $this->reconciliation->assign( 2, $other->public_id, true ) );
		$paid = $this->f->store->find_donation( $other->public_id );
		$this->assertSame( DonationStatus::Paid, $paid?->status );
		$this->assertSame( 45000, $paid->charged_amount()->amount );
		$this->assertSame( BankTransaction::STATUS_MATCHED, $this->transactions->find( 2 )?->status );
		$this->assertSame( array( 'bank.assigned', 'bank.assigned' ), array_column( $this->audit_rows->rows['audit_log'], 'action' ) );
	}

	public function test_a_card_donation_cannot_be_paid_by_a_bank_movement(): void {
		$card = $this->f->stripe_donation();
		$this->statement( array( array( '', 50000 ) ) );
		$this->assertSame( Reconciliation::NOT_ALLOWED, $this->reconciliation->assign( 1, (string) $card->id, true ) );
		$this->assertNotSame( DonationStatus::Paid, $this->f->store->find_donation( $card->public_id )?->status );
	}

	public function test_ignore_and_create_a_donation_with_the_donor_added_later(): void {
		$this->statement( array( array( '', 30000 ), array( '', 20000 ), array( '', 10000 ) ) );
		$this->assertSame( Reconciliation::OK, $this->reconciliation->ignore( 1 ) );
		$this->assertSame( Reconciliation::NOT_OPEN, $this->reconciliation->ignore( 1 ) );

		$this->assertSame( Reconciliation::INVALID, $this->reconciliation->create( 2, 99, array() ), 'Unknown campaign.' );
		$this->assertSame( Reconciliation::INVALID, $this->reconciliation->create( 2, 7, array( 'email' => 'not-an-email' ) ) );

		$this->sent = array();
		$this->assertSame(
			Reconciliation::OK,
			$this->reconciliation->create(
				2,
				7,
				array(
					'email'      => 'petr@example.org',
					'first_name' => 'Petr',
					'last_name'  => 'Malý',
				)
			)
		);
		$created = $this->f->store->find_donation_by_id( (int) $this->transactions->find( 2 )?->donation_id );
		$this->assertSame( DonationStatus::Paid, $created?->status );
		$this->assertSame( 20000, $created->amount->amount );
		$this->assertSame( 7, $created->campaign_id );
		$this->assertNotNull( $created->donor_id );
		$this->assertSame( 'petr@example.org', $this->mail()[0]['to'] ?? '', 'The usual thank-you e-mail.' );

		$this->sent = array();
		$this->assertSame( Reconciliation::OK, $this->reconciliation->create( 3, 7, array() ) );
		$anonymous = $this->f->store->find_donation_by_id( (int) $this->transactions->find( 3 )?->donation_id );
		$this->assertNotNull( $anonymous );
		$this->assertNull( $anonymous->donor_id );
		$this->assertSame( array( 'office@example.org' ), array_column( $this->mail(), 'to' ), 'Only the usual notice to the administrator.' );

		$page = $this->donations_page();
		$this->assertFalse( $page->add_donor( $anonymous, array( 'email' => 'x' ) ) );
		$this->assertTrue(
			$page->add_donor(
				$anonymous,
				array(
					'email'      => 'eva@example.org',
					'first_name' => 'Eva',
					'city'       => 'Brno',
				)
			)
		);
		$donor = $this->f->store->find_donor( (int) $this->f->store->find_donation_by_id( $anonymous->id )?->donor_id );
		$this->assertSame( 'eva@example.org', $donor['email'] ?? '' );
		$this->assertSame( 'Brno', $donor['city'] ?? '' );
		$stored = $this->f->store->find_donation_by_id( $anonymous->id );
		$this->assertNotNull( $stored );
		$this->assertFalse( $page->add_donor( $stored, array( 'email' => 'mallory@example.org' ) ), 'A donor is never replaced.' );
		$this->assertSame( array( 'bank.ignored', 'bank.donation_created', 'bank.donation_created', 'donation.donor_added' ), array_column( $this->audit_rows->rows['audit_log'], 'action' ) );
	}

	/**
	 * The donations screen.
	 *
	 * @throws \LogicException When the list is used (not needed here).
	 */
	private function donations_page(): DonationsPage {
		$f = $this->f;
		return new DonationsPage(
			static fn(): DonationList => throw new \LogicException( 'not needed' ),
			$f->store,
			$f->campaigns,
			new RefundService( $f->gateways, $f->processor, $this->audit ),
			null,
			$this->audit,
			fn(): string => gmdate( 'Y-m-d H:i:s', $this->clock )
		);
	}

	/**
	 * The board.
	 *
	 * @throws \DonateCZ\Banking\Import\ImportError Without an upload.
	 */
	private function board(): BankBoard {
		return new BankBoard(
			$this->import,
			$this->reconciliation,
			new TransferInstructions( $this->f->settings, $this->f->campaigns ),
			$this->f->options,
			$this->audit,
			static fn(): array => array( 7 => 'Campaign 7' ),
			static fn( mixed $file ): string => is_array( $file ) && is_string( $file['bytes'] ?? null ) ? $file['bytes'] : throw new \DonateCZ\Banking\Import\ImportError( \DonateCZ\Banking\Import\ImportError::NOT_UPLOADED )
		);
	}

	/**
	 * Runs a handler; the HTTP status it ended with (302 = redirect).
	 *
	 * @param \Closure(): void $handler Handler.
	 * @phpstan-impure
	 */
	private function status_of( \Closure $handler ): int {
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

	public function test_board_handlers_need_a_nonce_per_movement_and_the_capability(): void {
		$donation = $this->donation();
		$this->statement( array( array( '', 50000 ), array( '', 100 ) ) );
		$board                  = $this->board();
		$_POST                  = array(
			'transaction' => '1',
			'operation'   => 'assign',
			'target'      => (string) $donation->id,
		);
		$_REQUEST               = array();
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$this->assertSame( 403, $this->status_of( static fn() => $board->handle_resolve() ), 'No nonce.' );
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . BankBoard::RESOLVE_ACTION . '_2';
		$this->assertSame( 403, $this->status_of( static fn() => $board->handle_resolve() ), 'The nonce of another movement.' );
		\DczWpState::$user_caps = array();
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . BankBoard::RESOLVE_ACTION . '_1';
		$this->assertSame( 403, $this->status_of( static fn() => $board->handle_resolve() ), 'No capability.' );
		$this->assertSame( DonationStatus::AwaitingTransfer, $this->f->store->find_donation( $donation->public_id )?->status );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$this->assertSame( 302, $this->status_of( static fn() => $board->handle_resolve() ) );
		$this->assertSame( DonationStatus::Paid, $this->f->store->find_donation( $donation->public_id )?->status );

		// Import.
		$_POST    = array( 'format' => 'gpc' );
		$_FILES   = array(
			'statement' => array(
				'bytes' => StatementImportTest::gpc(
					array(
						StatementImportTest::gpc_item(
							array(
								'vs'       => '5',
								'document' => '9',
								'amount'   => 777,
							)
						),
					)
				),
			),
		);
		$_REQUEST = array();
		$this->assertSame( 403, $this->status_of( static fn() => $board->handle_import() ) );
		$this->assertCount( 2, $this->transactions->rows );
		\DczWpState::$user_caps = array();
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . BankBoard::IMPORT_ACTION;
		$this->assertSame( 403, $this->status_of( static fn() => $board->handle_import() ) );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$this->assertSame( 302, $this->status_of( static fn() => $board->handle_import() ) );
		$this->assertCount( 3, $this->transactions->rows );
		$_FILES = array();
	}

	public function test_donor_form_needs_a_nonce_and_the_capability(): void {
		$this->statement( array( array( '', 10000 ) ) );
		$this->reconciliation->create( 1, 7, array() );
		$id       = (int) $this->transactions->find( 1 )?->donation_id;
		$donation = $this->f->store->find_donation_by_id( $id );
		$this->assertNotNull( $donation );
		$page                   = $this->donations_page();
		$_POST                  = array(
			'donation' => (string) $id,
			'donor'    => array( 'email' => 'eva@example.org' ),
		);
		$_REQUEST               = array();
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$this->assertSame( 403, $this->status_of( fn() => $page->handle_add_donor() ) );
		\DczWpState::$user_caps = array();
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . DonationsPage::DONOR_ACTION . '_' . $donation->public_id;
		$this->assertSame( 403, $this->status_of( fn() => $page->handle_add_donor() ) );
		$this->assertNull( $this->f->store->find_donation_by_id( $id )?->donor_id );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$this->assertSame( 302, $this->status_of( fn() => $page->handle_add_donor() ) );
		$this->assertNotNull( $this->f->store->find_donation_by_id( $id )?->donor_id );
	}

	public function test_board_output_is_escaped(): void {
		$this->import->import(
			'csv',
			"1.12.2026;100;;<script>alert(1)</script>;;;\"><img src=x onerror=alert(1)>\n",
			array(
				'delimiter'   => ';',
				'encoding'    => 'utf-8',
				'header_rows' => 0,
				'columns'     => array(
					'date'                 => 1,
					'amount'               => 2,
					'currency'             => 0,
					'variable_symbol'      => 0,
					'constant_symbol'      => 0,
					'specific_symbol'      => 0,
					'message'              => 4,
					'counterparty_name'    => 7,
					'counterparty_account' => 0,
					'counterparty_bank'    => 0,
					'id'                   => 0,
				),
			),
			'a'
		);
		$tx = $this->transactions->find( 1 );
		$this->assertNotNull( $tx );
		ob_start();
		try {
			$this->board()->render_actions( $tx );
			$this->board()->render_import();
		} finally {
			$html = (string) ob_get_clean();
		}
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( 'value="&gt;&lt;img src=x onerror=alert(1)&gt;"', $html, 'The payer name prefilled, escaped.' );
		$this->assertStringContainsString( 'valid-nonce:' . BankBoard::RESOLVE_ACTION . '_1', $html );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html );
	}

	public function test_payer_details_are_erased_after_the_retention_period(): void {
		$this->statement( array( array( '', 10000 ) ) );
		$this->transactions->rows[1]['message'] = 'Ahoj';
		$this->assertSame( 0, $this->transactions->forget_counterparties( '2000-01-01 00:00:00' ) );
		$this->assertSame( 1, $this->transactions->forget_counterparties( '2999-01-01 00:00:00' ) );
		$tx = $this->transactions->find( 1 );
		$this->assertSame( '', $tx?->counterparty_name );
		$this->assertSame( '', $tx->counterparty_account );
		$this->assertSame( '', $tx->message );
		$this->assertSame( 10000, $tx->amount, 'The accounting data stay.' );
	}
}
