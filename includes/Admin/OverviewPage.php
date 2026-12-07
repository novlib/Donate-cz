<?php
/**
 * Overview (dashboard) screen and the WordPress dashboard widget.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Reports\Period;
use DonateCZ\Repositories\ReportStore;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin dashboard (rendered by the admin app from the REST route
 * admin/dashboard) and the WordPress dashboard widget (spec 5, item 1).
 */
final class OverviewPage {

	/**
	 * Constructor.
	 *
	 * @param ReportStore     $store Aggregates.
	 * @param \Closure(): int $clock Unix time.
	 * @param \DateTimeZone   $zone  Site time zone.
	 * @param Mode            $mode  Current payment mode.
	 * @param AdminShell      $shell Header and app screens.
	 */
	public function __construct(
		private ReportStore $store,
		private \Closure $clock,
		private \DateTimeZone $zone,
		private Mode $mode,
		private AdminShell $shell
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
			$summary        = $this->store->paid_summary( $period->utc_from(), $period->utc_to(), TotalsScope::default_for( $this->mode ) );
			$out[ $preset ] = array(
				'label' => $label,
				'count' => $summary['count'],
				'sum'   => $summary['sum'],
			);
		}
		return $out;
	}

	/**
	 * Renders the screen: the dashboard of the admin app (M11a).
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$this->shell->render_app( 'dashboard', __( 'Dashboard', 'donate-cz' ) );
	}

	/**
	 * Dashboard widget: this month, today and MRR with a link.
	 */
	public function render_widget(): void {
		$periods = $this->periods();
		$month   = Period::from_request( 'month', '', '', ( $this->clock )(), $this->zone );
		$subs    = $this->store->subscriptions( $month->utc_from(), $month->utc_to(), TotalsScope::default_for( $this->mode ) );
		if ( Mode::Test === $this->mode ) {
			echo '<p><strong>' . esc_html__( 'Test mode', 'donate-cz' ) . '</strong></p>';
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( array( 'today', 'month', 'year' ) as $preset ) {
			/* translators: %s: number of donations. */
			echo '<tr><th scope="row">' . esc_html( $periods[ $preset ]['label'] ) . '</th><td>' . esc_html( Money::of( $periods[ $preset ]['sum'] )->format() ) . '</td><td>' . esc_html( sprintf( _n( '%s donation', '%s donations', $periods[ $preset ]['count'], 'donate-cz' ), (string) $periods[ $preset ]['count'] ) ) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'MRR', 'donate-cz' ) . '</th><td>' . esc_html( Money::of( $subs['mrr'] )->format() ) . '</td><td>' . esc_html( ReportsPage::active_text( $subs['active'] ) ) . '</td></tr>';
		echo '</tbody></table><p><a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) ) . '">' . esc_html__( 'Open the dashboard', 'donate-cz' ) . '</a></p>';
	}
}
