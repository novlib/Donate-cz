<?php
/**
 * Receipts: issuing, numbering, PDF, storage, refunds and annual receipts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Receipts;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\ReceiptType;
use DonateCZ\Receipts\LocalTime;
use DonateCZ\Receipts\Numbering;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptError;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryReceiptStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Tests\Temp_Dir;

final class ReceiptServiceTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryReceiptStore $receipts;
	private ReceiptService $service;
	private MemoryTableWriter $audit_rows;
	private string $dir;
	private int $clock;

	/** @var list<string> */
	private array $events = array();

	/** 15. 1. 2027 08:00 UTC. */
	private const JAN_2027 = 1_800_000_000;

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
				'receipt_place'        => 'Praha',
				'receipt_signatory'    => 'Jana Nováková, předsedkyně',
			)
		);
		$this->f->campaigns->add( 8, array( 'tax_receipt_purpose' => 'Ochrana přírody' ) );
		$this->f->campaigns->add( 9, array( 'tax_receipt_enabled' => false ) );
		$this->receipts   = new MemoryReceiptStore( $this->f->store );
		$this->dir        = Temp_Dir::create();
		$this->audit_rows = new MemoryTableWriter();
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
			fn(): int => $this->clock,
			static fn(): string => '',
			new AuditLog( $this->audit_rows, static fn(): int => 0, static fn(): string => 'ip', fn(): int => $this->clock )
		);
		$this->service->register();
		foreach ( array( 'dcz_receipt_issued', 'dcz_receipt_voided', 'dcz_receipt_corrected' ) as $hook ) {
			add_action(
				$hook,
				function ( Receipt $receipt ) use ( $hook ): void {
					$this->events[] = $hook . ':' . $receipt->number;
				}
			);
		}
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	/**
	 * Stores a paid donation and fires dcz_donation_paid like the processor.
	 *
	 * @param array<string, mixed> $set Overrides.
	 */
	private function paid( array $set = array(), bool $fire = true ): Donation {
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
		$d->campaign_id           = (int) ( $set['campaign'] ?? 8 );
		$d->donor_id              = $donor;
		$d->status                = DonationStatus::Paid;
		$d->type                  = $set['type'] ?? DonationType::OneTime;
		$d->mode                  = $set['mode'] ?? Mode::Live;
		$d->tax_receipt_requested = (bool) ( $set['requested'] ?? true );
		$d->created_at            = (string) ( $set['paid_at'] ?? '2027-01-14 10:00:00' );
		$d->paid_at               = $d->created_at;
		$d->id                    = $this->f->store->insert_donation( $d );
		$this->f->store->update_donation( $d );
		if ( $fire ) {
			do_action( 'dcz_donation_paid', $d );
		}
		return $this->f->store->find_donation_by_id( $d->id ) ?? $d;
	}

	private function receipt( int $id ): Receipt {
		$receipt = $this->receipts->find( $id );
		$this->assertNotNull( $receipt );
		return $receipt;
	}

	public function test_a_one_time_donation_with_a_request_gets_a_numbered_receipt_with_a_pdf(): void {
		$donation = $this->paid();
		$this->assertSame( 1, $donation->receipt_id );
		$receipt = $this->receipt( 1 );
		$this->assertSame( 'DAR-2027-0001', $receipt->number );
		$this->assertSame( ReceiptType::Single, $receipt->type );
		$this->assertSame( 2027, $receipt->year );
		$this->assertSame( 100000, $receipt->total_amount );
		$this->assertSame( 'Ochrana přírody', $receipt->purpose );
		$this->assertSame( array( $donation->id ), $receipt->donation_ids );
		$this->assertTrue( ReceiptFiles::valid_path( $receipt->pdf_path ) );
		$this->assertSame( array( 'dcz_receipt_issued:DAR-2027-0001' ), $this->events );
		$this->assertStringStartsWith( '%PDF-', $this->service->pdf( $receipt ) );
		$this->assertSame( 'receipt.issued', $this->audit_rows->rows['audit_log'][0]['action'] ?? '' );
	}

	public function test_no_receipt_without_eligibility_request_or_campaign_and_none_for_monthly_payments(): void {
		$this->paid( array( 'requested' => false ) );
		$this->paid( array( 'campaign' => 9 ) );
		$this->paid( array( 'type' => DonationType::RecurringInitial ) );
		$this->paid( array( 'type' => DonationType::RecurringRenewal ) );
		$this->f->settings->update( array( 'receipts_eligible' => false ) );
		$this->paid();
		$this->assertSame( array(), $this->receipts->rows );
	}

	public function test_numbers_have_no_gaps_and_restart_every_year_in_their_own_test_series(): void {
		$this->paid();
		$this->paid();
		$this->paid( array( 'mode' => Mode::Test ) );
		$this->clock = self::JAN_2027 + 365 * 86400; // 2028.
		$this->paid( array( 'paid_at' => '2028-01-10 10:00:00' ) );
		$numbers = array_column( $this->receipts->rows, 'number' );
		$this->assertSame( array( 'DAR-2027-0001', 'DAR-2027-0002', 'TEST-DAR-2027-0001', 'DAR-2028-0001' ), $numbers );

		$this->f->settings->update( array( 'receipt_number_format' => 'PD/{YY}/{NNNNNN}' ) );
		$this->paid( array( 'paid_at' => '2028-01-10 10:00:00' ) );
		$this->assertSame( 'PD/28/000002', $this->receipt( 5 )->number );
	}

	public function test_a_parallel_request_that_took_the_number_does_not_cause_a_duplicate_or_a_gap(): void {
		$this->paid();
		$other = $this->paid( array( 'email' => 'petr@example.org' ), false );
		// Another request stores number 2 between reading the sequence and inserting.
		$this->receipts->before_insert = function (): void {
			$late                    = new Receipt();
			$late->public_id         = 'late';
			$late->number            = 'DAR-2027-0002';
			$late->series_year       = 2027;
			$late->sequence          = 2;
			$late->donor_id          = 99;
			$late->issued_at         = '2027-01-15 08:00:00';
			$this->receipts->rows[2] = array( 'id' => 2 ) + $late->to_row();
		};
		$receipt                       = $this->service->issue_single( $other );
		$this->assertSame( 'DAR-2027-0003', $receipt->number );
		$numbers = array_column( $this->receipts->rows, 'number' );
		$this->assertSame( array( 'DAR-2027-0001', 'DAR-2027-0002', 'DAR-2027-0003' ), $numbers );
		$this->assertSame( count( $numbers ), count( array_unique( $numbers ) ) );
	}

	public function test_the_numbering_lock_is_respected_and_a_failure_never_breaks_the_payment(): void {
		MemoryLock::$held[ ReceiptService::LOCK ] = true;
		$donation                                 = $this->paid();
		$this->assertNull( $donation->receipt_id );
		$this->assertSame( DonationStatus::Paid, $donation->status );
		$this->assertSame( array(), $this->receipts->rows );
		$this->assertStringContainsString( 'Receipt could not be issued', (string) json_encode( $this->f->log->rows ) );

		unset( MemoryLock::$held[ ReceiptService::LOCK ] );
		$this->assertSame( 'DAR-2027-0001', $this->service->issue_single( $donation )->number );
	}

	public function test_a_donation_is_never_on_two_valid_receipts(): void {
		$donation = $this->paid();
		try {
			$this->service->issue_single( $donation );
			$this->fail( 'Second receipt issued.' );
		} catch ( ReceiptError $e ) {
			$this->assertSame( ReceiptError::ALREADY, $e->reason );
		}
		// A stale copy (receipt_id still null) is caught under the lock.
		$stale             = clone $donation;
		$stale->receipt_id = null;
		$this->expectException( ReceiptError::class );
		$this->service->issue_single( $stale );
	}

	public function test_the_pdf_embeds_dejavu_sans_with_czech_characters(): void {
		$this->paid();
		$pdf = $this->service->pdf( $this->receipt( 1 ) );
		$this->assertMatchesRegularExpression( '#/BaseFont /[A-Z]{6}\+DejaVuSans\b#', $pdf, 'The font subset is embedded.' );
		$text = self::pdf_text( $pdf );
		foreach ( array( 'Spolek Žlutý kůň, z. s.', 'Jana Nováková', 'Květná 12', 'Ochrana přírody', 'předsedkyně' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	/**
	 * Text drawn by Dompdf (Identity-H: UTF-16BE strings in TJ operators).
	 */
	private static function pdf_text( string $pdf ): string {
		$text = '';
		preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams );
		foreach ( $streams[1] as $stream ) {
			$content = @gzuncompress( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every stream is compressed.
			if ( false === $content ) {
				continue;
			}
			preg_match_all( '/\[\((.*?)\)\] TJ/s', $content, $parts );
			foreach ( $parts[1] as $raw ) {
				$bytes = (string) preg_replace_callback(
					'/\\\\([nrtbf()\\\\]|[0-7]{1,3})/',
					static fn( array $m ): string => match ( $m[1] ) {
						'n' => "\n",
						'r' => "\r",
						't' => "\t",
						'b' => "\x08",
						'f' => "\f",
						'(', ')', '\\' => $m[1],
						default => chr( (int) octdec( $m[1] ) ),
					},
					$raw
				);
				$text .= mb_convert_encoding( $bytes, 'UTF-8', 'UTF-16BE' ) . ' ';
			}
		}
		return $text;
	}

	public function test_the_receipt_html_escapes_every_value_and_has_the_required_content(): void {
		$this->f->store->donors[1] = array(
			'email'      => 'jana@example.org',
			'first_name' => '<script>alert(1)</script>',
			'last_name'  => 'Nováková',
			'street'     => '<img src=x onerror=alert(1)>',
			'city'       => 'Brno',
			'zip'        => '60200',
			'status'     => 'active',
		);
		$donation                  = $this->paid();
		$receipt                   = $this->receipt( (int) $donation->receipt_id );
		$html                      = PdfRenderer::html( $receipt->data );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		foreach ( array( 'Spolek Žlutý kůň, z. s.', '25596641', 'DAR-2027-0001', 'Monetary donation', 'Ochrana přírody', '14. 1. 2027', '1 000,00', 'Place and date of issue: Praha, 15. 1. 2027', 'Jana Nováková, předsedkyně' ) as $part ) {
			$this->assertStringContainsString( $part, str_replace( ' ', ' ', $html ), $part );
		}
	}

	public function test_the_snapshot_keeps_the_template_logo_page_footer_and_year(): void {
		$this->f->settings->update(
			array(
				'receipt_logo_image'  => '12',
				'receipt_page_footer' => 'www.example.org',
				'receipt_intro'       => 'Dear {donor_name}',
			)
		);
		$donation = $this->paid();
		$receipt  = $this->receipt( (int) $donation->receipt_id );
		$this->assertSame( 12, $receipt->data['logo_image'] );
		$this->assertSame( 'www.example.org', $receipt->data['page_footer'] );
		$this->assertSame( (string) $receipt->year, $receipt->data['year'] );
		$this->assertSame( 'Dear {donor_name}', $receipt->data['intro'], 'Stored raw, filled when drawn.' );
		$this->assertStringContainsString( 'Dear Jana', PdfRenderer::html( $receipt->data ) );
	}

	public function test_signature_images_are_embedded_only_as_small_jpeg_or_png(): void {
		$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat( 'a', 20 );
		$this->assertStringStartsWith( 'data:image/jpeg;base64,', PdfRenderer::image_uri( $jpeg ) );
		$this->assertSame( '', PdfRenderer::image_uri( '<svg onload="alert(1)"/>' ) );
		$this->assertSame( '', PdfRenderer::image_uri( 'GIF89a' ) );
		$this->assertSame( '', PdfRenderer::image_uri( "\xFF\xD8\xFF" . str_repeat( 'a', PdfRenderer::MAX_IMAGE_BYTES ) ) );
	}

	public function test_files_are_private_and_paths_cannot_leave_the_directory(): void {
		$this->paid();
		$base = $this->dir . '/receipts';
		foreach ( array( '.htaccess', 'web.config', 'index.php', '2027/index.php' ) as $file ) {
			$this->assertFileExists( $base . '/' . $file );
		}
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $base . '/.htaccess' ) );
		Temp_Dir::put( $this->dir, 'secret.pdf', '%PDF-1.4 secret' );
		$files = new ReceiptFiles( $base );
		foreach ( array( '../secret.pdf', '2027/../../secret.pdf', $this->dir . '/secret.pdf', '2027/' . str_repeat( 'a', 32 ) . '.php', '2027\\..\\..\\secret.pdf', '2027/' . str_repeat( 'a', 32 ) . ".pdf\0" ) as $path ) {
			$this->assertNull( $files->read( $path ), $path );
		}
		$this->assertFalse( ReceiptFiles::valid_path( '' ) );
	}

	public function test_a_missing_pdf_is_drawn_again_from_the_snapshot(): void {
		$this->paid();
		$receipt = $this->receipt( 1 );
		unlink( $this->dir . '/receipts/' . $receipt->pdf_path );
		$this->f->settings->update( array( 'organization_name' => 'Renamed' ) );
		$old = $receipt->pdf_path;
		$pdf = $this->service->pdf( $receipt );
		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertNotSame( $old, $this->receipt( 1 )->pdf_path );
		$this->assertStringContainsString( 'Spolek Žlutý kůň', self::pdf_text( $pdf ) );
		$this->assertSame( 'Spolek Žlutý kůň, z. s.', $this->receipt( 1 )->data['organization']['name'] ?? '', 'The snapshot keeps the issued content.' );
	}

	public function test_a_full_refund_cancels_and_a_partial_refund_corrects_the_receipt(): void {
		$full                  = $this->paid();
		$full->status          = DonationStatus::Refunded;
		$full->refunded_amount = 100000;
		$this->f->store->update_donation( $full );
		do_action( 'dcz_donation_refunded', $full, 100000 );
		$this->assertNotNull( $this->receipt( 1 )->voided_at );
		$this->assertSame( ReceiptService::REASON_REFUND, $this->receipt( 1 )->void_reason );
		$this->assertNull( $this->f->store->find_donation_by_id( $full->id )?->receipt_id );

		$part                  = $this->paid( array( 'amount' => 250000 ) );
		$part->status          = DonationStatus::PartiallyRefunded;
		$part->refunded_amount = 50000;
		$this->f->store->update_donation( $part );
		do_action( 'dcz_donation_refunded', $part, 50000 );
		$old = $this->receipt( 2 );
		$new = $this->receipt( 3 );
		$this->assertNotNull( $old->voided_at );
		$this->assertSame( 'DAR-2027-0003', $new->number );
		$this->assertSame( $old->id, $new->replaces_id );
		$this->assertSame( 200000, $new->total_amount );
		$this->assertSame( 'DAR-2027-0002', $new->data['replaces_number'] ?? '' );
		$this->assertSame( $new->id, $this->f->store->find_donation_by_id( $part->id )?->receipt_id );
		$this->assertContains( 'dcz_receipt_corrected:DAR-2027-0003', $this->events );
		$this->assertContains( 'dcz_receipt_voided:DAR-2027-0001', $this->events );
		$this->assertCount( 3, $this->receipts->rows, 'Nothing is deleted.' );
	}

	public function test_annual_receipts_take_the_local_year_and_only_open_donations_once(): void {
		$single = $this->paid();
		// Monthly payments of 2026 (Prague time); the last one is 1 January 2027 00:30 local.
		foreach ( array( '2026-03-05 10:00:00', '2026-12-31 22:30:00' ) as $when ) {
			$this->paid(
				array(
					'type'    => DonationType::RecurringRenewal,
					'paid_at' => $when,
					'amount'  => 50000,
				),
				false
			);
		}
		$late = $this->paid(
			array(
				'type'    => DonationType::RecurringRenewal,
				'paid_at' => '2026-12-31 23:30:00',
				'amount'  => 50000,
			),
			false
		);
		$this->paid(
			array(
				'type'     => DonationType::RecurringRenewal,
				'paid_at'  => '2026-06-01 10:00:00',
				'campaign' => 9,
			),
			false
		);

		$result = $this->service->annual_batch( 2026, 0 );
		$this->assertSame( 1, $result['issued'] );
		$this->assertTrue( $result['done'] );
		$annual = $this->receipt( 2 );
		$this->assertSame( ReceiptType::Annual, $annual->type );
		$this->assertSame( 2026, $annual->year );
		$this->assertSame( 2027, $annual->series_year );
		$this->assertSame( 'DAR-2027-0002', $annual->number );
		$this->assertSame( 100000, $annual->total_amount, 'Two payments of 2026; the one at 00:30 local time on 1 January is 2027, the campaign without receipts is left out.' );
		$this->assertStringContainsString( '2026', (string) ( $annual->data['title'] ?? '' ) );

		$this->assertSame( 0, $this->service->annual_batch( 2026, 0 )['issued'], 'Nothing twice.' );
		$this->assertSame( $single->receipt_id, $this->f->store->find_donation_by_id( $single->id )?->receipt_id );
		$this->assertNull( $this->f->store->find_donation_by_id( $late->id )?->receipt_id );
	}

	public function test_annual_receipts_only_for_donors_who_want_them(): void {
		$this->paid(
			array(
				'type'      => DonationType::RecurringRenewal,
				'paid_at'   => '2026-05-01 10:00:00',
				'requested' => false,
			),
			false
		);
		$this->assertSame( 0, $this->service->annual_batch( 2026, 0 )['issued'] );
		$this->f->store->donors[1]['annual_receipt'] = '1';
		$this->assertSame( 1, $this->service->annual_batch( 2026, 0 )['issued'] );
	}

	public function test_incomplete_donor_details_are_refused(): void {
		$donation                            = $this->paid( array(), false );
		$this->f->store->donors[1]['street'] = '';
		try {
			$this->service->issue_single( $donation );
			$this->fail( 'Issued without an address.' );
		} catch ( ReceiptError $e ) {
			$this->assertSame( ReceiptError::INCOMPLETE, $e->reason );
		}
		$this->assertSame( array(), $this->receipts->rows, 'No number is used.' );
	}

	public function test_number_patterns(): void {
		$this->assertTrue( Numbering::valid( Numbering::DEFAULT_PATTERN ) );
		$this->assertTrue( Numbering::valid( 'PD/{YY}/{N}' ) );
		foreach ( array( '', 'DAR-{NNNN}', 'DAR-{YYYY}', '{YYYY}-{NN}-{NN}', 'DAR {YYYY}-{NNNN}', '<b>{YYYY}{NNNN}', str_repeat( 'A', 40 ) . '{YY}{N}' ) as $bad ) {
			$this->assertFalse( Numbering::valid( $bad ), $bad );
		}
		$this->assertSame( 'DAR-2027-0042', Numbering::format( 'invalid', 2027, 42, Mode::Live ) );
		$this->assertSame( 'TEST-X27-12345', Numbering::format( 'X{YY}-{NNN}', 2027, 12345, Mode::Test ) );

		$this->f->settings->update( array( 'receipt_number_format' => 'DAR {NNNN}' ) );
		$this->assertSame( Numbering::DEFAULT_PATTERN, $this->f->settings->get( 'receipt_number_format' ) );
	}

	public function test_local_year_bounds(): void {
		$time = new LocalTime( new \DateTimeZone( 'Europe/Prague' ) );
		$this->assertSame( array( '2025-12-31 23:00:00', '2026-12-31 23:00:00' ), $time->year_bounds( 2026 ) );
		$this->assertSame( 2027, $time->year( '2026-12-31 23:30:00' ) );
		$this->assertSame( '1. 1. 2027', $time->date( '2026-12-31 23:30:00' ) );
	}
}
