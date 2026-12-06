<?php
/**
 * Reports screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Reports\SvgChart;

defined( 'ABSPATH' ) || exit;

/**
 * Period filter, key figures with the change against the previous period,
 * income over time, breakdowns and a CSV export of every table (spec 11).
 * Needs dcz_view_reports; the export also dcz_export and a nonce.
 */
final class ReportsPage {

	public const SLUG   = 'donate-cz-reports';
	public const ACTION = 'dcz_report_export';

	/**
	 * Constructor.
	 *
	 * @param Reports                          $reports  Figures.
	 * @param \Closure(string, string): string $label    Label of a value (campaign, page or donor ID; '' = unknown).
	 * @param \Closure(): int                  $clock    Unix time.
	 * @param \DateTimeZone                    $zone     Site time zone.
	 * @param Mode                             $mode     Current payment mode (default filter).
	 * @param AuditLog                         $audit    Audit log.
	 */
	public function __construct(
		private Reports $reports,
		private \Closure $label,
		private \Closure $clock,
		private \DateTimeZone $zone,
		private Mode $mode,
		private AuditLog $audit
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_export' ) );
	}

	/**
	 * Validated filters.
	 *
	 * @param array<mixed> $input Query or form fields.
	 * @return array{period: Period, scope: TotalsScope, preset: string, from: string, to: string}
	 */
	public function filters( array $input ): array {
		$get           = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? substr( $input[ $key ], 0, 20 ) : '';
		$preset        = in_array( $get( 'period' ), Period::PRESETS, true ) ? $get( 'period' ) : 'month';
		$period        = Period::from_request( $preset, $get( 'from' ), $get( 'to' ), ( $this->clock )(), $this->zone );
		$scope         = TotalsScope::from_input( $get( TotalsScope::QUERY_ARG ), $this->mode );
		[ $from, $to ] = $period->label_days();
		return array(
			'period' => $period,
			'scope'  => $scope,
			'preset' => $period->preset,
			'from'   => $from,
			'to'     => $to,
		);
	}

	/**
	 * Table sections shared by the screen and the CSV export.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return array<string, array{title: string, header: list<string>, rows: list<list<string>>, amounts: list<int>}>
	 */
	public function sections( array $report ): array {
		$money      = static fn( int $halere ): string => Money::of( $halere )->format();
		$sections   = array();
		$titles     = array(
			'campaign'     => __( 'Income by campaign', 'donate-cz' ),
			'gateway'      => __( 'Income by payment gateway', 'donate-cz' ),
			'method'       => __( 'Income by payment method', 'donate-cz' ),
			'page'         => __( 'Income by source page', 'donate-cz' ),
			'utm_source'   => __( 'Income by UTM source', 'donate-cz' ),
			'utm_campaign' => __( 'Income by UTM campaign', 'donate-cz' ),
		);
		$breakdowns = is_array( $report['breakdowns'] ?? null ) ? $report['breakdowns'] : array();
		foreach ( $titles as $dimension => $title ) {
			$rows    = array();
			$amounts = array();
			foreach ( is_array( $breakdowns[ $dimension ] ?? null ) ? $breakdowns[ $dimension ] : array() as $row ) {
				$rows[]    = array( $this->name( $dimension, (string) $row['key'] ), (string) $row['count'], $money( (int) $row['sum'] ) );
				$amounts[] = (int) $row['sum'];
			}
			$sections[ $dimension ] = array(
				'title'   => $title,
				'header'  => array( __( 'Value', 'donate-cz' ), __( 'Donations', 'donate-cz' ), __( 'Total', 'donate-cz' ) ),
				'rows'    => $rows,
				'amounts' => $amounts,
			);
		}

		$rows    = array();
		$amounts = array();
		foreach ( is_array( $report['top_donors'] ?? null ) ? $report['top_donors'] : array() as $row ) {
			$rows[]    = array( $this->name( 'donor', (string) $row['donor_id'] ), (string) $row['count'], $money( (int) $row['sum'] ) );
			$amounts[] = (int) $row['sum'];
		}
		$sections['top_donors'] = array(
			'title'   => __( 'Top donors', 'donate-cz' ),
			'header'  => array( __( 'Donor', 'donate-cz' ), __( 'Donations', 'donate-cz' ), __( 'Total', 'donate-cz' ) ),
			'rows'    => $rows,
			'amounts' => $amounts,
		);

		$rows = array();
		foreach ( is_array( $report['failed'] ?? null ) ? $report['failed'] : array() as $row ) {
			$status = DonationStatus::tryFrom( (string) $row['status'] );
			$rows[] = array( null === $status ? (string) $row['status'] : $status->label(), $this->name( 'gateway', (string) $row['gateway'] ), self::reason_label( (string) ( $row['reason'] ?? '' ) ), (string) $row['count'] );
		}
		$sections['failed'] = array(
			'title'   => __( 'Unsuccessful payments by cause', 'donate-cz' ),
			'header'  => array( __( 'Status', 'donate-cz' ), __( 'Gateway', 'donate-cz' ), __( 'Reason', 'donate-cz' ), __( 'Donations', 'donate-cz' ) ),
			'rows'    => $rows,
			'amounts' => array(),
		);

		$rows    = array();
		$amounts = array();
		$series  = is_array( $report['series']['points'] ?? null ) ? $report['series']['points'] : array();
		foreach ( $series as $point ) {
			$rows[]    = array( (string) $point['key'], (string) $point['count'], $money( (int) $point['sum'] ) );
			$amounts[] = (int) $point['sum'];
		}
		$sections['series'] = array(
			'title'   => __( 'Income over time', 'donate-cz' ),
			'header'  => array( __( 'Date', 'donate-cz' ), __( 'Donations', 'donate-cz' ), __( 'Total', 'donate-cz' ) ),
			'rows'    => $rows,
			'amounts' => $amounts,
		);
		return $sections;
	}

	/**
	 * Label of a failure code: the plugin's own codes in words, gateway
	 * codes as they are.
	 *
	 * @param string $code Failure code.
	 */
	public static function reason_label( string $code ): string {
		return match ( $code ) {
			''                                => __( '(not given)', 'donate-cz' ),
			FailureReason::NOT_STARTED        => __( 'The gateway refused to start the payment', 'donate-cz' ),
			FailureReason::NOT_PAID_IN_TIME   => __( 'Not paid in time', 'donate-cz' ),
			default                           => $code,
		};
	}

	/**
	 * Display name of a dimension value.
	 *
	 * @param string $dimension campaign, page, donor, method, gateway or utm_*.
	 * @param string $key       Raw key.
	 */
	private function name( string $dimension, string $key ): string {
		if ( '' === $key || ( '0' === $key && in_array( $dimension, array( 'campaign', 'page' ), true ) ) ) {
			return __( '(none)', 'donate-cz' );
		}
		if ( 'method' === $dimension ) {
			return PaymentMethod::label( $key );
		}
		$label = ( $this->label )( $dimension, $key );
		return '' === $label ? ( in_array( $dimension, array( 'campaign', 'page', 'donor' ), true ) ? '#' . $key : $key ) : $label;
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_REPORTS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters, validated by filters().
		$filters = $this->filters( wp_unslash( $_GET ) );
		$report  = $this->reports->report( $filters['period'], $filters['scope'] );

		echo '<style>' . SvgChart::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static CSS.
		echo '<div class="wrap dcz-viz"><h1>' . esc_html__( 'Reports', 'donate-cz' ) . '</h1>';
		$this->render_filters( $filters );
		if ( $filters['scope']->include_test ) {
			echo '<div class="notice notice-warning inline"><p><span class="dcz-badge">' . esc_html_x( 'Test', 'badge of a test donation', 'donate-cz' ) . '</span> ' . esc_html(
				sprintf(
					/* translators: %d: number of test donations. */
					_n( 'The figures include test donations (%d in this period).', 'The figures include test donations (%d in this period).', (int) ( $report['summary']['test_count'] ?? 0 ), 'donate-cz' ),
					(int) ( $report['summary']['test_count'] ?? 0 )
				)
			) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'Paid donations in CZK by payment date. Refunds are subtracted from the donation in the period it was paid, not in the period of the refund; fully refunded donations are not counted. Covered fees are included.', 'donate-cz' ) . '</p>';
		echo self::kpis( $report ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in kpis().

		$sections = $this->sections( $report );
		$series   = $sections['series'];
		echo '<h2>' . esc_html( $series['title'] ) . '</h2>';
		$points = array();
		foreach ( $series['rows'] as $i => $row ) {
			$points[] = array(
				'label' => self::short_date( $row[0] ),
				'value' => $series['amounts'][ $i ],
				'title' => $row[0] . ': ' . $row[2] . ' (' . self::donations_text( (int) $row[1] ) . ')',
			);
		}
		echo SvgChart::columns( $points, static fn( int $v ): string => Money::of( $v )->format(), $series['title'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in SvgChart.
		echo '<details><summary>' . esc_html__( 'Show as a table', 'donate-cz' ) . '</summary>';
		$this->table( $series );
		echo '</details>';
		$this->export_button( 'series', $filters );

		echo '<div class="dcz-report-grid">';
		foreach ( $sections as $key => $section ) {
			if ( 'series' === $key ) {
				continue;
			}
			echo '<div><h2>' . esc_html( $section['title'] ) . '</h2>';
			$this->table( $section );
			$this->export_button( $key, $filters );
			echo '</div>';
		}
		echo '</div></div>';
	}

	/**
	 * Key figure tiles.
	 *
	 * @param array<string, mixed> $report Report.
	 */
	public static function kpis( array $report ): string {
		$s     = is_array( $report['summary'] ?? null ) ? $report['summary'] : array();
		$p     = is_array( $report['previous'] ?? null ) ? $report['previous'] : array();
		$subs  = is_array( $report['subscriptions'] ?? null ) ? $report['subscriptions'] : array();
		$don   = is_array( $report['donors'] ?? null ) ? $report['donors'] : array();
		$life  = is_array( $report['lifetime'] ?? null ) ? $report['lifetime'] : array();
		$fun   = is_array( $report['funnel'] ?? null ) ? $report['funnel'] : array();
		$money = static fn( mixed $v ): string => Money::of( (int) $v )->format();
		$tiles = array(
			array( __( 'Income', 'donate-cz' ), $money( $s['sum'] ?? 0 ), self::change_text( (int) ( $s['sum'] ?? 0 ), (int) ( $p['sum'] ?? 0 ) ) ),
			array( __( 'Donations', 'donate-cz' ), (string) (int) ( $s['count'] ?? 0 ), self::change_text( (int) ( $s['count'] ?? 0 ), (int) ( $p['count'] ?? 0 ) ) ),
			array( __( 'Average donation', 'donate-cz' ), $money( $s['average'] ?? 0 ), self::change_text( (int) ( $s['average'] ?? 0 ), (int) ( $p['average'] ?? 0 ) ) ),
			array( __( 'Median donation', 'donate-cz' ), $money( $s['median'] ?? 0 ), '' ),
			array( __( 'One-time income', 'donate-cz' ), $money( $s['one_time_sum'] ?? 0 ), self::donations_text( (int) ( $s['one_time_count'] ?? 0 ) ) ),
			array( __( 'Recurring income', 'donate-cz' ), $money( $s['recurring_sum'] ?? 0 ), self::donations_text( (int) ( $s['recurring_count'] ?? 0 ) ) ),
			array( __( 'MRR (monthly recurring income)', 'donate-cz' ), $money( $subs['mrr'] ?? 0 ), self::active_text( (int) ( $subs['active'] ?? 0 ) ) ),
			/* translators: 1: new, 2: cancelled monthly donations. */
			array( __( 'Churn of monthly donations', 'donate-cz' ), null === ( $subs['churn'] ?? null ) ? '—' : self::percent( (float) $subs['churn'] ), sprintf( __( '%1$s new, %2$s cancelled', 'donate-cz' ), (string) (int) ( $subs['new'] ?? 0 ), (string) (int) ( $subs['cancelled'] ?? 0 ) ) ),
			/* translators: 1: paid, 2: started donations. */
			array( __( 'Form completion', 'donate-cz' ), null === ( $fun['rate'] ?? null ) ? '—' : self::percent( (float) $fun['rate'] ), sprintf( __( '%1$s paid of %2$s started', 'donate-cz' ), (string) (int) ( $fun['paid'] ?? 0 ), (string) (int) ( $fun['started'] ?? 0 ) ) ),
			/* translators: %s: amount. */
			array( __( 'New donors', 'donate-cz' ), (string) (int) ( $don['new_donors'] ?? 0 ), sprintf( __( 'gave %s', 'donate-cz' ), $money( $don['new_sum'] ?? 0 ) ) ),
			/* translators: %s: amount. */
			array( __( 'Returning donors', 'donate-cz' ), (string) (int) ( $don['returning_donors'] ?? 0 ), sprintf( __( 'gave %s', 'donate-cz' ), $money( $don['returning_sum'] ?? 0 ) ) ),
			/* translators: %s: number of donors. */
			array( __( 'Average lifetime value', 'donate-cz' ), $money( $life['average'] ?? 0 ), sprintf( _n( 'all time, %s donor', 'all time, %s donors', (int) ( $life['donors'] ?? 0 ), 'donate-cz' ), (string) (int) ( $life['donors'] ?? 0 ) ) ),
		);
		$html = '<div class="dcz-kpis">';
		foreach ( $tiles as [ $label, $value, $note ] ) {
			$html .= '<div class="dcz-kpi"><p class="dcz-kpi-label">' . esc_html( $label ) . '</p><p class="dcz-kpi-value">' . esc_html( $value ) . '</p>'
				. ( '' === $note ? '' : '<p class="dcz-kpi-change">' . esc_html( $note ) . '</p>' ) . '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * "3 donations" with the right plural.
	 *
	 * @param int $count Count.
	 */
	public static function donations_text( int $count ): string {
		/* translators: %s: number of donations. */
		return sprintf( _n( '%s donation', '%s donations', $count, 'donate-cz' ), (string) $count );
	}

	/**
	 * "2 active monthly donations" with the right plural.
	 *
	 * @param int $count Count.
	 */
	public static function active_text( int $count ): string {
		/* translators: %s: number of monthly donations. */
		return sprintf( _n( '%s active monthly donation', '%s active monthly donations', $count, 'donate-cz' ), (string) $count );
	}

	/**
	 * "+12,5 % vs previous period".
	 *
	 * @param int $now    Current.
	 * @param int $before Previous.
	 */
	public static function change_text( int $now, int $before ): string {
		$change = Reports::change( $now, $before );
		if ( null === $change ) {
			return __( 'no data in the previous period', 'donate-cz' );
		}
		/* translators: %s: signed percentage. */
		return sprintf( __( '%s vs previous period', 'donate-cz' ), ( $change > 0 ? '+' : ( $change < 0 ? '−' : '' ) ) . self::percent( abs( $change ) ) );
	}

	/**
	 * Czech percentage ("12,5 %").
	 *
	 * @param float $value Value.
	 */
	public static function percent( float $value ): string {
		return str_replace( '.', ',', rtrim( rtrim( number_format( $value, 1, '.', '' ), '0' ), '.' ) ) . "\u{00A0}%";
	}

	/**
	 * Axis label of a bucket ("15. 1." or "1/2027").
	 *
	 * @param string $key Y-m-d or Y-m.
	 */
	public static function short_date( string $key ): string {
		$parts = explode( '-', $key );
		return 3 === count( $parts ) ? (int) $parts[2] . '. ' . (int) $parts[1] . '.' : (int) ( $parts[1] ?? 0 ) . '/' . $parts[0];
	}

	/**
	 * Filter form.
	 *
	 * @param array{period: Period, scope: TotalsScope, preset: string, from: string, to: string} $filters Filters.
	 */
	private function render_filters( array $filters ): void {
		$presets = array(
			'today'  => __( 'Today', 'donate-cz' ),
			'week'   => __( 'This week', 'donate-cz' ),
			'month'  => __( 'This month', 'donate-cz' ),
			'last30' => __( 'Last 30 days', 'donate-cz' ),
			'year'   => __( 'This year', 'donate-cz' ),
			'custom' => __( 'Custom range', 'donate-cz' ),
		);
		echo '<form method="get" class="dcz-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p>';
		echo '<label for="dcz-period">' . esc_html__( 'Period', 'donate-cz' ) . '</label> <select id="dcz-period" name="period">';
		foreach ( $presets as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $filters['preset'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <label for="dcz-from">' . esc_html__( 'From', 'donate-cz' ) . '</label> <input type="date" id="dcz-from" name="from" value="' . esc_attr( $filters['from'] ) . '">';
		echo ' <label for="dcz-to">' . esc_html__( 'To', 'donate-cz' ) . '</label> <input type="date" id="dcz-to" name="to" value="' . esc_attr( $filters['to'] ) . '">';
		// The hidden 0 is sent when the box is not ticked (the last value wins).
		echo ' <input type="hidden" name="' . esc_attr( TotalsScope::QUERY_ARG ) . '" value="0"><label for="dcz-include-test"><input type="checkbox" id="dcz-include-test" name="' . esc_attr( TotalsScope::QUERY_ARG ) . '" value="1"' . checked( $filters['scope']->include_test, true, false ) . '> ' . esc_html__( 'Include test donations', 'donate-cz' ) . '</label> ';
		submit_button( __( 'Show', 'donate-cz' ), '', '', false );
		echo '</p><p class="description">' . esc_html( sprintf( /* translators: 1: first day, 2: last day, 3: first day, 4: last day. */ __( 'Period %1$s – %2$s, compared with %3$s – %4$s. Custom dates apply when "Custom range" is selected.', 'donate-cz' ), $filters['from'], $filters['to'], ...$filters['period']->previous()->label_days() ) ) . '</p></form>';
	}

	/**
	 * A table.
	 *
	 * @param array{title: string, header: list<string>, rows: list<list<string>>, amounts: list<int>} $section Section.
	 */
	private function table( array $section ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $section['header'] as $cell ) {
			echo '<th scope="col">' . esc_html( $cell ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( array() === $section['rows'] ) {
			echo '<tr><td colspan="' . count( $section['header'] ) . '">' . esc_html__( 'No data in this period.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $section['rows'] as $row ) {
			echo '<tr>';
			foreach ( $row as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * CSV button of a section.
	 *
	 * @param string                                                                              $section Section key.
	 * @param array{period: Period, scope: TotalsScope, preset: string, from: string, to: string} $filters Filters.
	 */
	private function export_button( string $section, array $filters ): void {
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		foreach ( array(
			'preset' => 'period',
			'from'   => 'from',
			'to'     => 'to',
		) as $key => $name ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $filters[ $key ] ) . '">';
		}
		echo '<input type="hidden" name="' . esc_attr( TotalsScope::QUERY_ARG ) . '" value="' . ( $filters['scope']->include_test ? '1' : '0' ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="button button-small">' . esc_html__( 'Export CSV', 'donate-cz' ) . '</button></form>';
	}

	/**
	 * Streams the CSV of one section.
	 */
	public function handle_export(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::VIEW_REPORTS ) || ! current_user_can( Capabilities::EXPORT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$input   = wp_unslash( $_POST );
		$section = is_string( $input['section'] ?? null ) ? $input['section'] : '';
		$csv     = $this->csv( $section, $input );
		if ( null === $csv ) {
			wp_die( esc_html__( 'Unknown report.', 'donate-cz' ), '', array( 'response' => 400 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . CsvWriter::file_name( 'donate-cz-report-' . $section, gmdate( 'Y-m-d' ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body, cells are quoted by CsvWriter.
		exit;
	}

	/**
	 * CSV of a section (null for an unknown section). Amounts are plain
	 * decimal numbers so Excel can sum them.
	 *
	 * @param string       $section Section key.
	 * @param array<mixed> $input   Filter fields.
	 */
	public function csv( string $section, array $input ): ?string {
		$filters  = $this->filters( $input );
		$sections = $this->sections( $this->reports->report( $filters['period'], $filters['scope'] ) );
		if ( ! isset( $sections[ $section ] ) ) {
			return null;
		}
		$data = $sections[ $section ];
		$test = $filters['scope']->include_test ? ' (' . __( 'including test donations', 'donate-cz' ) . ')' : '';
		$csv  = CsvWriter::BOM . CsvWriter::line( array( $data['title'] . ' ' . $filters['from'] . ' – ' . $filters['to'] . $test ) ) . CsvWriter::line( $data['header'] );
		foreach ( $data['rows'] as $i => $row ) {
			if ( isset( $data['amounts'][ $i ] ) ) {
				$row[ count( $row ) - 1 ] = CsvWriter::amount( $data['amounts'][ $i ] );
			}
			$csv .= CsvWriter::line( $row );
		}
		$this->audit->record(
			'export.csv',
			'export',
			'report_' . $section,
			array(
				'rows'   => count( $data['rows'] ),
				'period' => $filters['from'] . '/' . $filters['to'],
				'scope'  => $filters['scope']->key(),
			)
		);
		return $csv;
	}
}
