<?php
/**
 * REST route of the dashboard.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest\Admin;

use DonateCZ\Admin\Admin;
use DonateCZ\Admin\DonationsPage;
use DonateCZ\Admin\ReportsPage;
use DonateCZ\Admin\SubscriptionsPage;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Repositories\ReportStore;

defined( 'ABSPATH' ) || exit;

/**
 * GET /donate-cz/v1/admin/dashboard: tiles, chart, latest donations and
 * system alerts for a period. Read-only; needs dcz_view_donations and the
 * REST nonce. Amounts are formatted on the server, so the screen shows them
 * exactly like the rest of the plugin.
 */
final class DashboardController {

	public const ROUTE = AdminAuth::PREFIX . '/dashboard';

	/**
	 * Period choices of the screen => Period presets.
	 */
	public const PERIODS = array(
		'7d'     => 'last7',
		'30d'    => 'last30',
		'12m'    => 'last12m',
		'custom' => 'custom',
	);

	public const LATEST = 10;

	/**
	 * Constructor.
	 *
	 * @param Reports                                                          $reports  Cached reports.
	 * @param ReportStore                                                      $store    Queries.
	 * @param \Closure(TotalsScope): list<array<string, mixed>>                $latest    Latest donations (rows of DonationList) in the scope.
	 * @param \Closure(): list<array{type: string, text: string, url: string}> $alerts    System alerts for the user.
	 * @param \Closure(int): string                                            $campaign  Campaign title.
	 * @param \Closure(string): string                                         $date      Local date and time of a UTC datetime.
	 * @param \Closure(): int                                                  $clock     Unix time.
	 * @param \DateTimeZone                                                    $zone      Site time zone.
	 * @param Mode                                                             $mode      Payment mode of the site: only its donations are shown.
	 * @param (\Closure(): array<int, string>)|null                            $campaigns Campaigns of the filter (ID => title).
	 */
	public function __construct(
		private Reports $reports,
		private ReportStore $store,
		private \Closure $latest,
		private \Closure $alerts,
		private \Closure $campaign,
		private \Closure $date,
		private \Closure $clock,
		private \DateTimeZone $zone,
		private Mode $mode,
		private ?\Closure $campaigns = null
	) {
	}

	/**
	 * Hooks the route.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			AdminAuth::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get' ),
				'permission_callback' => AdminAuth::requires( Capabilities::VIEW_DONATIONS ),
				'args'                => array(
					'period'   => array(
						'type'    => 'string',
						'enum'    => array_keys( self::PERIODS ),
						'default' => '30d',
					),
					'from'     => array(
						'type'    => 'string',
						'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
					),
					'to'       => array(
						'type'    => 'string',
						'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
					),
					'campaign' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * The dashboard data.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		$period   = $this->period( $request );
		$choices  = null === $this->campaigns ? array() : ( $this->campaigns )();
		$campaign = absint( $request->get_param( 'campaign' ) );
		// Only a listed campaign filters; anything else means all campaigns.
		$scope    = TotalsScope::for_mode( $this->mode, isset( $choices[ $campaign ] ) ? $campaign : 0 );
		$report   = $this->reports->report( $period, $scope );
		$summary  = self::ints( $report['summary'] ?? array() );
		$previous = self::ints( $report['previous'] ?? array() );
		$subs     = self::ints( $report['subscriptions'] ?? array() );

		$failed = 0;
		foreach ( $this->store->created_statuses( $period->utc_from(), $period->utc_to(), $scope ) as $row ) {
			$failed += DonationStatus::Failed->value === $row['status'] ? $row['count'] : 0;
		}
		$waiting = $this->store->count_status( DonationStatus::Pending->value, $scope ) + $this->store->count_status( DonationStatus::AwaitingTransfer->value, $scope );

		$response = new \WP_REST_Response(
			array(
				'period'    => array(
					'choice' => self::choice( $period->preset ),
					'from'   => $period->label_days()[0],
					'to'     => $period->label_days()[1],
				),
				'test'      => $scope->is_test(),
				// Campaign filter: 0 = all campaigns.
				'campaign'  => $scope->campaign_id,
				'campaigns' => self::campaign_list( $choices ),
				'tiles'     => array(
					'total'     => array(
						'value'  => Money::of( $summary['sum'] ?? 0 )->format(),
						'change' => Reports::change( $summary['sum'] ?? 0, $previous['sum'] ?? 0 ),
					),
					'count'     => array(
						'value'   => (int) ( $summary['count'] ?? 0 ),
						'average' => Money::of( $summary['average'] ?? 0 )->format(),
					),
					'monthly'   => array(
						'value' => (int) ( $subs['active'] ?? 0 ),
						'mrr'   => Money::of( $subs['mrr'] ?? 0 )->format(),
						'url'   => admin_url( 'admin.php?page=' . SubscriptionsPage::SLUG ),
					),
					'attention' => array(
						'waiting' => $waiting,
						'failed'  => $failed,
						'url'     => admin_url( 'admin.php?page=' . DonationsPage::SLUG ),
					),
				),
				'series'    => $this->series( $report['series'] ?? array() ),
				'latest'    => $this->latest( $scope ),
				'alerts'    => ( $this->alerts )(),
				'links'     => array(
					'donations' => admin_url( 'admin.php?page=' . DonationsPage::SLUG ),
					'reports'   => current_user_can( Capabilities::VIEW_REPORTS ) ? admin_url( 'admin.php?page=' . ReportsPage::SLUG ) : '',
					'settings'  => current_user_can( Capabilities::MANAGE_SETTINGS ) ? admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG ) : '',
				),
			)
		);
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/**
	 * Period of the request; unknown values fall back to the last 30 days.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function period( \WP_REST_Request $request ): Period {
		$text   = static fn( string $key ): string => is_string( $request->get_param( $key ) ) ? (string) $request->get_param( $key ) : '';
		$preset = self::PERIODS[ $text( 'period' ) ] ?? 'last30';
		$period = Period::from_request( $preset, $text( 'from' ), $text( 'to' ), ( $this->clock )(), $this->zone );
		// An invalid custom range falls back to the current month in Period; the screen shows 30 days instead.
		return 'custom' === $preset && 'custom' !== $period->preset
			? Period::from_request( 'last30', '', '', ( $this->clock )(), $this->zone )
			: $period;
	}

	/**
	 * Screen choice of a Period preset.
	 *
	 * @param string $preset Preset.
	 */
	private static function choice( string $preset ): string {
		$choice = array_search( $preset, self::PERIODS, true );
		return is_string( $choice ) ? $choice : '30d';
	}

	/**
	 * Chart points with axis labels and formatted amounts.
	 *
	 * @param mixed $series Series of the report.
	 * @return array{unit: string, points: list<array{key: string, label: string, sum: int, count: int, amount: string}>}
	 */
	private function series( mixed $series ): array {
		$points = array();
		$raw    = is_array( $series ) && isset( $series['points'] ) && is_array( $series['points'] ) ? $series['points'] : array();
		foreach ( $raw as $point ) {
			if ( ! is_array( $point ) ) {
				continue;
			}
			$key      = (string) ( $point['key'] ?? '' );
			$sum      = (int) ( $point['sum'] ?? 0 );
			$points[] = array(
				'key'    => $key,
				'label'  => ReportsPage::short_date( $key ),
				'sum'    => $sum,
				'count'  => (int) ( $point['count'] ?? 0 ),
				'amount' => Money::of( $sum )->format(),
			);
		}
		return array(
			'unit'   => is_array( $series ) && 'month' === ( $series['unit'] ?? '' ) ? 'month' : 'day',
			'points' => $points,
		);
	}

	/**
	 * Latest donations as plain values.
	 *
	 * @param TotalsScope $scope Which donations are shown.
	 * @return list<array{id: int, date: string, donor: string, campaign: string, amount: string, status: string, status_label: string, method: string, url: string, test: bool}>
	 */
	private function latest( TotalsScope $scope ): array {
		$out = array();
		foreach ( array_slice( ( $this->latest )( $scope ), 0, self::LATEST ) as $row ) {
			$status = DonationStatus::tryFrom( (string) ( $row['status'] ?? '' ) );
			$name   = '1' === (string) ( $row['is_anonymous'] ?? '0' )
				? __( 'Anonymous donor', 'donate-cz' )
				: trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			$method = (string) ( $row['gateway_method'] ?? '' );
			$id     = (int) ( $row['id'] ?? 0 );
			$out[]  = array(
				'id'           => $id,
				'date'         => ( $this->date )( (string) ( $row['created_at'] ?? '' ) ),
				'donor'        => '' === $name ? '—' : $name,
				'campaign'     => ( $this->campaign )( (int) ( $row['campaign_id'] ?? 0 ) ),
				'amount'       => Money::of( (int) ( $row['amount'] ?? 0 ) + (int) ( $row['fee_covered_amount'] ?? 0 ), (string) ( $row['currency'] ?? Money::DEFAULT_CURRENCY ) )->format(),
				'status'       => null === $status ? 'unknown' : $status->value,
				'status_label' => null === $status ? (string) ( $row['status'] ?? '' ) : $status->label(),
				'method'       => '' === $method ? (string) ( $row['gateway'] ?? '' ) : PaymentMethod::label( $method ),
				'url'          => DonationsPage::detail_url( $id ),
				'test'         => Mode::Test->value === (string) ( $row['mode'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Campaign filter choices in order.
	 *
	 * @param array<int, string> $choices Post ID => title.
	 * @return list<array{id: int, title: string}>
	 */
	private static function campaign_list( array $choices ): array {
		$out = array();
		foreach ( $choices as $id => $title ) {
			$out[] = array(
				'id'    => (int) $id,
				'title' => '' === $title ? '#' . $id : $title,
			);
		}
		return $out;
	}

	/**
	 * Integer values of a summary array.
	 *
	 * @param mixed $values Values.
	 * @return array<string, int>
	 */
	private static function ints( mixed $values ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $key => $value ) {
			if ( is_numeric( $value ) ) {
				$out[ (string) $key ] = (int) $value;
			}
		}
		return $out;
	}
}
