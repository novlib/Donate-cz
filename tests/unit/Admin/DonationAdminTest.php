<?php
/**
 * Donations administration, refunds and gateway credentials.
 *
 * Threat model rows (spec 23.1): SQL injection (whitelisted filters and
 * sorting), CSRF and privilege escalation (refund, secrets), refund abuse
 * (audit log), secret leakage.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\DonationsPage;
use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Frontend\MockCheckout;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\RefundService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class DonationAdminTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryTableWriter $audit_rows;
	private RefundService $refunds;

	protected function setUp(): void {
		parent::setUp();
		$this->f          = new DonationFlow();
		$this->audit_rows = new MemoryTableWriter();
		$this->refunds    = new RefundService( $this->f->gateways, $this->f->processor, new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => '' ) );
	}

	private function paid_mock_donation(): \DonateCZ\Domain\Donation {
		$this->f->service->create( $this->f->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		( new MockCheckout( $this->f->mock, $this->f->store, $this->f->processor ) )->deliver( $this->f->store->only()->public_id, 'paid' );
		return $this->f->store->only();
	}

	public function test_filters_are_whitelisted(): void {
		$filters = DonationList::filters(
			array(
				'status'   => "paid' OR 1=1 --",
				'mode'     => 'prod',
				'campaign' => '7; DROP TABLE wp_users',
				'orderby'  => 'd.id; DELETE',
				'order'    => 'DESC; --',
				's'        => "x\0y",
				'paged'    => '-5',
			),
			Mode::Live
		);
		$this->assertSame( '', $filters['status'] );
		$this->assertSame( 'live', $filters['mode'], 'The site mode, never the request (OPEN-QUESTIONS 180).' );
		$this->assertSame( 'test', DonationList::filters( array( 'mode' => 'live' ), Mode::Test )['mode'] );
		$this->assertSame( 7, $filters['campaign'] );
		$this->assertSame( 'date', $filters['orderby'] );
		$this->assertSame( 'desc', $filters['order'] );
		$this->assertSame( 'xy', $filters['search'] );
		$this->assertSame( 1, $filters['page'] );
		$this->assertSame( 'd.created_at DESC, d.id DESC', DonationList::order_by( $filters ) );

		$this->assertSame(
			'd.amount ASC, d.id DESC',
			DonationList::order_by(
				DonationList::filters(
					array(
						'orderby' => 'amount',
						'order'   => 'asc',
					),
					Mode::Live
				)
			)
		);
		$this->assertSame( array( '1=1 AND d.mode = %s', array( 'live' ) ), DonationList::where( DonationList::filters( array( 'paged' => array( 'x' ) ), Mode::Live ), static fn( string $v ): string => $v ) );
	}

	public function test_where_uses_placeholders_only(): void {
		[ $sql, $values ] = DonationList::where(
			DonationList::filters(
				array(
					'status'   => 'paid',
					'mode'     => 'live',
					'campaign' => '3',
					's'        => "50%_' OR '1",
				),
				Mode::Live
			),
			static fn( string $v ): string => addcslashes( $v, '_%\\' )
		);
		$this->assertStringNotContainsString( 'OR \'1', $sql );
		$this->assertSame( count( $values ), substr_count( $sql, '%s' ) + substr_count( $sql, '%d' ) );
		$this->assertSame( array( 'paid', 'live', 3, "%50\\%\\_' OR '1%", "%50\\%\\_' OR '1%", "%50\\%\\_' OR '1%", "50%_' OR '1", "50%_' OR '1" ), $values );
	}

	public function test_refund_amount_parsing(): void {
		$this->assertSame( 25050, DonationsPage::parse_amount( '250,50' ) );
		$this->assertSame( 100000, DonationsPage::parse_amount( '1 000' ) );
		$this->assertNull( DonationsPage::parse_amount( '' ) );
		$this->assertNull( DonationsPage::parse_amount( '-5' ) );
		$this->assertNull( DonationsPage::parse_amount( 'abc' ) );
	}

	public function test_refund_through_the_gateway_is_recorded_and_audited(): void {
		$donation = $this->paid_mock_donation();
		$result   = $this->refunds->refund( $donation, 20000 );
		$this->assertTrue( $result->success );
		$this->assertSame( DonationStatus::PartiallyRefunded, $this->f->store->only()->status );
		$this->assertSame( 20000, $this->f->store->only()->refunded_amount );

		$result = $this->refunds->refund( $this->f->store->only(), null );
		$this->assertTrue( $result->success );
		$this->assertSame( 30000, $result->refunded_amount );
		$this->assertSame( DonationStatus::Refunded, $this->f->store->only()->status );

		$this->assertFalse( $this->refunds->refund( $this->f->store->only(), null )->success, 'Nothing left.' );
		$this->assertSame( array( 'donation.refunded', 'donation.refunded', 'donation.refund_failed' ), array_column( $this->audit_rows->rows['audit_log'], 'action' ) );
	}

	public function test_refund_preconditions(): void {
		$this->f->service->create( $this->f->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		$this->assertFalse( $this->refunds->refund( $this->f->store->only(), null )->success, 'Pending donations cannot be refunded.' );

		$donation         = $this->f->store->only();
		$donation->status = DonationStatus::Paid;
		$this->assertFalse( $this->refunds->refund( $donation, 50001 )->success );
		$this->assertFalse( $this->refunds->refund( $donation, -1 )->success );

		$donation->gateway = 'unknown';
		$this->assertFalse( $this->refunds->refund( $donation, null )->success );
	}

	public function test_refund_form_requires_nonce_and_capability(): void {
		$donation = $this->paid_mock_donation();
		$page     = new DonationsPage( new \DonateCZ\Admin\AdminShell( \DonateCZ\Domain\Mode::Test, sys_get_temp_dir() . '/' ), $this->f->store, $this->f->campaigns, $this->refunds );
		$_POST    = array(
			'donation' => (string) $donation->id,
			'confirm'  => '1',
		);
		$_REQUEST = array();
		try {
			$page->handle_refund();
			$this->fail( 'Missing nonce must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_REQUEST['_wpnonce']   = 'valid-nonce:' . DonationsPage::REFUND_ACTION . '_' . $donation->public_id;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$page->handle_refund();
			$this->fail( 'Missing capability must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( DonationStatus::Paid, $this->f->store->only()->status );
	}

	public function test_gateway_secrets_are_saved_only_for_known_fields(): void {
		$this->f->with_stripe();
		$audit = new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => '' );
		$page  = new GatewaysPage( $this->f->settings, fn(): GatewayRegistry => $this->f->gateways, $audit );

		$changed = $page->save(
			array(
				'stripe_live_secret_key'     => 'sk_' . 'live_newvalue123',
				'stripe_test_secret_key'     => '',
				'mock_webhook_secret'        => 'attacker',
				'dcz_other'                  => 'x',
				'stripe_live_webhook_secret' => "whsec_a\nb",
			),
			array()
		);
		$this->assertSame( array( 'stripe_live_secret_key' ), $changed );
		$this->assertSame( 'sk_' . 'live_newvalue123', $this->f->settings->get_secret( 'stripe_live_secret_key' ) );
		$this->assertSame( DonationFlow::STRIPE_KEY, $this->f->settings->get_secret( 'stripe_test_secret_key' ), 'Empty field keeps the stored key.' );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_live_webhook_secret' ), 'Values with line breaks are refused.' );

		$this->assertSame( array( 'stripe_live_secret_key' ), $page->save( array(), array( 'stripe_live_secret_key', 'mock_webhook_secret' ) ) );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_live_secret_key' ) );
	}

	public function test_constants_cannot_be_overwritten_from_the_form(): void {
		$settings = new Settings( $this->f->options, new \DonateCZ\Core\Crypto( 'test-key', array() ), static fn( string $name ): ?string => 'DCZ_STRIPE_LIVE_SECRET_KEY' === $name ? 'sk_' . 'live_fromconfig' : null );
		$this->f->with_stripe();
		$page = new GatewaysPage( $settings, fn(): GatewayRegistry => $this->f->gateways, new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => '' ) );
		$this->assertSame( array(), $page->save( array( 'stripe_live_secret_key' => 'sk_' . 'live_other123' ), array( 'stripe_live_secret_key' ) ) );
		$this->assertSame( 'sk_' . 'live_fromconfig', $settings->get_secret( 'stripe_live_secret_key' ) );
	}

	public function test_gateway_save_requires_nonce_and_capability(): void {
		$page  = new GatewaysPage( $this->f->settings, fn(): GatewayRegistry => $this->f->gateways, new AuditLog( $this->audit_rows, static fn(): int => 3, static fn(): string => '' ) );
		$_POST = array( 'dcz_secrets' => array( 'stripe_test_secret_key' => 'sk_' . 'test_evil12345' ) );
		try {
			$page->handle_save();
			$this->fail( 'Missing nonce must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . GatewaysPage::ACTION;
		try {
			$page->handle_save();
			$this->fail( 'Missing capability must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
	}
}
