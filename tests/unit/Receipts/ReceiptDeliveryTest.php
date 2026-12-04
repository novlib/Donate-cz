<?php
/**
 * Receipts: e-mail delivery, donor portal, administration and the annual run.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Receipts;

use DonateCZ\Admin\ReceiptsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\ReceiptType;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Portal\DonorPortal;
use DonateCZ\Portal\PortalAuth;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Receipts\LocalTime;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptDelivery;
use DonateCZ\Receipts\ReceiptDownload;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryReceiptStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\MemoryTokenStore;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Tests\Temp_Dir;

final class ReceiptDeliveryTest extends WpTestCase {

	private const PORTAL = 'https://example.org/portal/';

	/** 15. 1. 2027 08:00 UTC (January in Prague). */
	private const JAN_2027 = 1_800_000_000;

	private DonationFlow $f;
	private MemoryReceiptStore $receipts;
	private ReceiptService $service;
	private ReceiptDelivery $delivery;
	private AnnualReceipts $annual;
	private ReceiptsPage $page;
	private PortalAuth $auth;
	private DonorPortal $portal;
	private MemoryTableWriter $audit_rows;
	private string $dir;
	private int $clock;

	/** @var list<array{to: string, subject: string, text: string, attachments: array<string, string>}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		MemoryLock::$held = array();
		$this->clock      = self::JAN_2027;
		$this->f          = new DonationFlow( Mode::Live );
		$this->f->settings->update(
			array(
				'organization_name'    => 'Spolek Žlutý kůň, z. s.',
				'organization_ico'     => '25596641',
				'organization_address' => "Dlouhá 1\n110 00 Praha 1",
				'contact_email'        => 'spravce@example.org',
			)
		);
		$this->f->campaigns->add( 8 );
		$this->receipts   = new MemoryReceiptStore( $this->f->store );
		$this->dir        = Temp_Dir::create();
		$this->audit_rows = new MemoryTableWriter();
		$clock            = fn(): int => $this->clock;
		$audit            = new AuditLog( $this->audit_rows, static fn(): int => 0, static fn(): string => 'ip', $clock );
		$this->service    = new ReceiptService(
			$this->receipts,
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			new ReceiptFiles( $this->dir . '/receipts' ),
			new PdfRenderer( $this->dir . '/cache' ),
			new LocalTime( new \DateTimeZone( 'Europe/Prague' ) ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			$clock,
			static fn(): string => '',
			$audit
		);

		$emails         = new EmailSettings( $this->f->options );
		$transport      = function ( string $to, string $subject, string $html, array $headers, string $text, array $attachments = array() ): bool {
			unset( $html, $headers );
			$this->sent[] = array(
				'to'          => $to,
				'subject'     => $subject,
				'text'        => $text,
				'attachments' => $attachments,
			);
			return true;
		};
		$notifications  = new Notifications(
			$emails,
			new Mailer( $emails, $this->f->logger, $transport, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example'
		);
		$this->delivery = new ReceiptDelivery( $this->service, $this->receipts, $notifications, $this->f->settings, $this->f->logger, static fn(): string => self::PORTAL, $clock );
		$this->annual   = new AnnualReceipts( $this->service, $this->delivery, $this->f->options, $clock, new \DateTimeZone( 'Europe/Prague' ) );
		$this->page     = new ReceiptsPage( $this->service, $this->delivery, $this->annual, $this->receipts, $this->f->store, $clock );

		$this->auth   = new PortalAuth( new MemoryTokenStore(), $this->f->store, $this->f->limiter, str_repeat( 'k', 32 ), $clock );
		$this->portal = new DonorPortal(
			$this->auth,
			$this->f->store,
			new SubscriptionService( $this->f->gateways, $this->f->processor, $this->f->store, $audit, $this->f->logger, static fn( string $name ): MemoryLock => new MemoryLock( $name ), $clock ),
			$this->f->service,
			$notifications,
			$this->f->campaigns,
			static fn(): string => 'iphash',
			static fn(): string => self::PORTAL,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			$clock,
			null,
			$this->service
		);

		$this->service->register();
		$this->delivery->register();
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	/**
	 * A paid donation; fires dcz_donation_paid like the processor.
	 *
	 * @param array<string, mixed> $set Overrides.
	 */
	private function paid( array $set = array() ): Donation {
		$donor                    = $this->f->store->find_or_create_donor(
			array(
				'email'      => (string) ( $set['email'] ?? 'jana@example.org' ),
				'first_name' => 'Jana',
				'last_name'  => 'Nováková',
				'street'     => 'Květná 12',
				'city'       => 'Brno',
				'zip'        => '60200',
				'country'    => 'CZ',
				'status'     => 'active',
			),
			'2027-01-01 00:00:00'
		);
		$d                        = new Donation( Money::of( (int) ( $set['amount'] ?? 100000 ), 'CZK' ) );
		$d->public_id             = 'p-' . bin2hex( random_bytes( 6 ) );
		$d->campaign_id           = 8;
		$d->donor_id              = $donor;
		$d->status                = DonationStatus::Paid;
		$d->type                  = $set['type'] ?? DonationType::OneTime;
		$d->mode                  = Mode::Live;
		$d->tax_receipt_requested = (bool) ( $set['requested'] ?? true );
		$d->created_at            = (string) ( $set['paid_at'] ?? '2027-01-14 10:00:00' );
		$d->paid_at               = $d->created_at;
		$d->id                    = $this->f->store->insert_donation( $d );
		$this->f->store->update_donation( $d );
		do_action( 'dcz_donation_paid', $d );
		return $this->f->store->find_donation_by_id( $d->id ) ?? $d;
	}

	private function enable( bool $auto = true ): void {
		$this->f->settings->update(
			array(
				'receipts_eligible'  => true,
				'receipts_auto_send' => $auto,
			)
		);
	}

	private function receipt( int $id ): Receipt {
		$receipt = $this->receipts->find( $id );
		$this->assertNotNull( $receipt );
		return $receipt;
	}

	/**
	 * @return list<array{to: string, subject: string, text: string, attachments: array<string, string>}>
	 */
	private function sent_to( string $to ): array {
		return array_values( array_filter( $this->sent, static fn( array $m ): bool => $m['to'] === $to ) );
	}

	private function session( string $email = 'jana@example.org' ): string {
		$link = $this->auth->request_link( $email, 'iphash' );
		$this->assertNotNull( $link );
		$session = $this->auth->login( $link['token'] );
		$this->assertNotNull( $session );
		return $session;
	}

	public function test_the_receipt_is_e_mailed_with_the_pdf_right_after_payment(): void {
		$this->enable();
		$donation = $this->paid();
		$receipt  = $this->receipt( (int) $donation->receipt_id );

		$mail = $this->sent_to( 'jana@example.org' );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'DAR-2027-0001', $mail[0]['subject'] );
		$this->assertStringContainsString( self::PORTAL, $mail[0]['text'] );
		$this->assertSame( array( 'potvrzeni-dar-2027-0001.pdf' ), array_keys( $mail[0]['attachments'] ) );
		$this->assertStringStartsWith( '%PDF-', $mail[0]['attachments']['potvrzeni-dar-2027-0001.pdf'] );
		$this->assertSame( '2027-01-15 08:00:00', $receipt->sent_at );
	}

	public function test_manual_sending_keeps_receipts_until_the_administrator_sends_them(): void {
		$this->enable( false );
		$donation = $this->paid();
		$this->assertSame( array(), $this->sent );
		$this->assertSame( 1, $this->receipts->count_unsent() );

		$notice = $this->page->act( array( 'do' => 'unsent' ) );
		$this->assertSame( 'success', $notice[0] );
		$this->assertCount( 1, $this->sent_to( 'jana@example.org' ) );
		$this->assertNotNull( $this->receipt( (int) $donation->receipt_id )->sent_at );
		$this->assertSame( 0, $this->receipts->count_unsent() );
	}

	public function test_a_failed_e_mail_leaves_the_receipt_unsent(): void {
		$this->enable( false );
		$donation                           = $this->paid();
		$this->f->store->donors[1]['email'] = '';
		$receipt                            = $this->receipt( (int) $donation->receipt_id );

		$this->assertFalse( $this->delivery->send( $receipt, true ) );
		$this->assertNull( $this->receipt( $receipt->id )->sent_at );
	}

	public function test_a_full_refund_tells_the_donor_and_the_administrator(): void {
		$this->enable();
		$donation   = $this->paid();
		$this->sent = array();

		$donation->refunded_amount = $donation->charged_amount()->amount;
		$donation->status          = DonationStatus::Refunded;
		$this->f->store->update_donation( $donation );
		do_action( 'dcz_donation_refunded', $donation, $donation->refunded_amount );

		$donor = $this->sent_to( 'jana@example.org' );
		$this->assertCount( 1, $donor );
		$this->assertStringContainsString( 'cancelled', $donor[0]['subject'] );
		$this->assertStringContainsString( 'The donation was refunded.', $donor[0]['text'] );
		$this->assertSame( array(), $donor[0]['attachments'] );
		$this->assertCount( 1, $this->sent_to( 'spravce@example.org' ) );
	}

	public function test_an_unsent_receipt_is_cancelled_without_bothering_the_donor(): void {
		$this->enable( false );
		$donation                  = $this->paid();
		$donation->refunded_amount = $donation->charged_amount()->amount;
		$donation->status          = DonationStatus::Refunded;
		$this->f->store->update_donation( $donation );
		do_action( 'dcz_donation_refunded', $donation, $donation->refunded_amount );

		$this->assertSame( array(), $this->sent_to( 'jana@example.org' ) );
		$this->assertCount( 1, $this->sent_to( 'spravce@example.org' ) );
	}

	public function test_a_partial_refund_sends_the_corrected_receipt_naming_the_old_one(): void {
		$this->enable();
		$donation   = $this->paid();
		$this->sent = array();

		$donation->refunded_amount = 40000;
		$donation->status          = DonationStatus::PartiallyRefunded;
		$this->f->store->update_donation( $donation );
		do_action( 'dcz_donation_refunded', $donation, 40000 );

		$donor = $this->sent_to( 'jana@example.org' );
		$this->assertCount( 1, $donor, 'Only the corrected receipt, which says what it replaces.' );
		$this->assertStringContainsString( 'DAR-2027-0002', $donor[0]['subject'] );
		$this->assertStringContainsString( 'replaces receipt DAR-2027-0001', $donor[0]['text'] );
		$this->assertStringContainsString( '600 Kč', str_replace( "\u{a0}", ' ', $donor[0]['text'] ) );
		$this->assertArrayHasKey( 'potvrzeni-dar-2027-0002.pdf', $donor[0]['attachments'] );
	}

	public function test_the_mailer_accepts_only_real_pdfs_with_safe_names(): void {
		$this->assertSame( 'application/pdf', Mailer::attachment_type( 'potvrzeni-dar-2027-0001.pdf', '%PDF-1.7 x' ) );
		$this->assertNull( Mailer::attachment_type( 'potvrzeni.pdf', '<?php echo 1;' ) );
		$this->assertNull( Mailer::attachment_type( '../x.pdf', '%PDF-1.7' ) );
		$this->assertNull( Mailer::attachment_type( "a.pdf\nBcc: x@y", '%PDF-1.7' ) );
		$this->assertNull( Mailer::attachment_type( 'x.pdf.php', '%PDF-1.7' ) );
		$this->assertNull( Mailer::attachment_type( 'X.PDF', '%PDF-1.7' ) );
	}

	public function test_the_donor_downloads_only_their_own_valid_receipt_with_a_session_and_csrf_token(): void {
		$this->enable();
		$mine   = $this->receipt( (int) $this->paid()->receipt_id );
		$theirs = $this->receipt( (int) $this->paid( array( 'email' => 'petr@example.org' ) )->receipt_id );

		$session = $this->session();
		$post    = static fn( Receipt $r, string $csrf ): array => array(
			'dcz_do'   => 'receipt',
			'receipt'  => $r->public_id,
			'dcz_csrf' => $csrf,
		);

		$own = $this->portal->receipt_for( $post( $mine, $this->auth->csrf( $session, 'receipt|' . $mine->public_id ) ), $session );
		$this->assertNotNull( $own );
		$this->assertSame( $mine->id, $own->id );

		// IDOR: another donor's receipt, even with a token made for it.
		$this->assertNull( $this->portal->receipt_for( $post( $theirs, $this->auth->csrf( $session, 'receipt|' . $theirs->public_id ) ), $session ) );
		// A token for another receipt, no token, no session, a guessed ID.
		$this->assertNull( $this->portal->receipt_for( $post( $mine, $this->auth->csrf( $session, 'receipt|' . $theirs->public_id ) ), $session ) );
		$this->assertNull( $this->portal->receipt_for( $post( $mine, '' ), $session ) );
		$this->assertNull( $this->portal->receipt_for( $post( $mine, $this->auth->csrf( $session, 'receipt|' . $mine->public_id ) ), null ) );
		$this->assertNull( $this->portal->receipt_for( $post( $mine, $this->auth->csrf( $session, 'receipt|' . $mine->public_id ) ), 'forged-session' ) );
		$this->assertNull(
			$this->portal->receipt_for(
				array(
					'receipt'  => (string) $mine->id,
					'dcz_csrf' => $this->auth->csrf( $session, 'receipt|' . $mine->id ),
				),
				$session
			)
		);

		// A cancelled receipt is no longer offered.
		$this->service->void( $mine );
		$this->assertNull( $this->portal->receipt_for( $post( $mine, $this->auth->csrf( $session, 'receipt|' . $mine->public_id ) ), $session ) );
	}

	public function test_the_portal_lists_only_the_donors_valid_receipts_escaped(): void {
		$this->enable();
		$mine = $this->receipt( (int) $this->paid()->receipt_id );
		$this->paid( array( 'email' => 'petr@example.org' ) );

		$html = $this->portal->render( $this->session(), '' );
		$this->assertStringContainsString( 'Donation receipts', $html );
		$this->assertStringContainsString( $mine->number, $html );
		$this->assertStringContainsString( 'value="' . $mine->public_id . '"', $html );
		$this->assertStringNotContainsString( 'DAR-2027-0002', $html );
		$this->assertStringContainsString( 'Send me annual receipts', $html );
	}

	public function test_the_donor_chooses_annual_receipts_with_a_csrf_token(): void {
		$this->enable();
		$this->paid();
		$session = $this->session();

		$denied = $this->portal->process(
			array(
				'dcz_do'   => 'annual',
				'annual'   => '1',
				'dcz_csrf' => 'bad',
			),
			$session
		);
		$this->assertSame( 'denied', $denied['notice'] );
		$this->assertFalse( $this->service->wants_annual( 1 ) );

		$ok = $this->portal->process(
			array(
				'dcz_do'   => 'annual',
				'annual'   => '1',
				'dcz_csrf' => $this->auth->csrf( $session, 'annual' ),
			),
			$session
		);
		$this->assertSame( 'annual_on', $ok['notice'] );
		$this->assertTrue( $this->service->wants_annual( 1 ) );
		$this->assertSame( 'donor.annual_receipt', end( $this->audit_rows->rows['audit_log'] )['action'] );
	}

	public function test_download_headers_keep_the_file_private(): void {
		$headers = ReceiptDownload::headers( "potvrzeni-DAR-2027-0001.pdf\"\r\nX: y", 1234 );
		$this->assertSame( 'application/pdf', $headers['Content-Type'] );
		$this->assertSame( 'attachment; filename="potvrzeni-DAR-2027-0001.pdf-X-y"', $headers['Content-Disposition'] );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		$this->assertStringContainsString( 'noindex', $headers['X-Robots-Tag'] );
		$this->assertSame( 'no-referrer', $headers['Referrer-Policy'] );
	}

	public function test_admin_issues_a_receipt_for_a_donation_without_a_request(): void {
		$this->enable();
		$donation = $this->paid( array( 'requested' => false ) );
		$this->assertNull( $donation->receipt_id );

		$notice = $this->page->act(
			array(
				'do'       => 'issue',
				'donation' => $donation->public_id,
			)
		);
		$this->assertSame( 'success', $notice[0] );
		$this->assertNotNull( $this->f->store->find_donation_by_id( $donation->id )?->receipt_id );

		$again = $this->page->act(
			array(
				'do'       => 'issue',
				'donation' => $donation->public_id,
			)
		);
		$this->assertSame( array( 'error', 'The donation is already on a valid receipt.' ), $again );
		$this->assertSame(
			'error',
			$this->page->act(
				array(
					'do'       => 'issue',
					'donation' => (string) $donation->id,
				)
			)[0],
			'Only the public ID.'
		);
	}

	public function test_admin_cancels_only_after_confirming_and_corrects_with_current_details(): void {
		$this->enable();
		$donation = $this->paid();
		$receipt  = $this->receipt( (int) $donation->receipt_id );

		$this->assertSame(
			'error',
			$this->page->act(
				array(
					'do'      => 'void',
					'receipt' => $receipt->public_id,
				)
			)[0]
		);
		$this->assertTrue( $this->receipt( $receipt->id )->is_valid() );

		$this->f->store->donors[1]['street'] = 'Nová 5';
		$notice                              = $this->page->act(
			array(
				'do'      => 'correct',
				'receipt' => $receipt->public_id,
			)
		);
		$this->assertSame( 'success', $notice[0] );
		$this->assertFalse( $this->receipt( $receipt->id )->is_valid() );
		$corrected = $this->receipt( (int) $this->f->store->find_donation_by_id( $donation->id )?->receipt_id );
		$this->assertSame( $receipt->id, $corrected->replaces_id );
		$this->assertStringContainsString( 'Nová 5', (string) json_encode( $corrected->data, JSON_UNESCAPED_UNICODE ) );

		foreach ( array( '', 'admin', 'refund', '<script>' ) as $reason ) {
			$refused = $this->page->act(
				array(
					'do'      => 'void',
					'receipt' => $corrected->public_id,
					'confirm' => '1',
					'reason'  => $reason,
				)
			);
			$this->assertSame( 'error', $refused[0], 'Reason ' . $reason );
		}
		$this->assertTrue( $this->receipt( $corrected->id )->is_valid() );

		$this->sent = array();
		$voided     = $this->page->act(
			array(
				'do'      => 'void',
				'receipt' => $corrected->public_id,
				'confirm' => '1',
				'reason'  => 'duplicate',
				'note'    => "Dárce <b>poslal</b>\n dvakrát " . str_repeat( 'x', 300 ),
			)
		);
		$this->assertSame( 'success', $voided[0] );
		$this->assertSame( 'duplicate', $this->receipt( $corrected->id )->void_reason );
		$entry = end( $this->audit_rows->rows['audit_log'] );
		$this->assertSame( 'receipt.voided', $entry['action'] );
		$context = json_decode( (string) $entry['context'], true );
		$this->assertSame( 'duplicate', $context['reason'] );
		$this->assertStringStartsWith( 'Dárce poslal dvakrát xxx', $context['note'] );
		$this->assertSame( ReceiptService::NOTE_LENGTH, mb_strlen( $context['note'] ) );
		$this->assertStringNotContainsString( 'poslal', implode( ' ', array_column( $this->sent, 'text' ) ), 'The note stays in the audit log.' );
		$this->assertStringContainsString( 'issued twice by mistake', $this->sent_to( 'jana@example.org' )[0]['text'] );
		$this->assertNull( $this->f->store->find_donation_by_id( $donation->id )?->receipt_id );
		$this->assertSame(
			'error',
			$this->page->act(
				array(
					'do'      => 'send',
					'receipt' => (string) $corrected->id,
				)
			)[0],
			'Only the public ID.'
		);
	}

	public function test_the_annual_run_works_only_in_january_with_automatic_sending_and_continues_from_its_cursor(): void {
		$this->enable();
		for ( $i = 1; $i <= AnnualReceipts::BATCH + 5; $i++ ) {
			$this->paid(
				array(
					'email'   => 'darce' . $i . '@example.org',
					'type'    => DonationType::RecurringRenewal,
					'paid_at' => '2026-06-01 10:00:00',
				)
			);
		}
		$this->assertSame( 0, count( $this->receipts->rows ), 'Monthly donations wait for the annual receipt.' );

		$this->clock = 1_803_000_000; // 19. 2. 2027: not January.
		$this->annual->run();
		$this->assertSame( 0, count( $this->receipts->rows ) );

		$this->clock = 1_799_100_000; // 4. 1. 2027: before the default 10th.
		$this->annual->run();
		$this->assertSame( 0, count( $this->receipts->rows ) );
		$this->assertFalse( $this->annual->due() );

		$this->clock = self::JAN_2027;
		$this->enable( false );
		$this->sent = array();
		$this->assertTrue( $this->annual->needs_attention() );
		$this->annual->run();
		$this->annual->run();
		$this->assertSame( 0, count( $this->receipts->rows ), 'Manual sending: the administrator starts it.' );
		$reminder = $this->sent_to( 'spravce@example.org' );
		$this->assertCount( 1, $reminder, 'One reminder a year.' );
		$this->assertStringContainsString( '2026', $reminder[0]['subject'] );
		$this->assertStringContainsString( 'page=donate-cz-receipts', $reminder[0]['text'] );

		$this->f->settings->update( array( 'receipt_annual_day' => 20 ) );
		$this->assertFalse( $this->annual->due(), 'The 15th is before the set day.' );
		$this->f->settings->update( array( 'receipt_annual_day' => 10 ) );

		$this->enable();
		$first = $this->annual->step( 2026 );
		$this->assertFalse( $first['done'] );
		$this->assertSame( AnnualReceipts::BATCH, $first['issued'] );

		$this->annual->run();
		$state = $this->annual->state( 2026 );
		$this->assertTrue( $state['done'] );
		$this->assertSame( AnnualReceipts::BATCH + 5, $state['issued'] );
		$this->assertCount( AnnualReceipts::BATCH + 5, $this->receipts->rows );
		foreach ( $this->receipts->rows as $row ) {
			$this->assertSame( ReceiptType::Annual->value, $row['type'] );
			$this->assertNotNull( $row['sent_at'] );
		}

		$again = $this->page->act(
			array(
				'do'      => 'annual',
				'year'    => '2026',
				'restart' => '1',
			)
		);
		$this->assertSame( 'success', $again[0] );
		$this->assertCount( AnnualReceipts::BATCH + 5, $this->receipts->rows, 'Nothing is issued twice.' );
		$this->assertSame(
			'error',
			$this->page->act(
				array(
					'do'   => 'annual',
					'year' => '2099',
				)
			)[0]
		);
	}
}
