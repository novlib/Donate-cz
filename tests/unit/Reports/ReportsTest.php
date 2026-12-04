<?php
/**
 * Reports: periods, figures against a hand count, cache, chart and export.
 *
 * Threats 23.1: "CSRF in the administration", "Privilege escalation",
 * "XSS in the administration" and "CSV injection".
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Reports;

use DonateCZ\Admin\CsvWriter;
use DonateCZ\Admin\ReportsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Reports\SvgChart;
use DonateCZ\Repositories\WpdbReportStore;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\MemoryDonationStore;
use DonateCZ\Tests\Support\MemoryReportStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class ReportsTest extends WpTestCase {

	/** 15. 3. 2027 12:00 Prague (CET, UTC+1). */
	private const NOW = 1_805_108_400;

	private MemoryDonationStore $store;
	private ArrayOptionStore $options;
	private \DateTimeZone $zone;
	private MemoryTableWriter $audit_rows;

	protected function setUp(): void {
		parent::setUp();
		$this->store      = new MemoryDonationStore();
		$this->options    = new ArrayOptionStore();
		$this->zone       = new \DateTimeZone( 'Europe/Prague' );
		$this->audit_rows = new MemoryTableWriter();
	}

	/** @var array<string, mixed> Fake transients. */
	private array $cache = array();

	private function reports(): Reports {
		return new Reports(
			new MemoryReportStore( $this->store ),
			$this->options,
			fn( string $key ): mixed => $this->cache[ $key ] ?? false,
			function ( string $key, mixed $value ): void {
				$this->cache[ $key ] = $value;
			}
		);
	}

	private function period( string $preset, string $from = '', string $to = '' ): Period {
		return Period::from_request( $preset, $from, $to, self::NOW, $this->zone );
	}

	/**
	 * A donation row.
	 *
	 * @param array<string, mixed> $set Fields.
	 */
	private function donation( array $set ): int {
		$d                     = new Donation( Money::of( (int) ( $set['amount'] ?? 10000 ), (string) ( $set['currency'] ?? 'CZK' ) ) );
		$d->public_id          = 'p-' . bin2hex( random_bytes( 5 ) );
		$d->campaign_id        = (int) ( $set['campaign'] ?? 1 );
		$d->donor_id           = (int) ( $set['donor'] ?? 1 );
		$d->status             = $set['status'] ?? DonationStatus::Paid;
		$d->type               = $set['type'] ?? DonationType::OneTime;
		$d->mode               = $set['mode'] ?? Mode::Live;
		$d->gateway            = (string) ( $set['gateway'] ?? 'stripe' );
		$d->gateway_method     = (string) ( $set['method'] ?? 'card' );
		$d->fee_covered_amount = (int) ( $set['fee'] ?? 0 );
		$d->refunded_amount    = (int) ( $set['refunded'] ?? 0 );
		$d->failure_code       = (string) ( $set['reason'] ?? '' );
		$d->utm                = (array) ( $set['utm'] ?? array() );
		$d->created_at         = (string) ( $set['created'] ?? $set['paid'] ?? '2027-03-01 10:00:00' );
		$d->paid_at            = in_array( $d->status, array( DonationStatus::Paid, DonationStatus::PartiallyRefunded, DonationStatus::Refunded ), true ) ? (string) ( $set['paid'] ?? $d->created_at ) : null;
		return $this->store->insert_donation( $d );
	}

	private function subscription( SubscriptionStatus $status, int $amount, string $created, ?string $cancelled = null ): void {
		$s               = new Subscription( Money::of( $amount ) );
		$s->public_id    = 's-' . bin2hex( random_bytes( 5 ) );
		$s->donor_id     = 1;
		$s->status       = $status;
		$s->mode         = Mode::Live;
		$s->created_at   = $created;
		$s->cancelled_at = $cancelled;
		$this->store->insert_subscription( $s );
	}

	/**
	 * Hand-counted March 2027 (UTC times; Prague is UTC+1 in March before the 28th).
	 */
	private function fixture(): void {
		// Donor 1: first gift in February, returning in March.
		$this->donation(
			array(
				'donor'  => 1,
				'amount' => 50000,
				'paid'   => '2027-02-10 09:00:00',
			)
		);
		$this->donation(
			array(
				'donor'  => 1,
				'amount' => 100000,
				'fee'    => 3000,
				'paid'   => '2027-03-02 09:00:00',
				'utm'    => array( 'utm_source' => 'newsletter' ),
			)
		);
		// Donor 2: new; 1 000 Kč with 400 Kč refunded = 600 Kč.
		$this->donation(
			array(
				'donor'    => 2,
				'amount'   => 100000,
				'refunded' => 40000,
				'status'   => DonationStatus::PartiallyRefunded,
				'paid'     => '2027-03-05 10:00:00',
				'campaign' => 2,
				'gateway'  => 'gopay',
				'method'   => 'bank_button',
			)
		);
		// Donor 3: new, monthly renewal of 200 Kč.
		$this->donation(
			array(
				'donor'   => 3,
				'amount'  => 20000,
				'type'    => DonationType::RecurringRenewal,
				'paid'    => '2027-03-10 12:00:00',
				'created' => '2027-03-10 12:00:00',
			)
		);
		// 31. 3. 2027 00:30 Prague (CEST) = 30. 3. 22:30 UTC: still March.
		$this->donation(
			array(
				'donor'  => 4,
				'amount' => 30000,
				'paid'   => '2027-03-30 22:30:00',
			)
		);
		// 28. 2. 2027 23:30 UTC = 1. 3. 00:30 Prague: counts in March.
		$this->donation(
			array(
				'donor'  => 5,
				'amount' => 10000,
				'paid'   => '2027-02-28 23:30:00',
			)
		);
		// Not counted: fully refunded, test mode, EUR, failed, pending, April.
		$this->donation(
			array(
				'donor'    => 6,
				'amount'   => 70000,
				'refunded' => 70000,
				'status'   => DonationStatus::Refunded,
				'paid'     => '2027-03-03 10:00:00',
			)
		);
		$this->donation(
			array(
				'amount' => 99900,
				'mode'   => Mode::Test,
				'paid'   => '2027-03-03 10:00:00',
			)
		);
		$this->donation(
			array(
				'amount'   => 5000,
				'currency' => 'EUR',
				'paid'     => '2027-03-03 10:00:00',
			)
		);
		$this->donation(
			array(
				'status'  => DonationStatus::Failed,
				'created' => '2027-03-04 10:00:00',
				'gateway' => 'gopay',
				'reason'  => 'gopay_canceled',
			)
		);
		$this->donation(
			array(
				'status'  => DonationStatus::Abandoned,
				'created' => '2027-03-04 11:00:00',
				'reason'  => 'not_paid_in_time',
			)
		);
		$this->donation(
			array(
				'amount' => 80000,
				'paid'   => '2027-03-31 22:00:00',
			)
		);
		$this->subscription( SubscriptionStatus::Active, 20000, '2027-01-05 10:00:00' );
		$this->subscription( SubscriptionStatus::Active, 50000, '2027-03-08 10:00:00' );
		$this->subscription( SubscriptionStatus::Cancelled, 30000, '2027-01-20 10:00:00', '2027-03-12 10:00:00' );
		$this->subscription( SubscriptionStatus::Pending, 10000, '2027-03-09 10:00:00' );
	}

	public function test_report_matches_a_hand_count(): void {
		$this->fixture();
		$report = $this->reports()->build( $this->period( 'month' ), Mode::Live );

		// 1 030 + 600 + 200 + 300 + 100 Kč.
		$s = $report['summary'];
		$this->assertSame( 5, $s['count'] );
		$this->assertSame( 223000, $s['sum'] );
		$this->assertSame( 5, $s['donors'] );
		$this->assertSame( 44600, $s['average'] );
		$this->assertSame( 30000, $s['median'] );
		$this->assertSame( 4, $s['one_time_count'] );
		$this->assertSame( 203000, $s['one_time_sum'] );
		$this->assertSame( 1, $s['recurring_count'] );
		$this->assertSame( 20000, $s['recurring_sum'] );

		// February before the 28th 23:30 UTC: one gift of 500 Kč.
		$this->assertSame( 1, $report['previous']['count'] );
		$this->assertSame( 50000, $report['previous']['sum'] );
		$this->assertSame( '2027-02-01', $report['previous']['from'] );

		$this->assertSame(
			array(
				'new_donors'       => 4,
				'new_sum'          => 120000,
				'returning_donors' => 1,
				'returning_sum'    => 103000,
			),
			$report['donors']
		);
		$this->assertSame( 1, $report['top_donors'][0]['donor_id'] );

		// 70 000 + 20 000 MRR; one of two active at the start cancelled.
		$this->assertSame( 2, $report['subscriptions']['active'] );
		$this->assertSame( 70000, $report['subscriptions']['mrr'] );
		$this->assertSame( 1, $report['subscriptions']['new'] );
		$this->assertSame( 1, $report['subscriptions']['cancelled'] );
		$this->assertSame( 2, $report['subscriptions']['active_at_start'] );
		$this->assertSame( 50.0, $report['subscriptions']['churn'] );

		// Created in March, renewals aside: 6 paid (incl. refunded and EUR) of 8 started.
		$this->assertSame( 8, $report['funnel']['started'] );
		$this->assertSame( 6, $report['funnel']['paid'] );
		$this->assertSame( 75.0, $report['funnel']['rate'] );
		$this->assertSame(
			array(
				array(
					'status'  => 'abandoned',
					'gateway' => 'stripe',
					'reason'  => 'not_paid_in_time',
					'count'   => 1,
				),
				array(
					'status'  => 'failed',
					'gateway' => 'gopay',
					'reason'  => 'gopay_canceled',
					'count'   => 1,
				),
			),
			$report['failed']
		);

		$campaigns = $report['breakdowns']['campaign'];
		$this->assertSame( array( '1', '2' ), array_column( $campaigns, 'key' ) );
		$this->assertSame( 163000, $campaigns[0]['sum'] );
		$this->assertSame( array( 'card', 'bank_button' ), array_column( $report['breakdowns']['method'], 'key' ) );
		$this->assertSame( array( '', 'newsletter' ), array_column( $report['breakdowns']['utm_source'], 'key' ) );
		$this->assertSame( 103000, $report['breakdowns']['utm_source'][1]['sum'] );

		// Daily series in Prague days: 1. 3. (100), 2. 3. (1 030), 5. 3. (600), 10. 3. (200), 31. 3. (300).
		$points = array_column( $report['series']['points'], 'sum', 'key' );
		$this->assertSame( 'day', $report['series']['unit'] );
		$this->assertCount( 31, $points );
		$this->assertSame( 10000, $points['2027-03-01'] );
		$this->assertSame( 103000, $points['2027-03-02'] );
		$this->assertSame( 30000, $points['2027-03-31'] );
		$this->assertSame( $s['sum'], array_sum( $points ) );

		// All-time live CZK: February 500 + March 2 230 + April 800 Kč over six donors (1, 2, 3, 4, 5 and 1 for April).
		$this->assertSame( 353000, $report['lifetime']['sum'] );
	}

	public function test_year_uses_monthly_buckets(): void {
		$this->fixture();
		$report = $this->reports()->build( $this->period( 'year' ), Mode::Live );
		$points = array_column( $report['series']['points'], 'sum', 'key' );
		$this->assertSame( 'month', $report['series']['unit'] );
		$this->assertCount( 12, $points );
		$this->assertSame( 50000, $points['2027-02'] );
		$this->assertSame( 223000, $points['2027-03'] );
		$this->assertSame( 80000, $points['2027-04'] );
	}

	public function test_periods_and_previous_periods(): void {
		$week = $this->period( 'week' );
		$this->assertSame( array( '2027-03-15', '2027-03-21' ), $week->label_days() );
		$this->assertSame( array( '2027-03-08', '2027-03-14' ), $week->previous()->label_days() );
		$this->assertSame( '2027-03-14 23:00:00', $week->utc_from() );

		$month = $this->period( 'month' );
		$this->assertSame( '2027-02-28 23:00:00', $month->utc_from() );
		$this->assertSame( '2027-03-31 22:00:00', $month->utc_to(), 'Summer time starts on 28 March.' );
		$this->assertSame( array( '2027-02-01', '2027-02-28' ), $month->previous()->label_days() );

		$this->assertSame( array( '2027-03-15', '2027-03-15' ), $this->period( 'today' )->label_days() );
		$this->assertSame( array( '2027-02-14', '2027-03-15' ), $this->period( 'last30' )->label_days() );
		$this->assertSame( array( '2026-01-01', '2026-12-31' ), $this->period( 'year' )->previous()->label_days() );

		$custom = $this->period( 'custom', '2027-01-10', '2027-01-19' );
		$this->assertSame( 10, $custom->days() );
		$this->assertSame( array( '2026-12-31', '2027-01-09' ), $custom->previous()->label_days() );

		// Invalid input falls back to this month.
		foreach ( array( array( '2027-02-30', '2027-03-01' ), array( '2027-03-10', '2027-03-01' ), array( "2027-01-01' OR 1", '2027-01-02' ), array( '1990-01-01', '2027-01-01' ) ) as [ $from, $to ] ) {
			$this->assertSame( 'month', $this->period( 'custom', $from, $to )->preset, $from );
		}
		$this->assertSame( 'month', $this->period( 'bogus' )->preset );
	}

	public function test_cache_is_used_and_invalidated_by_payments(): void {
		$this->fixture();
		$reports = $this->reports();
		$reports->register();
		$first = $reports->report( $this->period( 'month' ), Mode::Live );
		$this->assertCount( 1, $this->cache );

		$this->donation(
			array(
				'amount' => 500000,
				'paid'   => '2027-03-14 10:00:00',
			)
		);
		$this->assertSame( $first, $reports->report( $this->period( 'month' ), Mode::Live ), 'Cached until something changes.' );

		do_action( 'dcz_donation_status_changed' );
		$second = $reports->report( $this->period( 'month' ), Mode::Live );
		$this->assertSame( $first['summary']['sum'] + 500000, $second['summary']['sum'] );
	}

	public function test_median_and_change_helpers(): void {
		$this->assertSame( 0, WpdbReportStore::middle( array() ) );
		$this->assertSame( 7, WpdbReportStore::middle( array( 7 ) ) );
		$this->assertSame( 15, WpdbReportStore::middle( array( 10, 20 ) ) );
		$this->assertNull( Reports::change( 10, 0 ) );
		$this->assertSame( 50.0, Reports::change( 150, 100 ) );
		$this->assertSame( -25.0, Reports::change( 75, 100 ) );
		$this->assertSame( "12,5\u{00A0}%", ReportsPage::percent( 12.5 ) );
		$this->assertSame( "−25\u{00A0}% vs previous period", ReportsPage::change_text( 75, 100 ) );
		$this->assertSame( '', WpdbReportStore::utm_value( '{"utm_source":["x"]}', 'utm_source' ) );
		$this->assertSame( '', WpdbReportStore::utm_value( 'not json', 'utm_source' ) );
	}

	public function test_chart_escapes_labels_and_keeps_mark_specs(): void {
		$svg = SvgChart::columns(
			array(
				array(
					'label' => '<b>1</b>',
					'value' => 1000,
					'title' => '"><script>alert(1)</script>',
				),
				array(
					'label' => '2',
					'value' => 0,
					'title' => 'zero',
				),
			),
			static fn( int $v ): string => (string) $v,
			'Income & more'
		);
		$this->assertStringNotContainsString( '<script>', $svg );
		$this->assertStringNotContainsString( '<b>', $svg );
		$this->assertStringContainsString( 'aria-label="Income &amp; more"', $svg );
		$this->assertSame( 1, substr_count( $svg, 'class="dcz-chart-bar"' ), 'A zero value draws no column.' );
		$this->assertSame( 2, substr_count( $svg, 'tabindex="0"' ) );
		$this->assertSame( 'M10 100V80Q10 76 14 76H30Q34 76 34 80V100Z', SvgChart::bar_path( 10, 100, 24, 24 ) );
		$this->assertSame( array( 0, 100000, 200000, 300000 ), SvgChart::ticks( 223000 ) );
		$this->assertSame( array( 0, 100 ), SvgChart::ticks( 0 ) );
		$this->assertSame( array( 0, 1, 2, 3 ), SvgChart::ticks( 3 ) );
	}

	private function page(): ReportsPage {
		$reports = $this->reports();
		return new ReportsPage(
			$reports,
			static fn( string $dimension, string $key ): string => 'campaign' === $dimension ? '=Kampaň ' . $key : '',
			static fn(): int => self::NOW,
			$this->zone,
			Mode::Live,
			new AuditLog( $this->audit_rows, static fn(): int => 1, static fn(): string => '', static fn(): int => self::NOW )
		);
	}

	public function test_csv_export_of_a_section(): void {
		$this->fixture();
		$csv = $this->page()->csv(
			'campaign',
			array(
				'period' => 'month',
				'mode'   => 'live',
			)
		);
		$this->assertNotNull( $csv );
		$this->assertStringStartsWith( CsvWriter::BOM, $csv );
		$this->assertStringContainsString( "\"'=Kampaň 1\";\"4\";\"1630,00\"\r\n", $csv, 'Formula neutralized, amount as a number.' );
		$this->assertNull( $this->page()->csv( 'nonsense', array() ) );
		$this->assertCount( 1, $this->audit_rows->rows['audit_log'] ?? array() );
	}

	public function test_export_needs_a_nonce_and_both_capabilities(): void {
		$page                   = $this->page();
		$_POST                  = array( 'section' => 'campaign' );
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_REPORTS => true,
			Capabilities::EXPORT       => true,
		);
		try {
			$page->handle_export();
			$this->fail( 'Expected wp_die() without a nonce.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . ReportsPage::ACTION;
		foreach ( array( Capabilities::VIEW_REPORTS, Capabilities::EXPORT ) as $only ) {
			\DczWpState::$user_caps = array( $only => true );
			try {
				$page->handle_export();
				$this->fail( 'Expected wp_die() with only ' . $only );
			} catch ( \DczWpDieException $e ) {
				$this->assertSame( 403, $e->status );
			}
		}
		$_POST    = array();
		$_REQUEST = array();
		$this->assertSame( array(), $this->audit_rows->rows['audit_log'] ?? array() );
	}

	private function overview(): \DonateCZ\Admin\OverviewPage {
		return new \DonateCZ\Admin\OverviewPage(
			new MemoryReportStore( $this->store ),
			static fn(): array => array(
				array(
					'id'                 => '1',
					'created_at'         => '2027-03-02 09:00:00',
					'status'             => 'paid',
					'is_anonymous'       => '0',
					'first_name'         => '<img src=x onerror=alert(1)>',
					'last_name'          => 'N.',
					'amount'             => '100000',
					'fee_covered_amount' => '0',
					'currency'           => 'CZK',
				),
			),
			static fn(): int => 3,
			static fn(): array => array( array( 'error', '<b>No gateway</b>', 'javascript:alert(1)' ) ),
			static fn( int $id ): string => 'Kampaň ' . $id,
			static fn( string $utc ): string => $utc,
			static fn(): int => self::NOW,
			$this->zone,
			Mode::Live
		);
	}

	public function test_overview_shows_figures_and_escapes(): void {
		$this->fixture();
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		ob_start();
		$this->overview()->render();
		$html = str_replace( "\u{00A0}", ' ', (string) ob_get_clean() );
		$this->assertStringContainsString( '2 230 Kč', $html, 'This month.' );
		$this->assertStringContainsString( 'Kampaň 1', $html );
		$this->assertStringContainsString( '<p class="dcz-kpi-value">3</p>', $html, 'Unmatched bank movements.' );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<b>No gateway', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( 'page=donate-cz-reports', $html, 'No reports link without the capability.' );

		$periods = $this->overview()->periods();
		$this->assertSame( 0, $periods['today']['sum'] );
		$this->assertSame( 223000, $periods['month']['sum'] );
		$this->assertSame( 353000, $periods['year']['sum'] );

		\DczWpState::$user_caps = array();
		$this->expectException( \DczWpDieException::class );
		$this->overview()->render();
	}

	public function test_dashboard_widget_follows_the_setting(): void {
		$this->overview()->register( false );
		$this->assertArrayNotHasKey( 'wp_dashboard_setup', \DczWpState::$filters );
		$this->overview()->register( true );
		$this->assertCount( 1, \DczWpState::$filters['wp_dashboard_setup'] );
		ob_start();
		$this->overview()->render_widget();
		$this->assertStringContainsString( 'MRR', (string) ob_get_clean() );
	}

	public function test_reports_screen_needs_the_reports_capability(): void {
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$this->expectException( \DczWpDieException::class );
		$this->page()->render();
	}

	public function test_failed_payments_are_split_by_reason(): void {
		foreach ( array( 'gopay_canceled', 'gopay_timeouted', 'gopay_canceled' ) as $reason ) {
			$this->donation(
				array(
					'status'  => DonationStatus::Failed,
					'gateway' => 'gopay',
					'reason'  => $reason,
				)
			);
		}
		$this->donation( array( 'status' => DonationStatus::Failed ) );
		$failed = $this->reports()->build( $this->period( 'month' ), Mode::Live )['failed'];
		$this->assertSame(
			array(
				array( 'failed', 'gopay', 'gopay_canceled', 2 ),
				array( 'failed', 'gopay', 'gopay_timeouted', 1 ),
				array( 'failed', 'stripe', '', 1 ),
			),
			array_map( static fn( array $r ): array => array( $r['status'], $r['gateway'], $r['reason'], $r['count'] ), $failed )
		);
		$section = $this->page()->sections( $this->reports()->build( $this->period( 'month' ), Mode::Live ) )['failed'] ?? null;
		$this->assertNotNull( $section );
		$this->assertSame( 'Reason', $section['header'][2] );
		$this->assertSame( '(not given)', $section['rows'][2][2] );
		$this->assertSame( 'Not paid in time', ReportsPage::reason_label( 'not_paid_in_time' ) );
	}

	public function test_reports_screen_renders_and_escapes(): void {
		$this->fixture();
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_REPORTS => true,
			Capabilities::EXPORT       => true,
		);
		$_GET                   = array(
			'period' => 'month',
			'mode'   => '<script>',
		);
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( '<svg class="dcz-chart"', $html );
		$this->assertStringContainsString( '2 230 Kč', str_replace( "\u{00A0}", ' ', $html ) );
		$this->assertStringContainsString( '(1 donation)', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'valid-nonce:' . ReportsPage::ACTION, $html );
	}
}
