<?php
/**
 * Dashboard REST route of the administration (M11a).
 *
 * Threat model rows (spec 23.1): privilege escalation and CSRF (the route
 * needs the capability and the REST nonce), information disclosure (only
 * the current payment mode, plain values that the screen renders as text).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Rest\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Reports\Reports;
use DonateCZ\Rest\Admin\AdminAuth;
use DonateCZ\Rest\Admin\DashboardController;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\MemoryDonationStore;
use DonateCZ\Tests\Support\MemoryReportStore;
use DonateCZ\Tests\Support\WpTestCase;

final class DashboardControllerTest extends WpTestCase {

	/**
	 * Monday 15 March 2027, 12:00 in Prague.
	 */
	private const NOW = 1_805_108_400;

	private MemoryDonationStore $store;

	protected function setUp(): void {
		parent::setUp();
		$this->store = new MemoryDonationStore();
	}

	/**
	 * @param array<string, mixed> $set Fields.
	 */
	private function donation( array $set ): void {
		$d                     = new Donation( Money::of( (int) ( $set['amount'] ?? 10000 ) ) );
		$d->public_id          = 'p-' . bin2hex( random_bytes( 5 ) );
		$d->campaign_id        = 1;
		$d->donor_id           = (int) ( $set['donor'] ?? 1 );
		$d->status             = $set['status'] ?? DonationStatus::Paid;
		$d->type               = DonationType::OneTime;
		$d->mode               = $set['mode'] ?? Mode::Live;
		$d->gateway            = 'gopay';
		$d->gateway_method     = 'card';
		$d->fee_covered_amount = (int) ( $set['fee'] ?? 0 );
		$d->created_at         = (string) $set['at'];
		$d->paid_at            = DonationStatus::Paid === $d->status ? (string) $set['at'] : null;
		$this->store->insert_donation( $d );
	}

	/**
	 * @param Mode                                                 $mode   Mode.
	 * @param list<array<string, mixed>>                           $latest Latest rows.
	 * @param list<array{type: string, text: string, url: string}> $alerts Alerts.
	 */
	private function controller( Mode $mode = Mode::Live, array $latest = array(), array $alerts = array() ): DashboardController {
		$reports = new MemoryReportStore( $this->store );
		return new DashboardController(
			new Reports( $reports, new ArrayOptionStore() ),
			$reports,
			static fn(): array => $latest,
			static fn(): array => $alerts,
			static fn( int $id ): string => 1 === $id ? 'Kampaň <i>1</i>' : '',
			static fn( string $utc ): string => 'local ' . $utc,
			static fn(): int => self::NOW,
			new \DateTimeZone( 'Europe/Prague' ),
			$mode
		);
	}

	/**
	 * @param DashboardController   $controller Controller.
	 * @param array<string, string> $params     Query.
	 * @return array<string, mixed>
	 */
	private function get( DashboardController $controller, array $params ): array {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/dashboard' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = $controller->get( $request );
		$this->assertSame( 'no-store, max-age=0', $response->get_headers()['Cache-Control'] ?? '' );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	private function request_with_nonce( ?string $nonce ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/dashboard' );
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		return $request;
	}

	public function test_route_needs_a_user_with_the_capability_and_the_rest_nonce(): void {
		$this->controller()->register_routes();
		$route = \DczWpState::$rest_routes['donate-cz/v1/admin/dashboard'] ?? null;
		$this->assertIsArray( $route );
		$this->assertSame( 'GET', $route['methods'] );
		$check = $route['permission_callback'];
		$this->assertInstanceOf( \Closure::class, $check );
		$valid = \DczWpState::$valid_nonce . ':wp_rest';

		\DczWpState::$user_id   = 1;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$this->assertTrue( $check( $this->request_with_nonce( $valid ) ) );
		$this->assertFalse( $check( $this->request_with_nonce( null ) ), 'No nonce (application password, other site).' );
		$this->assertFalse( $check( $this->request_with_nonce( '' ) ) );
		$this->assertFalse( $check( $this->request_with_nonce( 'forged' ) ) );
		$this->assertFalse( $check( $this->request_with_nonce( \DczWpState::$valid_nonce . ':dcz_other' ) ), 'A nonce of another action.' );

		\DczWpState::$user_caps = array(
			'read'       => true,
			'edit_posts' => true,
		);
		$this->assertFalse( $check( $this->request_with_nonce( $valid ) ), 'Editor without plugin capabilities.' );

		\DczWpState::$user_id   = 0;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$this->assertFalse( $check( $this->request_with_nonce( $valid ) ), 'Logged out.' );

		$this->assertSame( '/admin', AdminAuth::PREFIX );
		$this->assertStringStartsWith( AdminAuth::PREFIX . '/', DashboardController::ROUTE );
	}

	public function test_figures_of_the_last_7_days_against_the_previous_7(): void {
		$this->donation(
			array(
				'amount' => 100000,
				'fee'    => 2000,
				'at'     => '2027-03-14 10:00:00',
			)
		);
		$this->donation(
			array(
				'amount' => 50000,
				'donor'  => 2,
				'at'     => '2027-03-09 08:00:00',
			)
		);
		$this->donation(
			array(
				'amount' => 30000,
				'at'     => '2027-03-05 10:00:00',
			)
		);
		$this->donation(
			array(
				'status' => DonationStatus::Failed,
				'at'     => '2027-03-13 10:00:00',
			)
		);
		$this->donation(
			array(
				'status' => DonationStatus::Failed,
				'at'     => '2027-02-01 10:00:00',
			)
		);
		$this->donation(
			array(
				'status' => DonationStatus::Pending,
				'at'     => '2027-03-15 10:50:00',
			)
		);
		$this->donation(
			array(
				'status' => DonationStatus::AwaitingTransfer,
				'at'     => '2027-01-15 10:00:00',
			)
		);
		$this->donation(
			array(
				'amount' => 990000,
				'mode'   => Mode::Test,
				'at'     => '2027-03-14 10:00:00',
			)
		);

		$data = $this->get( $this->controller(), array( 'period' => '7d' ) );
		$this->assertSame(
			array(
				'choice' => '7d',
				'from'   => '2027-03-09',
				'to'     => '2027-03-15',
			),
			$data['period']
		);
		$this->assertFalse( $data['test'] );
		$tiles = $data['tiles'];
		$this->assertSame( '1 520 Kč', str_replace( "\u{00A0}", ' ', $tiles['total']['value'] ), 'Fee covered by the donor counts; test donations do not.' );
		$this->assertSame( 406.7, $tiles['total']['change'] );
		$this->assertSame( 2, $tiles['count']['value'] );
		$this->assertSame( 2, $tiles['attention']['waiting'], 'Pending and awaiting transfer, any time.' );
		$this->assertSame( 1, $tiles['attention']['failed'], 'Failed in the period only.' );
		$this->assertStringContainsString( 'page=donate-cz-donations', $tiles['attention']['url'] );

		$this->assertSame( 'day', $data['series']['unit'] );
		$this->assertCount( 7, $data['series']['points'] );
		$this->assertSame( '9. 3.', $data['series']['points'][0]['label'] );
		$this->assertSame( '15. 3.', $data['series']['points'][6]['label'] );
		$this->assertSame( 102000, $data['series']['points'][5]['sum'] );
		$this->assertSame( 1, $data['series']['points'][5]['count'] );

		$this->assertFalse( $data['scope']['include_test'], 'Live site: test donations are left out by default.' );

		$test = $this->get( $this->controller( Mode::Test ), array( 'period' => '7d' ) );
		$this->assertTrue( $test['test'] );
		$this->assertSame(
			array(
				'include_test' => true,
				'test_count'   => 1,
			),
			$test['scope'],
			'Test mode includes test donations by default and says how many.'
		);
		$this->assertSame( '11 420 Kč', str_replace( "\u{00A0}", ' ', $test['tiles']['total']['value'] ), 'Live and test donations together, labelled.' );

		$live = $this->get(
			$this->controller( Mode::Test ),
			array(
				'period' => '7d',
				'test'   => '0',
			)
		);
		$this->assertSame( '1 520 Kč', str_replace( "\u{00A0}", ' ', $live['tiles']['total']['value'] ), 'The switch leaves test donations out.' );
		$this->assertFalse( $live['scope']['include_test'] );

		$with = $this->get(
			$this->controller(),
			array(
				'period' => '7d',
				'test'   => '1',
			)
		);
		$this->assertSame( '11 420 Kč', str_replace( "\u{00A0}", ' ', $with['tiles']['total']['value'] ), 'A live site can include them on request.' );
	}

	public function test_period_choices_and_invalid_input(): void {
		$controller = $this->controller();
		$year       = $this->get( $controller, array( 'period' => '12m' ) );
		$this->assertSame( '12m', $year['period']['choice'] );
		$this->assertSame( '2026-04-01', $year['period']['from'] );
		$this->assertSame( '2027-03-31', $year['period']['to'] );
		$this->assertSame( 'month', $year['series']['unit'] );
		$this->assertCount( 12, $year['series']['points'] );
		$this->assertSame( '4/2026', $year['series']['points'][0]['label'] );

		$custom = $this->get(
			$controller,
			array(
				'period' => 'custom',
				'from'   => '2027-02-01',
				'to'     => '2027-02-10',
			)
		);
		$this->assertSame( 'custom', $custom['period']['choice'] );
		$this->assertCount( 10, $custom['series']['points'] );

		foreach (
			array(
				array(
					'period' => 'custom',
					'from'   => '2027-02-10',
					'to'     => '2027-02-01',
				),
				array(
					'period' => 'custom',
					'from'   => 'yesterday',
					'to'     => '',
				),
				array( 'period' => 'all-time' ),
				array(),
			) as $params
		) {
			$data = $this->get( $controller, $params );
			$this->assertSame( '30d', $data['period']['choice'], (string) wp_json_encode( $params ) );
			$this->assertCount( 30, $data['series']['points'] );
		}
	}

	public function test_latest_donations_are_plain_values(): void {
		$rows = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$rows[] = array(
				'id'                 => (string) $i,
				'created_at'         => '2027-03-02 09:00:00',
				'status'             => 1 === $i ? 'paid' : 'bogus',
				'is_anonymous'       => 2 === $i ? '1' : '0',
				'first_name'         => '<img src=x onerror=alert(1)>',
				'last_name'          => 'N.',
				'amount'             => '100000',
				'fee_covered_amount' => '2500',
				'currency'           => 'CZK',
				'campaign_id'        => '1',
				'gateway'            => 'gopay',
				'gateway_method'     => 1 === $i ? 'card' : '',
			);
		}
		$latest = $this->get( $this->controller( Mode::Live, $rows ), array() )['latest'];
		$this->assertCount( DashboardController::LATEST, $latest );
		$this->assertSame( 1, $latest[0]['id'] );
		$this->assertSame( 'local 2027-03-02 09:00:00', $latest[0]['date'] );
		$this->assertSame( '<img src=x onerror=alert(1)> N.', $latest[0]['donor'], 'Raw text; the screen renders it as text.' );
		$this->assertSame( 'Anonymous donor', $latest[1]['donor'] );
		$this->assertSame( '1 025 Kč', str_replace( "\u{00A0}", ' ', $latest[0]['amount'] ) );
		$this->assertSame( 'paid', $latest[0]['status'] );
		$this->assertSame( DonationStatus::Paid->label(), $latest[0]['status_label'] );
		$this->assertSame( 'unknown', $latest[2]['status'] );
		$this->assertSame( 'Card, Apple Pay, Google Pay', $latest[0]['method'] );
		$this->assertSame( 'gopay', $latest[2]['method'] );
		$this->assertSame( 'Kampaň <i>1</i>', $latest[0]['campaign'] );
		$this->assertStringContainsString( 'page=donate-cz-donations', $latest[0]['url'] );
		$this->assertStringContainsString( 'donation=1', $latest[0]['url'] );
	}

	public function test_alerts_pass_through_and_links_follow_capabilities(): void {
		$alerts                 = array(
			array(
				'type' => 'warning',
				'text' => 'Test mode is on.',
				'url'  => '',
			),
		);
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$data                   = $this->get( $this->controller( Mode::Test, array(), $alerts ), array() );
		$this->assertSame( $alerts, $data['alerts'] );
		$this->assertSame( '', $data['links']['reports'] );
		$this->assertSame( '', $data['links']['settings'] );

		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS  => true,
			Capabilities::VIEW_REPORTS    => true,
			Capabilities::MANAGE_SETTINGS => true,
		);
		$data                   = $this->get( $this->controller(), array() );
		$this->assertStringContainsString( 'page=donate-cz-reports', $data['links']['reports'] );
		$this->assertStringContainsString( 'page=donate-cz-settings', $data['links']['settings'] );
	}
}
