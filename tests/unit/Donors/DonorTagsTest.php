<?php
/**
 * Donor tags (M12, point 8): bulk tagging, tag choices of the filter,
 * the REST route and the CSV export.
 *
 * Threat model rows (spec 23.1): privilege escalation (bulk tagging needs
 * dcz_manage_donors), CSRF (REST nonce through AdminAuth), XSS (tags are
 * plain text, sanitized and escaped), SQL injection (the tag filter is a
 * prepared LIKE with escaped wildcards).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Donors;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Donors\DonorService;
use DonateCZ\Repositories\DonorList;
use DonateCZ\Rest\Admin\ListsController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryDonorStore;
use DonateCZ\Tests\Support\MemoryReceiptStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class DonorTagsTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryDonorStore $donors;
	private DonorService $service;
	private MemoryTableWriter $audit_rows;

	protected function setUp(): void {
		parent::setUp();
		$this->f          = new DonationFlow( Mode::Live );
		$this->donors     = new MemoryDonorStore( $this->f->store, new MemoryReceiptStore( $this->f->store ) );
		$this->audit_rows = new MemoryTableWriter();
		$clock            = static fn(): int => 1_800_000_000;
		$this->service    = new DonorService( $this->donors, new AuditLog( $this->audit_rows, static fn(): int => 7, static fn(): string => 'ip', $clock ), $clock );
	}

	/**
	 * A donor with tags; returns its public ID.
	 *
	 * @param string $email  E-mail.
	 * @param string $tags   Tag column.
	 * @param string $status Status.
	 */
	private function donor( string $email, string $tags = '', string $status = 'active' ): string {
		$id                                      = $this->f->store->find_or_create_donor( array( 'email' => $email ), '2027-01-01 00:00:00' );
		$this->f->store->donors[ $id ]['tags']   = $tags;
		$this->f->store->donors[ $id ]['status'] = $status;
		return (string) $this->donors->find( $id )['public_id'];
	}

	private function tags( string $public_id ): string {
		return (string) $this->donors->find( (int) $this->donors->id_by_public_id( $public_id ) )['tags'];
	}

	private function api(): ListsController {
		return new ListsController(
			static fn(): array => array(
				'rows'  => array(),
				'total' => 0,
			),
			static fn(): array => array(
				'rows'  => array(),
				'total' => 0,
			),
			$this->f->store,
			$this->f->subscriptions(),
			static fn(): string => '',
			static fn( string $utc ): string => $utc,
			static fn(): int => 0,
			Mode::Live,
			$this->service
		);
	}

	public function test_bulk_add_and_remove_change_only_active_donors(): void {
		$a = $this->donor( 'a@example.org', ',VIP,' );
		$b = $this->donor( 'b@example.org' );
		$c = $this->donor( 'c@example.org', ',firma,', 'anonymized' );

		$this->assertSame( 2, $this->service->bulk_tags( array( $a, $b, $c, 'unknown', $a ), array( 'vip', 'newsletter' ), array() ) );
		$this->assertSame( ',VIP,newsletter,', $this->tags( $a ), 'Case-insensitive: no duplicate VIP.' );
		$this->assertSame( ',vip,newsletter,', $this->tags( $b ) );
		$this->assertSame( ',firma,', $this->tags( $c ), 'Anonymized donors stay untouched.' );

		$this->assertSame( 2, $this->service->bulk_tags( array( $a, $b ), array(), array( 'NEWSLETTER' ) ) );
		$this->assertSame( ',VIP,', $this->tags( $a ) );
		$this->assertSame( 0, $this->service->bulk_tags( array( $a ), array(), array( 'newsletter' ) ), 'Nothing to change.' );

		$audit = array_values( array_filter( $this->audit_rows->rows['audit_log'] ?? array(), static fn( array $r ): bool => 'donor.tags_bulk' === $r['action'] ) );
		$this->assertCount( 2, $audit );
		$this->assertStringNotContainsString( 'example.org', (string) $audit[0]['context'], 'No personal data in the audit log.' );
	}

	public function test_bulk_respects_the_tag_limit_and_the_donor_limit(): void {
		$full = $this->donor( 'full@example.org', DonorService::tags_to_column( array_map( static fn( int $i ): string => 't' . $i, range( 1, DonorService::MAX_TAGS ) ) ) );
		$this->assertSame( 0, $this->service->bulk_tags( array( $full ), array( 'extra' ), array() ) );
		$this->assertStringNotContainsString( 'extra', $this->tags( $full ) );

		$ids = array();
		for ( $i = 0; $i < DonorService::BULK_LIMIT + 5; $i++ ) {
			$ids[] = $this->donor( "d{$i}@example.org" );
		}
		$this->assertSame( DonorService::BULK_LIMIT, $this->service->bulk_tags( $ids, array( 'x' ), array() ) );
	}

	public function test_tag_counts_group_case_insensitively_and_sort(): void {
		$this->donor( 'a@example.org', ',VIP,firma,' );
		$this->donor( 'b@example.org', ',vip,' );
		$this->donor( 'c@example.org', ',Newsletter,' );
		$this->donor( 'd@example.org' );
		$this->assertSame(
			array(
				'firma'      => 1,
				'Newsletter' => 1,
				'VIP'        => 2,
			),
			$this->service->tag_counts()
		);
	}

	public function test_rest_route_needs_manage_donors_and_valid_input(): void {
		$this->api()->register_routes();
		$route = \DczWpState::$rest_routes[ 'donate-cz/v1' . ListsController::DONOR_TAGS ] ?? null;
		$this->assertNotNull( $route );
		$this->assertSame( 'POST', $route['methods'] );

		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1' . ListsController::DONOR_TAGS );
		$request->set_header( 'X-WP-Nonce', 'valid' );
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$this->assertFalse( (bool) call_user_func( $route['permission_callback'], $request ), 'Viewing is not enough.' );

		$a = $this->donor( 'a@example.org' );
		$request->set_param( 'ids', array( $a, '"><script>' ) );
		$request->set_param( 'add', '<b>VIP</b>, newsletter' );
		$response = $this->api()->donor_tags( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 1, $response->get_data()['changed'] );
		$this->assertSame( ',VIP,newsletter,', $this->tags( $a ), 'Tags are sanitized plain text.' );

		$empty = new \WP_REST_Request( 'POST', '/donate-cz/v1' . ListsController::DONOR_TAGS );
		$empty->set_param( 'ids', array( $a ) );
		$empty->set_param( 'add', ' , ' );
		$error = $this->api()->donor_tags( $empty );
		$this->assertInstanceOf( \WP_Error::class, $error );
	}

	public function test_donor_list_offers_tag_choices_and_bulk_only_to_managers(): void {
		$this->donor( 'a@example.org', ',VIP,' );
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/donors' );
		$request->set_param( 'tag', 'old' );

		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$data                   = $this->api()->donors( $request )->get_data();
		$this->assertSame(
			array(
				array(
					'value' => 'VIP',
					'label' => 'VIP (1)',
				),
				array(
					'value' => 'old',
					'label' => 'old (0)',
				),
			),
			$data['tags']
		);
		$this->assertFalse( $data['can_tag'] );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONORS => true );
		$this->assertTrue( $this->api()->donors( $request )->get_data()['can_tag'] );
	}

	public function test_tag_filter_is_an_exact_prepared_match_and_export_follows_it(): void {
		$filters = DonorList::filters( array( 'tag' => '50%_off' ), Mode::Live );
		$this->assertSame( '50%_off', $filters['tag'] );
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Repositories/DonorList.php' );
		$this->assertStringContainsString( "'%,' . \$like( \$filters['tag'] ) . ',%'", $source );
		$export = ListsController::export( 'donors', $filters );
		$this->assertNull( $export, 'Only users with dcz_export get the form.' );
		\DczWpState::$user_caps = array( Capabilities::EXPORT => true );
		$this->assertSame( '50%_off', ListsController::export( 'donors', $filters )['fields']['tag'] ?? null );
		$csv = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/CsvExport.php' );
		$this->assertStringContainsString( "DonorService::column_to_tags( (string) \$r['tags'] )", $csv, 'The CSV has the tags.' );
	}
}
