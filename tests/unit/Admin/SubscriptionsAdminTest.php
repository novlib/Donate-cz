<?php
/**
 * Monthly donations in the administration (list and cancellation over REST).
 *
 * Threat model rows (spec 23.1): CSRF and privilege escalation on
 * cancellation (REST nonce and dcz_manage_donations: EndpointSweepTest;
 * explicit confirmation here), XSS in the list (plain text values, rendered
 * as text by the app: tests/js).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\AdminShell;
use DonateCZ\Admin\SubscriptionsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\CancellationQueue;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Rest\Admin\ListsController;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class SubscriptionsAdminTest extends WpTestCase {

	private DonationFlow $f;
	private SubscriptionsPage $page;
	private ListsController $api;
	private MemoryTableWriter $audit;
	private CancellationQueue $queue;

	protected function setUp(): void {
		parent::setUp();
		$this->f         = new DonationFlow();
		$this->audit     = new MemoryTableWriter();
		$service         = new SubscriptionService(
			$this->f->gateways,
			$this->f->processor,
			$this->f->store,
			new AuditLog( $this->audit, static fn(): int => 1, static fn(): string => 'ip' ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			static fn(): int => DonationFlow::NOW,
			$this->queue = new CancellationQueue( new ArrayOptionStore() )
		);
		$this->page = new SubscriptionsPage( $service, new AdminShell( Mode::Test, sys_get_temp_dir() . '/' ) );
		$this->api  = new ListsController(
			static fn(): array => array(
				'rows'  => array(),
				'total' => 0,
			),
			static fn(): array => array(
				'rows'  => array(),
				'total' => 0,
			),
			$this->f->store,
			$service,
			fn( int $id ): string => (string) $this->f->campaigns->find( $id )?->title,
			static fn( string $utc ): string => $utc,
			static fn(): int => 0
		);
	}

	private function subscription(): Subscription {
		$out = $this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status );
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		$campaign->title = '<img src=x onerror=alert(1)>';
		$sub             = $this->f->store->only_subscription();
		$sub->status     = SubscriptionStatus::Active;
		$this->f->store->update_subscription( $sub );
		return $sub;
	}

	private function cancel( string $id, mixed $confirm ): \WP_REST_Response|\WP_Error {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/admin/subscriptions/' . $id . '/cancel' );
		$request->set_param( 'id', $id );
		$request->set_param( 'confirm', $confirm );
		return $this->api->cancel( $request );
	}

	/**
	 * Rows of the list.
	 *
	 * @param array<string, string> $params Query.
	 * @return list<array<string, mixed>>
	 */
	private function rows( array $params = array() ): array {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/admin/subscriptions' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$data = $this->api->subscriptions( $request )->get_data();
		$this->assertIsArray( $data );
		$this->assertIsArray( $data['rows'] );
		return $data['rows'];
	}

	public function test_cancel_needs_an_explicit_confirmation(): void {
		$sub                    = $this->subscription();
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		foreach ( array( null, '1', 1, 'true', false ) as $confirm ) {
			$result = $this->cancel( $sub->public_id, $confirm );
			$this->assertInstanceOf( \WP_Error::class, $result, var_export( $confirm, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Assertion message.
			$this->assertSame( 400, $result->get_error_data()['status'] ?? null );
		}
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->only_subscription()->status );
	}

	public function test_cancel_of_an_unknown_or_ended_subscription_is_refused(): void {
		$sub                    = $this->subscription();
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$missing                = $this->cancel( '00000000-0000-4000-8000-000000000000', true );
		$this->assertInstanceOf( \WP_Error::class, $missing );
		$this->assertSame( 404, $missing->get_error_data()['status'] ?? null );

		$sub->status = SubscriptionStatus::Cancelled;
		$this->f->store->update_subscription( $sub );
		$ended = $this->cancel( $sub->public_id, true );
		$this->assertInstanceOf( \WP_Error::class, $ended );
		$this->assertSame( 409, $ended->get_error_data()['status'] ?? null );
	}

	public function test_manager_cancels_with_audit(): void {
		$sub                    = $this->subscription();
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		$result                 = $this->cancel( $sub->public_id, true );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( true, $result->get_data()['ok'] ?? null );
		$this->assertSame( 'no-store, max-age=0', $result->get_headers()['Cache-Control'] ?? '' );
		$cancelled = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Cancelled, $cancelled->status );
		$this->assertSame( 'admin', $cancelled->cancel_reason );
		$this->assertSame( 'subscription.cancelled', $this->audit->rows['audit_log'][0]['action'] );
	}

	public function test_list_returns_plain_text_and_offers_cancel_only_to_managers(): void {
		$this->subscription();
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$rows                   = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '<img src=x onerror=alert(1)>', $rows[0]['campaign'], 'Raw text; the app renders it as text.' );
		$this->assertFalse( $rows[0]['can_cancel'] );
		$this->assertSame( 'active', $rows[0]['status'] );

		\DczWpState::$user_caps[ Capabilities::MANAGE_DONATIONS ] = true;
		$this->assertTrue( $this->rows()[0]['can_cancel'] );

		$this->assertSame( array(), $this->rows( array( 'status' => 'cancelled' ) ) );
		$this->assertCount( 1, $this->rows( array( 'status' => "active' OR 1=1" ) ), 'Unknown status means all.' );
	}

	public function test_subscription_that_needs_action_is_marked_and_announced(): void {
		$sub                    = $this->subscription();
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_DONATIONS => true,
		);
		ob_start();
		$this->page->attention_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Nothing to report.' );
		$this->assertFalse( $this->rows()[0]['attention'] );

		$this->queue->add( $sub->public_id, SubscriptionService::REASON_REPLACED, 0 );
		foreach ( CancellationQueue::DELAYS as $ignored ) {
			$this->queue->failed( $sub->public_id, 0 );
		}
		$this->assertTrue( $this->rows()[0]['attention'] );
		ob_start();
		$this->page->attention_notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( '1 monthly donation requires action.', $notice );
		$this->assertStringContainsString( 'page=' . SubscriptionsPage::SLUG, $notice );

		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		ob_start();
		$this->page->attention_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Only for those who can act.' );
	}

	public function test_page_is_the_app_and_needs_the_view_capability(): void {
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		ob_start();
		$this->page->render();
		$this->assertStringContainsString( '<div id="dcz-admin-app" data-screen="subscriptions">', (string) ob_get_clean() );

		\DczWpState::$user_caps = array();
		$this->expectException( \DczWpDieException::class );
		$this->page->render();
	}
}
