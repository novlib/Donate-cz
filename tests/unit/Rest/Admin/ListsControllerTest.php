<?php
/**
 * REST lists of donations and donors.
 *
 * Threat model rows (spec 23.1): SQL injection (filters whitelisted before
 * the query), information disclosure (the CSV export nonce only for users
 * with dcz_export, responses not cached), XSS (plain text values).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Rest\Admin;

use DonateCZ\Admin\CsvExport;
use DonateCZ\Core\Capabilities;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Rest\Admin\ListsController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class ListsControllerTest extends WpTestCase {

	/** @var list<array<string, mixed>> */
	private array $donation_filters = array();
	/** @var list<array<string, mixed>> */
	private array $donor_filters = array();

	private function api(): ListsController {
		$f = new DonationFlow();
		return new ListsController(
			function ( array $filters ): array {
				$this->donation_filters[] = $filters;
				return array(
					'rows'  => array(
						array(
							'id'                 => '12',
							'created_at'         => '2027-03-02 08:00:00',
							'mode'               => 'test',
							'first_name'         => '<b>Eva</b>',
							'last_name'          => 'Nová',
							'email'              => 'eva@example.org',
							'amount'             => '50000',
							'fee_covered_amount' => '1500',
							'refunded_amount'    => '10000',
							'currency'           => 'CZK',
							'campaign_id'        => '7',
							'status'             => 'partially_refunded',
							'gateway_method'     => 'card',
							'gateway'            => 'stripe',
						),
						array(
							'id'                 => '13',
							'created_at'         => '2027-03-02 09:00:00',
							'mode'               => 'live',
							'first_name'         => null,
							'last_name'          => null,
							'email'              => null,
							'amount'             => '20000',
							'fee_covered_amount' => '0',
							'refunded_amount'    => '0',
							'currency'           => 'CZK',
							'campaign_id'        => '0',
							'status'             => 'legacy',
							'gateway_method'     => '',
							'gateway'            => 'transfer',
						),
					),
					'total' => 41,
				);
			},
			function ( array $filters ): array {
				$this->donor_filters[] = $filters;
				return array(
					'rows'  => array(
						array(
							'public_id'  => '11111111-1111-4111-8111-111111111111',
							'first_name' => '',
							'last_name'  => '',
							'company'    => 'Spolek <i>X</i>',
							'email'      => 'spolek@example.org',
							'donations'  => '3',
							'total'      => '150000',
							'last_paid'  => '2027-01-05 10:00:00',
							'tags'       => ',vip,firma,',
							'status'     => 'restricted',
						),
					),
					'total' => 1,
				);
			},
			$f->store,
			$f->subscriptions(),
			static fn( int $id ): string => 7 === $id ? 'Kampaň' : '',
			static fn( string $utc, bool $time ): string => $time ? 'T ' . $utc : 'D ' . $utc,
			static fn(): int => 2
		);
	}

	/**
	 * Response data of a GET route.
	 *
	 * @param string               $method Controller method.
	 * @param array<string, mixed> $params Query.
	 * @return array<string, mixed>
	 */
	private function get( string $method, array $params = array() ): array {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/' . $method );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = $this->api()->{$method}( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 'no-store, max-age=0', $response->get_headers()['Cache-Control'] ?? '' );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	public function test_donations_are_plain_values_with_whitelisted_filters(): void {
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$data                   = $this->get(
			'donations',
			array(
				's'       => "eva\x00",
				'status'  => 'paid',
				'mode'    => 'everything',
				'orderby' => 'd.id; DROP TABLE x',
				'order'   => 'ASC',
				'paged'   => '2',
			)
		);
		$this->assertSame(
			array(
				'status'   => 'paid',
				'mode'     => 'live',
				'campaign' => 0,
				'search'   => 'eva',
				'orderby'  => 'date',
				'order'    => 'asc',
				'page'     => 2,
			),
			$this->donation_filters[0]
		);
		$this->assertSame( $this->donation_filters[0], $data['filters'] );
		$this->assertSame( 41, $data['total'] );
		$this->assertSame( 20, $data['per_page'] );
		$this->assertNull( $data['export'], 'No export nonce without dcz_export.' );

		$this->assertIsArray( $data['rows'] );
		[ $first, $second ] = $data['rows'];
		$this->assertSame( 12, $first['id'] );
		$this->assertStringContainsString( 'page=donate-cz-donations', $first['url'] );
		$this->assertStringContainsString( 'donation=12', $first['url'] );
		$this->assertSame( 'T 2027-03-02 08:00:00', $first['date'] );
		$this->assertTrue( $first['test'] );
		$this->assertSame( '<b>Eva</b> Nová', $first['donor'], 'Raw text; the app renders it as text.' );
		$this->assertSame( 'eva@example.org', $first['email'] );
		$this->assertMatchesRegularExpression( '/^515\D+Kč$/u', $first['amount'], 'Amount with the covered fee.' );
		$this->assertMatchesRegularExpression( '/^100\D+Kč$/u', $first['refunded'] );
		$this->assertSame( 'Kampaň', $first['campaign'] );
		$this->assertSame( 'partially_refunded', $first['status'] );
		$this->assertStringEndsWith( '(stripe)', $first['method'] );

		$this->assertFalse( $second['test'] );
		$this->assertSame( '', $second['donor'] );
		$this->assertSame( '', $second['refunded'] );
		$this->assertSame( '', $second['campaign'] );
		$this->assertSame( 'unknown', $second['status'] );
		$this->assertSame( 'legacy', $second['status_label'] );
		$this->assertSame( '(transfer)', $second['method'] );

		$this->assertIsArray( $data['statuses'] );
		$this->assertContains( 'paid', array_column( $data['statuses'], 'value' ) );
	}

	public function test_export_fields_only_with_the_export_capability(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS => true,
			Capabilities::EXPORT         => true,
		);
		$data                   = $this->get(
			'donations',
			array(
				's'      => 'eva',
				'status' => 'paid',
			)
		);
		$this->assertIsArray( $data['export'] );
		$this->assertStringEndsWith( 'admin-post.php', $data['export']['url'] );
		$fields = $data['export']['fields'];
		$this->assertSame( CsvExport::ACTION, $fields['action'] );
		$this->assertSame( 'donations', $fields['type'] );
		$this->assertSame( 'valid-nonce:' . CsvExport::ACTION, $fields['_wpnonce'] );
		$this->assertSame( 'eva', $fields['s'], 'The same field name as the PHP form.' );
		$this->assertSame( 'paid', $fields['status'] );
		$this->assertArrayNotHasKey( 'page', $fields );
		$this->assertArrayNotHasKey( 'search', $fields );
	}

	public function test_donors_with_due_count_and_export(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS => true,
			Capabilities::EXPORT         => true,
		);
		$data                   = $this->get(
			'donors',
			array(
				'status'  => 'restricted',
				'tag'     => 'vip,',
				'due'     => '1',
				'orderby' => 'p.email',
			)
		);
		$this->assertSame( 'restricted', $this->donor_filters[0]['status'] );
		$this->assertSame( 'vip', $this->donor_filters[0]['tag'] );
		$this->assertTrue( $this->donor_filters[0]['due'] );
		$this->assertSame( 'created', $this->donor_filters[0]['orderby'] );
		$this->assertSame( 2, $data['due'] );

		$this->assertIsArray( $data['rows'] );
		$row = $data['rows'][0];
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $row['id'] );
		$this->assertStringContainsString( 'donor=11111111-1111-4111-8111-111111111111', $row['url'] );
		$this->assertSame( 'Spolek <i>X</i>', $row['name'], 'Company when there is no name.' );
		$this->assertSame( 3, $row['donations'] );
		$this->assertMatchesRegularExpression( '/^1\D500\D+Kč$/u', $row['total'] );
		$this->assertSame( 'T 2027-01-05 10:00:00', $row['last'] );
		$this->assertSame( array( 'vip', 'firma' ), $row['tags'] );
		$this->assertSame( 'restricted', $row['status'] );

		$this->assertIsArray( $data['export'] );
		$this->assertSame( 'donors', $data['export']['fields']['type'] );
		$this->assertArrayNotHasKey( 'due', $data['export']['fields'], 'The export never had the due filter.' );
	}
}
