<?php
/**
 * Donors: editing, merging, anonymization, retention, privacy tools,
 * administration and CSV export.
 *
 * Threats 23.1: "CSRF in the administration", "Privilege escalation",
 * "IDOR", "CSV injection" and "Personal data kept longer than needed".
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Donors;

use DonateCZ\Admin\CsvExport;
use DonateCZ\Admin\CsvWriter;
use DonateCZ\Admin\DonorsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\ReceiptType;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Donors\DonorService;
use DonateCZ\Donors\DonorSummaries;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Repositories\DonorList;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryDonorStore;
use DonateCZ\Tests\Support\MemoryReceiptStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Tests\Temp_Dir;

final class DonorsTest extends WpTestCase {

	/** 15. 1. 2027 08:00 UTC. */
	private const NOW = 1_800_000_000;

	private DonationFlow $f;
	private MemoryReceiptStore $receipts;
	private MemoryDonorStore $donors;
	private ReceiptFiles $files;
	private DonorService $service;
	private DonorPrivacy $privacy;
	private DonorsPage $page;
	private MemoryTableWriter $audit_rows;
	private AuditLog $audit;
	private string $dir;
	private int $clock;

	protected function setUp(): void {
		parent::setUp();
		$this->clock      = self::NOW;
		$this->f          = new DonationFlow( Mode::Live );
		$this->receipts   = new MemoryReceiptStore( $this->f->store );
		$this->donors     = new MemoryDonorStore( $this->f->store, $this->receipts );
		$this->dir        = Temp_Dir::create();
		$this->files      = new ReceiptFiles( $this->dir . '/receipts' );
		$this->audit_rows = new MemoryTableWriter();
		$clock            = fn(): int => $this->clock;
		$this->audit      = new AuditLog( $this->audit_rows, static fn(): int => 7, static fn(): string => 'ip', $clock );
		$this->service    = new DonorService( $this->donors, $this->audit, $clock );
		$this->privacy    = new DonorPrivacy( $this->donors, $this->f->store, $this->receipts, $this->files, $this->f->settings, $this->audit, $clock, static fn(): array => array( 'Stripe', 'GoPay' ) );
		$this->page       = new DonorsPage(
			new \DonateCZ\Admin\AdminShell( Mode::Test, sys_get_temp_dir() . '/' ),
			$this->donors,
			$this->service,
			$this->privacy,
			$this->f->store,
			$this->receipts,
			static fn( int $id ): string => 'Campaign ' . $id
		);
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	/**
	 * A donor.
	 *
	 * @param array<string, string> $set Overrides.
	 */
	private function donor( array $set = array() ): int {
		return $this->f->store->find_or_create_donor(
			$set + array(
				'email'      => 'jana@example.org',
				'first_name' => 'Jana',
				'last_name'  => 'Nováková',
				'phone'      => '+420 777 123 456',
				'street'     => 'Květná 12',
				'city'       => 'Brno',
				'zip'        => '60200',
				'country'    => 'CZ',
				'status'     => 'active',
				'created_at' => '2020-01-01 00:00:00',
			),
			'2020-01-01 00:00:00'
		);
	}

	/**
	 * A paid donation.
	 *
	 * @param int    $donor   Donor ID.
	 * @param string $paid_at UTC.
	 * @param int    $amount  Haléře.
	 */
	private function donation( int $donor, string $paid_at = '2026-05-01 10:00:00', int $amount = 50000 ): int {
		$d                  = new Donation( Money::of( $amount, 'CZK' ) );
		$d->public_id       = 'p-' . bin2hex( random_bytes( 6 ) );
		$d->campaign_id     = 8;
		$d->donor_id        = $donor;
		$d->status          = DonationStatus::Paid;
		$d->mode            = Mode::Live;
		$d->message         = 'Pro Alíka';
		$d->dedication_name = 'Babička';
		$d->form_fields     = array(
			array(
				'key'   => 'member',
				'label' => 'Member number',
				'value' => 'M-4521',
			),
		);
		$d->ip_hash         = 'hash';
		$d->created_at      = $paid_at;
		$d->paid_at         = $paid_at;
		$d->id              = $this->f->store->insert_donation( $d );
		$this->f->store->update_donation( $d );
		return $d->id;
	}

	/**
	 * A receipt with a stored PDF.
	 *
	 * @param int    $donor  Donor ID.
	 * @param string $issued UTC.
	 * @param bool   $voided Whether cancelled.
	 */
	private function receipt( int $donor, string $issued, bool $voided = false ): Receipt {
		static $sequence = 0;
		++$sequence;
		$r               = new Receipt();
		$r->public_id    = 'r-' . bin2hex( random_bytes( 6 ) );
		$r->number       = 'DAR-' . $sequence;
		$r->type         = ReceiptType::Single;
		$r->year         = (int) substr( $issued, 0, 4 );
		$r->series_year  = $r->year;
		$r->sequence     = $sequence;
		$r->donor_id     = $donor;
		$r->total_amount = 50000;
		$r->issued_at    = $issued;
		$r->voided_at    = $voided ? $issued : null;
		$r->pdf_path     = $this->files->store( '%PDF-1.4 fake', $r->year );
		$r->data         = array(
			'donor' => array(
				'name'    => 'Jana Nováková',
				'address' => 'Květná 12, 602 00 Brno',
			),
		);
		$r->id           = $this->receipts->insert( $r );
		return $r;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function audit( string $action ): array {
		$rows = array_values( array_filter( $this->audit_rows->rows['audit_log'] ?? array(), static fn( array $r ): bool => $action === $r['action'] ) );
		return $rows;
	}

	public function test_update_validates_and_audits_field_names_only(): void {
		$id     = $this->donor();
		$errors = $this->service->update(
			$id,
			array(
				'email'      => 'not-an-email',
				'ico'        => '12345678',
				'zip'        => '6020',
				'birth_date' => '2999-01-01',
			)
		);
		$this->assertSame( array( 'email', 'ico', 'zip', 'birth_date' ), array_keys( $errors ) );

		$errors = $this->service->update(
			$id,
			array(
				'email'      => ' Jana.Nova@Example.org ',
				'first_name' => 'Jana',
				'last_name'  => 'Nová',
				'zip'        => '602 00',
				'tags'       => 'VIP, newsletter, vip, ,' . str_repeat( 'x', 60 ),
			)
		);
		$this->assertSame( array(), $errors );
		$donor = $this->donors->find( $id );
		$this->assertNotNull( $donor );
		$this->assertSame( 'jana.nova@example.org', $donor['email'] );
		$this->assertSame( '60200', $donor['zip'] );
		$this->assertSame( ',VIP,newsletter,' . str_repeat( 'x', DonorService::TAG_LENGTH ) . ',', $donor['tags'] );

		$audit = $this->audit( 'donor.updated' );
		$this->assertCount( 1, $audit );
		$this->assertStringNotContainsString( 'Nová', (string) $audit[0]['context'] );
		$this->assertStringNotContainsString( 'example.org', (string) $audit[0]['context'] );
		$this->assertStringContainsString( 'last_name', (string) $audit[0]['context'] );
	}

	public function test_tags_are_limited(): void {
		$tags = DonorService::parse_tags( implode( ',', array_map( static fn( int $i ): string => 't' . $i, range( 1, 30 ) ) ) );
		$this->assertCount( DonorService::MAX_TAGS, $tags );
		$this->assertSame( array( 'a', 'b' ), DonorService::column_to_tags( DonorService::tags_to_column( array( 'a', 'b' ) ) ) );
	}

	public function test_notes_are_plain_text(): void {
		$id = $this->donor();
		$this->assertFalse( $this->service->add_note( $id, 3, '   ' ) );
		$this->assertTrue( $this->service->add_note( $id, 3, "Volat <b>v pondělí</b>\nDíky" ) );
		$notes = $this->donors->notes( $id );
		$this->assertSame( "Volat v pondělí\nDíky", $notes[0]['text'] );
	}

	public function test_merge_moves_records_fills_gaps_and_joins_tags(): void {
		$keep     = $this->donor(
			array(
				'phone' => '',
				'tags'  => ',VIP,',
			)
		);
		$remove   = $this->donor(
			array(
				'email'   => 'jana.n@example.org',
				'phone'   => '+420 600 000 000',
				'company' => 'Nováková s.r.o.',
				'tags'    => ',VIP,newsletter,',
			)
		);
		$donation = $this->donation( $remove );
		$this->receipt( $remove, '2027-01-10 10:00:00' );
		$this->service->add_note( $remove, 3, 'Poznámka' );

		$this->assertSame( '', $this->service->merge( $keep, $remove ) );
		$this->assertNull( $this->donors->find( $remove ) );
		$this->assertSame( $keep, (int) $this->f->store->donations[ $donation ]['donor_id'] );
		$this->assertCount( 1, $this->receipts->for_donor( $keep ) );
		$this->assertCount( 1, $this->donors->notes( $keep ) );
		$donor = $this->donors->find( $keep );
		$this->assertNotNull( $donor );
		$this->assertSame( 'jana@example.org', $donor['email'] );
		$this->assertSame( '+420 600 000 000', $donor['phone'] );
		$this->assertSame( 'Nováková s.r.o.', $donor['company'] );
		$this->assertSame( ',VIP,newsletter,', $donor['tags'] );
		$this->assertCount( 1, $this->audit( 'donor.merged' ) );
	}

	/**
	 * Stored total of a donor (read again on every call).
	 *
	 * @phpstan-impure
	 * @param int $id Donor ID.
	 */
	private function total( int $id ): string {
		return (string) ( $this->donors->find( $id )['total_donated'] ?? '' );
	}

	public function test_stored_totals_follow_payments_refunds_and_merges(): void {
		$summaries = new DonorSummaries( fn(): MemoryDonorStore => $this->donors );
		$summaries->register();
		$jana  = $this->donor();
		$petr  = $this->donor( array( 'email' => 'petr@example.org' ) );
		$first = $this->donation( $jana, '2026-03-01 10:00:00', 30000 );
		$this->donation( $jana, '2026-05-01 10:00:00', 50000 );
		$this->donation( $petr, '2026-04-01 10:00:00', 20000 );

		// The migration fills every donor once.
		$this->donors->refresh_summary();
		$row = (array) $this->donors->find( $jana );
		$this->assertSame( array( '80000', '2', '2026-03-01 10:00:00', '2026-05-01 10:00:00' ), array( $row['total_donated'], $row['donations_count'], $row['first_donation_at'], $row['last_donation_at'] ) );

		// A partial refund: the hook recomputes only that donor.
		$this->f->store->donations[ $first ]['refunded_amount'] = 10000;
		$this->f->store->donations[ $first ]['status']          = DonationStatus::PartiallyRefunded->value;
		$refunded = $this->f->store->find_donation_by_id( $first );
		$this->assertNotNull( $refunded );
		do_action( 'dcz_donation_refunded', $refunded, 10000 );
		$this->assertSame( '70000', $this->total( $jana ) );

		// Test-mode donations never change the stored totals.
		$test       = clone $refunded;
		$test->mode = Mode::Test;
		$this->f->store->donations[ $first ]['refunded_amount'] = 30000;
		$summaries->donation_changed( $test );
		$this->assertSame( '70000', $this->total( $jana ) );
		$this->f->store->donations[ $first ]['refunded_amount'] = 10000;

		// Merging recomputes the kept donor.
		$this->assertSame( '', $this->service->merge( $petr, $jana ) );
		$row = (array) $this->donors->find( $petr );
		$this->assertSame( array( '90000', '3', '2026-03-01 10:00:00' ), array( $row['total_donated'], $row['donations_count'], $row['first_donation_at'] ) );
	}

	public function test_donor_list_counts_totals_from_the_donations(): void {
		// OPEN-QUESTIONS 179: the same rule as the detail, Dashboard and Reports.
		$this->assertSame( 'total %1$s', DonorList::SORTABLE['total'] );
		$this->assertSame( 'last_paid %1$s', DonorList::SORTABLE['last'] );
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Repositories/DonorList.php' );
		$this->assertStringContainsString( 'self::scope( $filters )->where_sql()', $source );
		$this->assertStringContainsString( 'TotalsScope::net_sql()', $source );
		$this->assertStringNotContainsString( 'total_donated', $source, 'Not the stored summary columns.' );

		// OPEN-QUESTIONS 180: the site mode decides, the request cannot change it.
		$this->assertSame( '0', DonorList::filters( array(), Mode::Live )['test'], 'Live site: live donations only.' );
		$this->assertSame( '1', DonorList::filters( array(), Mode::Test )['test'], 'Test mode: test donations only.' );
		$this->assertSame( '1', DonorList::filters( array( 'test' => '0' ), Mode::Test )['test'] );
		$this->assertSame( '0', DonorList::filters( array( 'test' => '1' ), Mode::Live )['test'] );
		$this->assertFalse( DonorList::scope( array( 'test' => '0' ) )->is_test() );
		$this->assertTrue( DonorList::scope( array( 'test' => '1' ) )->is_test() );
		$this->assertSame( "mode = 'test'", DonorList::scope( array( 'test' => '1' ) )->mode_sql() );
	}

	public function test_merge_refuses_same_or_inactive_donor(): void {
		$a = $this->donor();
		$b = $this->donor( array( 'email' => 'b@example.org' ) );
		$this->assertNotSame( '', $this->service->merge( $a, $a ) );
		$this->privacy->anonymize( $b, 'admin' );
		$this->assertNotSame( '', $this->service->merge( $a, $b ) );
		$this->assertNotNull( $this->donors->find( $b ) );
	}

	public function test_donor_without_receipts_is_anonymized_at_once(): void {
		$id       = $this->donor();
		$donation = $this->donation( $id );
		$this->service->add_note( $id, 3, 'Volat' );
		$this->donors->tokens[1] = $id;

		$this->assertSame( DonorPrivacy::ANONYMIZED, $this->privacy->anonymize( $id, 'admin' ) );
		$donor = $this->donors->find( $id );
		$this->assertNotNull( $donor );
		$this->assertSame( 'anonymized', $donor['status'] );
		$this->assertSame( 'anonymized-' . $donor['public_id'] . '@anonymized.invalid', $donor['email'] );
		foreach ( array( 'first_name', 'last_name', 'phone', 'street', 'city', 'zip', 'tags' ) as $field ) {
			$this->assertSame( '', $donor[ $field ], $field );
		}
		// The donation stays for the statistics, without personal data.
		$row = $this->f->store->donations[ $donation ];
		$this->assertSame( 50000, (int) $row['amount'] );
		$this->assertNull( $row['message'] );
		$this->assertSame( '', $row['dedication_name'] );
		$this->assertNull( $row['form_fields'], 'The form\'s own fields can hold personal data.' );
		$this->assertSame( '', $row['ip_hash'] );
		$this->assertSame( array(), $this->donors->notes( $id ) );
		$this->assertSame( array(), $this->donors->tokens );
		$audit = $this->audit( 'donor.anonymized' );
		$this->assertCount( 1, $audit );
		$this->assertStringNotContainsString( 'Nováková', (string) $audit[0]['context'] );
		// Idempotent.
		$this->assertSame( DonorPrivacy::ANONYMIZED, $this->privacy->anonymize( $id, 'admin' ) );
		$this->assertCount( 1, $this->audit( 'donor.anonymized' ) );
	}

	public function test_donor_with_a_valid_receipt_is_restricted_until_the_archiving_period_ends(): void {
		$id = $this->donor();
		$this->donation( $id );
		$receipt = $this->receipt( $id, '2027-01-10 10:00:00' );
		$path    = $this->files->absolute( $receipt->pdf_path );
		$this->assertNotNull( $path );

		$this->assertSame( DonorPrivacy::RESTRICTED, $this->privacy->anonymize( $id, 'request' ) );
		$donor = $this->donors->find( $id );
		$this->assertNotNull( $donor );
		$this->assertSame( 'restricted', $donor['status'] );
		// OPEN-QUESTIONS 113: 10 years from the end of the (Prague) year of issue.
		$this->assertSame( '2037-12-31 23:00:00', $donor['anonymize_after'] );
		$this->assertSame( '2037-12-31', $this->privacy->archive_end( $donor['anonymize_after'] ) );
		// What the receipt needs stays; the rest is gone.
		$this->assertSame( 'Nováková', $donor['last_name'] );
		$this->assertSame( 'Květná 12', $donor['street'] );
		$this->assertSame( 'jana@example.org', $donor['email'] );
		$this->assertSame( '', $donor['phone'] );
		$this->assertFileExists( $path );
		$this->assertCount( 1, $this->audit( 'donor.restricted' ) );

		// The donor can no longer sign in and a new donation makes a new donor.
		$this->assertNull( $this->f->store->find_donor_by_email( 'jana@example.org' ) );
		$this->assertNotSame( $id, $this->donor() );

		// Not yet due.
		$this->clock = (int) strtotime( '2037-12-31 22:59:59 UTC' );
		$this->assertSame(
			array(
				'due'      => 0,
				'inactive' => 0,
			),
			$this->privacy->run()
		);
		// An administrator cannot finish it early either.
		$this->assertSame( DonorPrivacy::RESTRICTED, $this->privacy->anonymize( $id, 'admin' ) );
		$this->assertFileExists( $path );

		// Due: the daily task only counts the donor for the warning; nothing is removed.
		$this->clock = (int) strtotime( '2037-12-31 23:00:00 UTC' );
		$this->assertSame( 1, $this->privacy->run()['due'] );
		$this->assertSame( 1, $this->privacy->due_count() );
		$this->assertFileExists( $path );
		$donor = $this->donors->find( $id );
		$this->assertNotNull( $donor );
		$this->assertSame( 'restricted', $donor['status'] );
		$this->assertSame( 'Nováková', $donor['last_name'] );
		// A GDPR request after the period does not touch the receipts either.
		$this->assertSame( DonorPrivacy::RESTRICTED, $this->privacy->anonymize( $id, 'request' ) );
		$this->assertFileExists( $path );

		// The administrator finishes it by hand: receipts are scrubbed, the PDF deleted.
		$this->assertSame( DonorPrivacy::ANONYMIZED, $this->privacy->anonymize( $id, 'admin' ) );
		$this->assertSame( 0, $this->privacy->due_count() );
		$donor = $this->donors->find( $id );
		$this->assertNotNull( $donor );
		$this->assertSame( 'anonymized', $donor['status'] );
		$this->assertSame( '', $donor['last_name'] );
		$this->assertFileDoesNotExist( $path );
		$stored = $this->receipts->find( $receipt->id );
		$this->assertNotNull( $stored );
		$this->assertTrue( $stored->data['anonymized'] );
		$this->assertSame( '', $stored->data['donor']['name'] );
		$this->assertSame( '', $stored->pdf_path );
		$this->assertSame( 'DAR-' . $receipt->sequence, $stored->number, 'The number series stays complete.' );
	}

	public function test_archiving_period_is_configurable_and_voided_receipts_do_not_count(): void {
		$this->f->settings->update( array( 'receipt_retention_years' => 5 ) );
		$a = $this->donor();
		$this->receipt( $a, '2026-03-01 00:00:00' );
		$this->assertSame( '2031-12-31 23:00:00', $this->privacy->receipts_kept_until( $a ) );
		// Issued on 31 December at 23:30 Prague time (UTC 22:30): still that year.
		$late = $this->donor( array( 'email' => 'late@example.org' ) );
		$this->receipt( $late, '2026-12-31 22:30:00' );
		$this->assertSame( '2031-12-31 23:00:00', $this->privacy->receipts_kept_until( $late ) );

		// A later voided receipt does not extend the period of a valid one.
		$c = $this->donor( array( 'email' => 'c@example.org' ) );
		$this->receipt( $c, '2025-05-01 00:00:00' );
		$this->receipt( $c, '2027-05-01 00:00:00', true );
		$this->assertSame( '2030-12-31 23:00:00', $this->privacy->receipts_kept_until( $c ) );

		// Only voided receipts: they are archived too, never deleted automatically.
		$b = $this->donor( array( 'email' => 'b@example.org' ) );
		$this->receipt( $b, '2026-03-01 00:00:00', true );
		$this->assertSame( DonorPrivacy::RESTRICTED, $this->privacy->anonymize( $b, 'admin' ) );
	}

	public function test_inactive_donors_are_anonymized_only_when_enabled(): void {
		$old    = $this->donor(
			array(
				'email'      => 'old@example.org',
				'created_at' => '2014-01-01 00:00:00',
			)
		);
		$recent = $this->donor( array( 'email' => 'recent@example.org' ) );
		$this->donation( $old, '2015-06-01 00:00:00' );
		$this->donation( $recent, '2026-06-01 00:00:00' );

		$this->assertSame( 0, $this->privacy->run()['inactive'], 'Off by default (OPEN-QUESTIONS 111).' );
		$this->f->settings->update(
			array(
				'donor_retention_enabled' => true,
				'donor_retention_years'   => 10,
			)
		);
		$this->assertSame( 1, $this->privacy->run()['inactive'] );
		$this->assertSame( 'anonymized', $this->donors->find( $old )['status'] ?? '' );
		$this->assertSame( 'active', $this->donors->find( $recent )['status'] ?? '' );
	}

	public function test_exporter_returns_the_donors_data(): void {
		$id = $this->donor();
		$this->donation( $id );
		$this->receipt( $id, '2027-01-10 10:00:00' );
		$this->donor( array( 'email' => 'someone-else@example.org' ) );

		$export = $this->privacy->export( 'Jana@Example.org' );
		$this->assertTrue( $export['done'] );
		$groups = array_count_values( array_column( $export['data'], 'group_id' ) );
		$this->assertSame(
			array(
				'dcz-donor'     => 1,
				'dcz-donations' => 1,
				'dcz-receipts'  => 1,
			),
			$groups
		);
		$text = (string) json_encode( $export, JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'Nováková', $text );
		$this->assertStringContainsString( 'Pro Alíka', $text );
		$this->assertStringContainsString( '{"name":"Member number","value":"M-4521"}', $text, 'The form\'s own fields are exported.' );
		$this->assertStringNotContainsString( 'someone-else', $text );
	}

	public function test_eraser_reports_what_is_retained(): void {
		$with = $this->donor();
		$this->receipt( $with, '2027-01-10 10:00:00' );
		$result = $this->privacy->erase( 'jana@example.org' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( '2037-12-31', $result['messages'][0] );
		$this->assertStringContainsString( 'never deleted automatically', $result['messages'][0] );

		$this->donor( array( 'email' => 'petr@example.org' ) );
		$result = $this->privacy->erase( 'petr@example.org' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );

		$this->assertFalse( $this->privacy->erase( 'nobody@example.org' )['items_removed'] );
	}

	public function test_privacy_policy_lists_the_enabled_gateways(): void {
		$this->assertStringContainsString( 'Stripe, GoPay', DonorPrivacy::policy_text( array( 'Stripe', 'GoPay' ) ) );
		$this->assertStringNotContainsString( 'Stripe', DonorPrivacy::policy_text( array() ) );
	}

	public function test_page_actions_need_a_nonce_and_the_manage_capability(): void {
		$id        = $this->donor();
		$public_id = (string) ( $this->donors->find( $id )['public_id'] ?? '' );
		$_POST     = array(
			'do'      => 'anonymize',
			'donor'   => $public_id,
			'confirm' => '1',
		);

		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONORS => true );
		try {
			$this->page->handle();
			$this->fail( 'Expected wp_die() without a nonce.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_REQUEST['_wpnonce']   = 'valid-nonce:' . DonorsPage::ACTION;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$this->page->handle();
			$this->fail( 'Expected wp_die() without the capability.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( 'active', $this->donors->find( $id )['status'] ?? '' );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONORS => true );
		try {
			$this->page->handle();
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( $public_id, $e->getMessage() );
		}
		$this->assertSame( 'anonymized', $this->donors->find( $id )['status'] ?? '' );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_page_needs_confirmation_and_a_public_id(): void {
		$id        = $this->donor();
		$public_id = (string) ( $this->donors->find( $id )['public_id'] ?? '' );

		$result = $this->page->act(
			array(
				'do'    => 'anonymize',
				'donor' => $public_id,
			),
			1
		);
		$this->assertSame( 'error', $result['notice'][0] );
		$this->assertSame( 'active', $this->donors->find( $id )['status'] ?? '' );

		// IDOR: internal numeric IDs are not accepted.
		$result = $this->page->act(
			array(
				'do'      => 'anonymize',
				'donor'   => (string) $id,
				'confirm' => '1',
			),
			1
		);
		$this->assertSame( 'error', $result['notice'][0] );
		$this->assertSame( 'active', $this->donors->find( $id )['status'] ?? '' );

		$other  = $this->donor( array( 'email' => 'dup@example.org' ) );
		$result = $this->page->act(
			array(
				'do'    => 'merge',
				'donor' => $public_id,
				'other' => (string) ( $this->donors->find( $other )['public_id'] ?? '' ),
			),
			1
		);
		$this->assertSame( 'error', $result['notice'][0] );
		$this->assertNotNull( $this->donors->find( $other ) );

		$this->receipt( $id, '2027-01-10 10:00:00' );
		$result = $this->page->act(
			array(
				'do'      => 'anonymize',
				'donor'   => $public_id,
				'confirm' => '1',
			),
			1
		);
		$this->assertSame( 'warning', $result['notice'][0] );
		$this->assertStringContainsString( '2037-12-31', $result['notice'][1] );
	}

	public function test_csv_cells_cannot_run_formulas(): void {
		foreach ( array( '=HYPERLINK("http://evil")', '+1+1', '-2+3', '@SUM(A1)', "\tx", "\rx" ) as $value ) {
			$this->assertSame( "'" . $value, CsvWriter::neutralize( $value ), $value );
		}
		$this->assertSame( '-150', CsvWriter::neutralize( '-150' ) );
		$this->assertSame( '-150,50', CsvWriter::neutralize( '-150,50' ) );
		$this->assertSame( 'Jana', CsvWriter::neutralize( 'Jana' ) );
		$this->assertSame( "\"a\"\"b\";\"'=1\"\r\n", CsvWriter::line( array( 'a"b', '=1' ) ) );
		$this->assertSame( '1234,05', CsvWriter::amount( 123405 ) );
		$this->assertSame( '-0,50', CsvWriter::amount( -50 ) );
		$this->assertSame( 'donate-cz-donors-2027-01-15.csv', CsvWriter::file_name( 'Donate CZ donors', '2027-01-15' ) );
	}

	public function test_export_streams_chunks_and_is_audited(): void {
		$rows   = array_map(
			static fn( int $i ): array => array(
				'public_id'         => 'd' . $i,
				'email'             => 'u' . $i . '@example.org',
				'first_name'        => 0 === $i ? '=cmd|"/c calc"!A1' : 'Jana',
				'last_name'         => 'Nováková',
				'company'           => '',
				'ico'               => '',
				'phone'             => '',
				'street'            => '',
				'city'              => '',
				'zip'               => '',
				'country'           => 'CZ',
				'status'            => 'active',
				'tags'              => ',VIP,',
				'marketing_consent' => '1',
				'created_at'        => '2027-01-01 00:00:00',
				'donations'         => '2',
				'total'             => '150050',
				'last_paid'         => null,
			),
			range( 0, 1199 )
		);
		$calls  = array();
		$export = new CsvExport(
			static fn(): array => array(),
			static function ( array $filters, int $offset, int $limit ) use ( $rows, &$calls ): array {
				$calls[] = array( $filters['status'], $offset, $limit );
				return array_slice( $rows, $offset, $limit );
			},
			static fn(): string => '',
			static fn( string $utc ): string => substr( $utc, 0, 16 ),
			$this->audit
		);
		$out    = '';
		$count  = $export->write(
			'donors',
			array(
				'status' => 'active',
				's'      => 'jana@example.org',
			),
			static function ( string $chunk ) use ( &$out ): void {
				$out .= $chunk;
			}
		);
		$this->assertSame( 1200, $count );
		$this->assertSame( array( array( 'active', 0, 500 ), array( 'active', 500, 500 ), array( 'active', 1000, 500 ) ), $calls );
		$this->assertStringStartsWith( CsvWriter::BOM . '"ID";', $out );
		$this->assertStringContainsString( "\"'=cmd|\"\"/c calc\"\"!A1\"", $out );
		$this->assertStringContainsString( '"1500,50"', $out );
		$this->assertSame( 1201, substr_count( $out, "\r\n" ) );

		$audit = $this->audit( 'export.csv' );
		$this->assertCount( 1, $audit );
		$this->assertStringContainsString( '"rows":1200', (string) $audit[0]['context'] );
		$this->assertStringNotContainsString( 'jana@example.org', (string) $audit[0]['context'], 'The search term may be personal data.' );
	}

	public function test_donation_export_has_the_form_fields_column(): void {
		$row    = array(
			'public_id'             => 'd1',
			'campaign_id'           => '7',
			'amount'                => '50000',
			'fee_covered_amount'    => '0',
			'refunded_amount'       => '0',
			'currency'              => 'CZK',
			'status'                => 'paid',
			'type'                  => 'one_time',
			'gateway'               => 'stripe',
			'gateway_method'        => 'card',
			'variable_symbol'       => '',
			'mode'                  => 'live',
			'is_anonymous'          => '0',
			'tax_receipt_requested' => '0',
			'created_at'            => '2027-01-01 00:00:00',
			'paid_at'               => null,
			'form_fields'           => '[{"key":"member","label":"=Member","value":"1"},{"key":"shirt","label":"T-shirt","value":"L"},{"bad":1}]',
			'email'                 => 'jana@example.org',
			'first_name'            => 'Jana',
			'last_name'             => 'Nováková',
			'company'               => '',
		);
		$export = new CsvExport(
			static fn( array $filters, int $offset ): array => 0 === $offset ? array( $row ) : array(),
			static fn(): array => array(),
			static fn(): string => 'Campaign',
			static fn( string $utc ): string => $utc,
			$this->audit
		);
		$out    = '';
		$export->write(
			'donations',
			array(),
			static function ( string $chunk ) use ( &$out ): void {
				$out .= $chunk;
			}
		);
		$this->assertStringContainsString( ';"Form fields"' . "\r\n", $out );
		$this->assertStringContainsString( ';"\'=Member: 1; T-shirt: L"' . "\r\n", $out, 'A cell that would start a formula is defused.' );
	}

	public function test_export_needs_a_nonce_and_the_export_capability(): void {
		$export                 = new CsvExport(
			static fn(): array => throw new \LogicException( 'Must not run.' ),
			static fn(): array => throw new \LogicException( 'Must not run.' ),
			static fn(): string => '',
			static fn( string $utc ): string => $utc,
			$this->audit
		);
		$_POST                  = array( 'type' => 'donors' );
		\DczWpState::$user_caps = array( Capabilities::EXPORT => true );
		try {
			$export->handle();
			$this->fail( 'Expected wp_die() without a nonce.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . CsvExport::ACTION;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$export->handle();
			$this->fail( 'Expected wp_die() without the capability.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_list_filters_are_whitelisted(): void {
		$filters = DonorList::filters(
			array(
				'status'  => "active' OR 1=1",
				'orderby' => 'email; DROP TABLE',
				'order'   => 'sideways',
				'tag'     => "VIP,\x00x",
				'paged'   => '-5',
			),
			Mode::Live
		);
		$this->assertSame( '', $filters['status'] );
		$this->assertSame( 'created', $filters['orderby'] );
		$this->assertSame( 'desc', $filters['order'] );
		$this->assertSame( 'VIPx', $filters['tag'] );
		$this->assertSame( 1, $filters['page'] );
		$this->assertSame( 'p.created_at DESC, p.id DESC', DonorList::order_by( $filters ) );

		[ $where, $values ] = DonorList::where(
			array( 'tag' => 'V%P' ) + $filters,
			static fn( string $v ): string => addcslashes( $v, '_%\\' )
		);
		$this->assertSame( '1=1 AND p.tags LIKE %s', $where );
		$this->assertSame( array( '%,V\\%P,%' ), $values );
	}
}
