<?php
/**
 * One rule for every total of the administration (OPEN-QUESTIONS 179):
 * paid and partially refunded donations in CZK, net of refunds; test
 * donations only with "Include test donations" (default: while the site is
 * in test mode). The donor, campaign, Dashboard and Reports figures follow
 * a payment and its refund.
 *
 * Threat model rows (spec 23.1): tampering with donation states (only the
 * verified notification changes the totals) and misleading figures (test
 * donations are never counted without a label).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Reports;

use DonateCZ\Admin\DonorsPage;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Reports\TotalsRecalculation;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Rest\Admin\DashboardController;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryDonorStore;
use DonateCZ\Tests\Support\MemoryReceiptStore;
use DonateCZ\Tests\Support\MemoryReportStore;
use DonateCZ\Tests\Support\WpTestCase;

final class TotalsScopeTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow( Mode::Test );
	}

	/**
	 * A stored donation row.
	 *
	 * @param array<string, mixed> $set Values.
	 * @return array<string, mixed>
	 */
	private static function row( array $set ): array {
		return $set + array(
			'status'             => 'paid',
			'currency'           => 'CZK',
			'mode'               => 'live',
			'amount'             => 10000,
			'fee_covered_amount' => 0,
			'refunded_amount'    => 0,
		);
	}

	public function test_the_rule_counts_completed_donations_net_of_refunds(): void {
		$live = TotalsScope::live();
		$all  = TotalsScope::with_test();
		$this->assertTrue( $live->counts( self::row( array() ) ), 'Paid.' );
		$this->assertTrue( $live->counts( self::row( array( 'status' => 'partially_refunded' ) ) ), 'Partially refunded.' );
		foreach ( array( 'pending', 'awaiting_transfer', 'failed', 'cancelled', 'expired', 'refunded' ) as $status ) {
			$this->assertFalse( $all->counts( self::row( array( 'status' => $status ) ) ), $status . ' does not count.' );
		}
		$this->assertFalse( $all->counts( self::row( array( 'currency' => 'EUR' ) ) ), 'CZK only.' );
		$this->assertFalse( $live->counts( self::row( array( 'mode' => 'test' ) ) ), 'Test donations only on request.' );
		$this->assertTrue( $all->counts( self::row( array( 'mode' => 'test' ) ) ) );

		$this->assertSame( 10500, TotalsScope::net( self::row( array( 'fee_covered_amount' => 500 ) ) ), 'A covered fee counts.' );
		$this->assertSame(
			7500,
			TotalsScope::net(
				self::row(
					array(
						'fee_covered_amount' => 500,
						'refunded_amount'    => 3000,
					)
				)
			),
			'Refunds are subtracted.'
		);
		$this->assertSame( 0, TotalsScope::net( self::row( array( 'refunded_amount' => 20000 ) ) ), 'Never below zero.' );

		$this->assertSame( "d.status IN ('paid','partially_refunded') AND d.currency = 'CZK' AND d.mode = 'live'", $live->where_sql( 'd.' ) );
		$this->assertSame( "mode IN ('live','test')", $all->mode_sql() );
		$this->assertSame( "mode = 'live'", $live->mode_sql( "x'; DROP TABLE t; --" ), 'Only a one-letter alias is used.' );
		$this->assertSame( 'GREATEST(CAST(amount AS SIGNED) + CAST(fee_covered_amount AS SIGNED) - CAST(refunded_amount AS SIGNED), 0)', TotalsScope::net_sql() );
	}

	public function test_include_test_donations_defaults_to_the_site_mode(): void {
		$this->assertTrue( TotalsScope::default_for( Mode::Test )->include_test, 'Test mode: included.' );
		$this->assertFalse( TotalsScope::default_for( Mode::Live )->include_test, 'Live mode: left out.' );
		$this->assertFalse( TotalsScope::from_input( '0', Mode::Test )->include_test );
		$this->assertTrue( TotalsScope::from_input( '1', Mode::Live )->include_test );
		$this->assertTrue( TotalsScope::from_input( 'yes', Mode::Test )->include_test, 'Unknown values: the default.' );
		$this->assertFalse( TotalsScope::from_input( null, Mode::Live )->include_test );
		$this->assertSame( array( 'all', 'live' ), array( TotalsScope::with_test()->key(), TotalsScope::live()->key() ) );

		$this->assertSame( 'Live donations only (paid, net of refunds)', DonorsPage::scope_label( TotalsScope::live(), 0 ) );
		$this->assertStringContainsString( 'test donations counted: 2', DonorsPage::scope_label( TotalsScope::with_test(), 2 ) );
	}

	/**
	 * Dashboard data for the last 30 days.
	 *
	 * @param string $test "1", "0" or '' (default).
	 * @return array<string, mixed>
	 */
	private function dashboard( string $test = '' ): array {
		$reports    = new MemoryReportStore( $this->f->store );
		$controller = new DashboardController(
			new Reports( $reports, new ArrayOptionStore() ),
			$reports,
			static fn(): array => array(),
			static fn(): array => array(),
			static fn(): string => '',
			static fn( string $utc ): string => $utc,
			static fn(): int => DonationFlow::NOW + 60,
			new \DateTimeZone( 'Europe/Prague' ),
			Mode::Test
		);
		$request    = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/dashboard' );
		$request->set_param( 'period', '30d' );
		if ( '' !== $test ) {
			$request->set_param( 'test', $test );
		}
		$data = $controller->get( $request )->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	/**
	 * Donor, campaign, Dashboard and Reports figures: [amount, count] each.
	 *
	 * @param TotalsScope $scope    Scope.
	 * @param int         $donor_id Donor.
	 * @return array<string, array{0: int, 1: int}>
	 */
	private function figures( TotalsScope $scope, int $donor_id ): array {
		$donor    = $this->f->store->totals( $scope, 0, $donor_id );
		$campaign = $this->f->store->totals( $scope, 7 );
		$tiles    = $this->dashboard( $scope->include_test ? '1' : '0' )['tiles'];
		$period   = Period::from_request( 'last30', '', '', DonationFlow::NOW + 60, new \DateTimeZone( 'Europe/Prague' ) );
		$report   = ( new Reports( new MemoryReportStore( $this->f->store ), new ArrayOptionStore() ) )->build( $period, $scope )['summary'];
		return array(
			'donor'     => array( $donor['amount'], $donor['count'] ),
			'campaign'  => array( $campaign['amount'], $campaign['count'] ),
			'dashboard' => array( (int) preg_replace( '/\D/', '', (string) $tiles['total']['value'] ) * 100, (int) $tiles['count']['value'] ),
			'reports'   => array( $report['sum'], $report['count'] ),
		);
	}

	public function test_a_paid_one_time_donation_moves_every_total_and_a_refund_takes_it_back(): void {
		$outcome = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $outcome->status );
		$donation = $this->f->store->only();
		$this->assertSame( Mode::Test, $donation->mode, 'A donation made in test mode.' );
		$donor_id = (int) $donation->donor_id;
		$this->assertGreaterThan( 0, $donor_id );
		$zero = array(
			'donor'     => array( 0, 0 ),
			'campaign'  => array( 0, 0 ),
			'dashboard' => array( 0, 0 ),
			'reports'   => array( 0, 0 ),
		);
		$this->assertSame( $zero, $this->figures( TotalsScope::with_test(), $donor_id ), 'Pending: not counted.' );

		$paid = new NormalizedEvent( 'mock', 'evt_paid', NormalizedEvent::PAYMENT_PAID, $donation->public_id, $this->f->mock->payment_id( $donation->public_id ), null, 50000, 'CZK', Mode::Test );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $paid ) );
		$one = array(
			'donor'     => array( 50000, 1 ),
			'campaign'  => array( 50000, 1 ),
			'dashboard' => array( 50000, 1 ),
			'reports'   => array( 50000, 1 ),
		);
		$this->assertSame( $one, $this->figures( TotalsScope::with_test(), $donor_id ), 'Paid: the same number everywhere.' );
		$this->assertSame( $zero, $this->figures( TotalsScope::live(), $donor_id ), 'A test donation never counts as live.' );
		$this->assertSame( 1, $this->f->store->totals( TotalsScope::with_test(), 0, $donor_id )['test_count'], 'Labelled as test.' );
		$this->assertSame( 1, $this->dashboard()['scope']['test_count'], 'Dashboard default in test mode includes it, with the count.' );

		$partial = new NormalizedEvent( 'mock', 'evt_partial', NormalizedEvent::PAYMENT_REFUNDED, $donation->public_id, $this->f->mock->payment_id( $donation->public_id ), null, null, 'CZK', Mode::Test, 20000 );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $partial ) );
		$this->assertSame( DonationStatus::PartiallyRefunded, $this->f->store->find_donation_by_id( $donation->id )?->status );
		$this->assertSame(
			array(
				'donor'     => array( 30000, 1 ),
				'campaign'  => array( 30000, 1 ),
				'dashboard' => array( 30000, 1 ),
				'reports'   => array( 30000, 1 ),
			),
			$this->figures( TotalsScope::with_test(), $donor_id ),
			'Partial refund: net everywhere.'
		);

		$full = new NormalizedEvent( 'mock', 'evt_full', NormalizedEvent::PAYMENT_REFUNDED, $donation->public_id, $this->f->mock->payment_id( $donation->public_id ), null, null, 'CZK', Mode::Test, 50000 );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $full ) );
		$this->assertSame( $zero, $this->figures( TotalsScope::with_test(), $donor_id ), 'Fully refunded: back to zero everywhere.' );
	}

	public function test_failed_and_live_donations(): void {
		$this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$donation = $this->f->store->only();
		$failed   = new NormalizedEvent( 'mock', 'evt_failed', NormalizedEvent::PAYMENT_FAILED, $donation->public_id, $this->f->mock->payment_id( $donation->public_id ), null, null, null, Mode::Test );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $failed ) );
		$this->assertSame( 0, $this->f->store->totals( TotalsScope::with_test(), 0, (int) $donation->donor_id )['count'], 'Failed: not counted.' );

		// A live donation of the same donor counts in both scopes.
		$id                                   = (int) array_key_first( $this->f->store->donations );
		$this->f->store->donations[ $id + 1 ] = array_merge(
			$this->f->store->donations[ $id ],
			array(
				'id'        => $id + 1,
				'public_id' => 'live-1',
				'mode'      => 'live',
				'status'    => 'paid',
				'paid_at'   => gmdate( 'Y-m-d H:i:s', DonationFlow::NOW ),
			)
		);
		$this->assertSame( 50000, $this->f->store->totals( TotalsScope::live(), 0, (int) $donation->donor_id )['amount'] );
		$this->assertSame( 0, $this->f->store->totals( TotalsScope::live(), 0, (int) $donation->donor_id )['test_count'] );
		$this->assertSame( 50000, $this->f->store->totals( TotalsScope::with_test(), 7 )['amount'] );
	}

	public function test_recalculation_clears_every_cache_once(): void {
		$calls  = array();
		$donors = new MemoryDonorStore( $this->f->store, new MemoryReceiptStore( $this->f->store ) );
		$run    = new TotalsRecalculation(
			static function () use ( &$calls ): void {
				$calls[] = 'reports';
			},
			static fn(): array => array( 7, 9 ),
			static function ( int $id ) use ( &$calls ): void {
				$calls[] = 'progress ' . $id;
			},
			static fn(): DonorStore => $donors
		);
		$this->assertSame( 2, $run->run() );
		$this->assertSame( array( 'reports', 'progress 7', 'progress 9' ), $calls );
		$this->assertSame( 'dcz_recalculate_totals', TotalsRecalculation::ACTION );
	}
}
