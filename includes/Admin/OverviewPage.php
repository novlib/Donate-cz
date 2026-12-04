<?php
/**
 * Overview (dashboard) screen and the WordPress dashboard widget.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Reports\SvgChart;
use DonateCZ\Repositories\ReportStore;

defined( 'ABSPATH' ) || exit;

/**
 * Income today, this week, month and year, active monthly donations and
 * MRR, top campaigns, the latest donations, transfers waiting for payment,
 * unmatched bank movements and warnings (spec 5, item 1).
 */
final class OverviewPage {

	/**
	 * Constructor.
	 *
	 * @param ReportStore                                              $store     Aggregates.
	 * @param \Closure(): list<array<string, string|null>>             $latest    Latest donations (list rows).
	 * @param \Closure(): int                                          $unmatched Unmatched bank movements.
	 * @param \Closure(): list<array{0: string, 1: string, 2: string}> $warnings Warnings: type, text, URL ('' = none).
	 * @param \Closure(int): string                                    $campaign  Campaign title by ID.
	 * @param \Closure(string): string                                 $date      UTC datetime → local text.
	 * @param \Closure(): int                                          $clock     Unix time.
	 * @param \DateTimeZone                                            $zone      Site time zone.
	 * @param Mode                                                     $mode      Current payment mode.
	 */
	public function __construct(
		private ReportStore $store,
		private \Closure $latest,
		private \Closure $unmatched,
		private \Closure $warnings,
		private \Closure $campaign,
		private \Closure $date,
		private \Closure $clock,
		private \DateTimeZone $zone,
		private Mode $mode
	) {
	}

	/**
	 * Hooks the dashboard widget when it is switched on.
	 *
	 * @param bool $widget Setting "dashboard_widget".
	 */
	public function register( bool $widget ): void {
		if ( $widget ) {
			add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
		}
	}

	/**
	 * Adds the widget for users who may see reports.
	 */
	public function add_widget(): void {
		if ( current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_add_dashboard_widget( 'dcz_dashboard', __( 'Donations', 'donate-cz' ), array( $this, 'render_widget' ) );
		}
	}

	/**
	 * Income of the four standard periods.
	 *
	 * @return array<string, array{label: string, count: int, sum: int}>
	 */
	public function periods(): array {
		$labels = array(
			'today' => __( 'Today', 'donate-cz' ),
			'week'  => __( 'This week', 'donate-cz' ),
			'month' => __( 'This month', 'donate-cz' ),
			'year'  => __( 'This year', 'donate-cz' ),
		);
		$out    = array();
		foreach ( $labels as $preset => $label ) {
			$period         = Period::from_request( $preset, '', '', ( $this->clock )(), $this->zone );
			$summary        = $this->store->paid_summary( $period->utc_from(), $period->utc_to(), $this->mode );
			$out[ $preset ] = array(
				'label' => $label,
				'count' => $summary['count'],
				'sum'   => $summary['sum'],
			);
		}
		return $out;
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<style>' . SvgChart::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static CSS.
		echo '<div class="wrap dcz-viz"><h1>' . esc_html__( 'Donate CZ', 'donate-cz' ) . '</h1>';
		if ( Mode::Test === $this->mode ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Test mode is on. No real payments are processed. The figures below are test donations.', 'donate-cz' ) . '</p></div>';
		}
		foreach ( ( $this->warnings )() as [ $type, $text, $url ] ) {
			echo '<div class="notice notice-' . esc_attr( in_array( $type, array( 'warning', 'error', 'info' ), true ) ? $type : 'warning' ) . ' inline"><p>' . esc_html( $text );
			if ( '' !== $url ) {
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'donate-cz' ) . '</a>';
			}
			echo '</p></div>';
		}

		$month  = Period::from_request( 'month', '', '', ( $this->clock )(), $this->zone );
		$period = $this->periods();
		$sum    = $this->store->paid_summary( $month->utc_from(), $month->utc_to(), $this->mode );
		$subs   = $this->store->subscriptions( $month->utc_from(), $month->utc_to(), $this->mode );

		echo '<div class="dcz-kpis">';
		foreach ( $period as $row ) {
			/* translators: %s: number of donations. */
			$this->tile( $row['label'], Money::of( $row['sum'] )->format(), sprintf( _n( '%s donation', '%s donations', $row['count'], 'donate-cz' ), (string) $row['count'] ) );
		}
		$this->tile( __( 'Average donation this month', 'donate-cz' ), Money::of( Reports::average( $sum['sum'], $sum['count'] ) )->format(), '' );
		$this->tile( __( 'MRR (monthly recurring income)', 'donate-cz' ), Money::of( $subs['mrr'] )->format(), ReportsPage::active_text( $subs['active'] ) );
		$this->tile( __( 'Transfers waiting for payment', 'donate-cz' ), (string) $this->store->count_status( DonationStatus::AwaitingTransfer->value, $this->mode ), '' );
		$this->tile( __( 'Unmatched bank movements', 'donate-cz' ), (string) ( $this->unmatched )(), '' );
		echo '</div>';

		echo '<div class="dcz-report-grid"><div><h2>' . esc_html__( 'Top campaigns this month', 'donate-cz' ) . '</h2>';
		$top = $this->store->breakdown( 'campaign', $month->utc_from(), $month->utc_to(), $this->mode, 5 );
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Campaign', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Donations', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Total', 'donate-cz' ) . '</th></tr></thead><tbody>';
		if ( array() === $top ) {
			echo '<tr><td colspan="3">' . esc_html__( 'No donations this month yet.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $top as $row ) {
			$title = ( $this->campaign )( (int) $row['key'] );
			echo '<tr><td>' . esc_html( '' === $title ? __( '(none)', 'donate-cz' ) : $title ) . '</td><td>' . esc_html( (string) $row['count'] ) . '</td><td>' . esc_html( Money::of( $row['sum'] )->format() ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<div><h2>' . esc_html__( 'Latest donations', 'donate-cz' ) . '</h2><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Date', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Donor', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Status', 'donate-cz' ) . '</th></tr></thead><tbody>';
		$latest = ( $this->latest )();
		if ( array() === $latest ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No donations yet.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $latest as $row ) {
			$status = DonationStatus::tryFrom( (string) $row['status'] );
			$name   = '1' === (string) $row['is_anonymous'] ? __( 'Anonymous donor', 'donate-cz' ) : trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
			echo '<tr><td><a href="' . esc_url( DonationsPage::detail_url( (int) $row['id'] ) ) . '">' . esc_html( ( $this->date )( (string) $row['created_at'] ) ) . '</a></td>';
			echo '<td>' . esc_html( '' === $name ? '—' : $name ) . '</td><td>' . esc_html( Money::of( (int) $row['amount'] + (int) $row['fee_covered_amount'], (string) $row['currency'] )->format() ) . '</td>';
			echo '<td>' . esc_html( null === $status ? (string) $row['status'] : $status->label() ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';

		echo '<p>';
		if ( current_user_can( Capabilities::VIEW_REPORTS ) ) {
			echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . ReportsPage::SLUG ) ) . '">' . esc_html__( 'Reports', 'donate-cz' ) . '</a> ';
		}
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . DonationsPage::SLUG ) ) . '">' . esc_html__( 'All donations', 'donate-cz' ) . '</a>';
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG ) ) . '">' . esc_html__( 'Settings', 'donate-cz' ) . '</a>';
			echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG ) ) . '">' . esc_html__( 'System status', 'donate-cz' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Dashboard widget: this month, today and MRR with a link.
	 */
	public function render_widget(): void {
		$periods = $this->periods();
		$month   = Period::from_request( 'month', '', '', ( $this->clock )(), $this->zone );
		$subs    = $this->store->subscriptions( $month->utc_from(), $month->utc_to(), $this->mode );
		if ( Mode::Test === $this->mode ) {
			echo '<p><strong>' . esc_html__( 'Test mode', 'donate-cz' ) . '</strong></p>';
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( array( 'today', 'month', 'year' ) as $preset ) {
			/* translators: %s: number of donations. */
			echo '<tr><th scope="row">' . esc_html( $periods[ $preset ]['label'] ) . '</th><td>' . esc_html( Money::of( $periods[ $preset ]['sum'] )->format() ) . '</td><td>' . esc_html( sprintf( _n( '%s donation', '%s donations', $periods[ $preset ]['count'], 'donate-cz' ), (string) $periods[ $preset ]['count'] ) ) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'MRR', 'donate-cz' ) . '</th><td>' . esc_html( Money::of( $subs['mrr'] )->format() ) . '</td><td>' . esc_html( ReportsPage::active_text( $subs['active'] ) ) . '</td></tr>';
		echo '</tbody></table><p><a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) ) . '">' . esc_html__( 'Open the overview', 'donate-cz' ) . '</a></p>';
	}

	/**
	 * A key figure tile.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $note  Note.
	 */
	private function tile( string $label, string $value, string $note ): void {
		echo '<div class="dcz-kpi"><p class="dcz-kpi-label">' . esc_html( $label ) . '</p><p class="dcz-kpi-value">' . esc_html( $value ) . '</p>'
			. ( '' === $note ? '' : '<p class="dcz-kpi-change">' . esc_html( $note ) . '</p>' ) . '</div>';
	}
}
