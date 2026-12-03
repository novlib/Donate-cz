<?php
/**
 * Monthly donations in the administration.
 *
 * Threat model rows (spec 23.1): CSRF and privilege escalation on
 * cancellation, XSS in the list.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\SubscriptionsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class SubscriptionsAdminTest extends WpTestCase {

	private DonationFlow $f;
	private SubscriptionsPage $page;
	private MemoryTableWriter $audit;

	protected function setUp(): void {
		parent::setUp();
		$this->f     = new DonationFlow();
		$this->audit = new MemoryTableWriter();
		$service     = new SubscriptionService(
			$this->f->gateways,
			$this->f->processor,
			$this->f->store,
			new AuditLog( $this->audit, static fn(): int => 1, static fn(): string => 'ip' ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			static fn(): int => DonationFlow::NOW
		);
		$this->page  = new SubscriptionsPage( $this->f->store, $this->f->campaigns, $service );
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

	private function post( Subscription $sub, string $nonce_action ): void {
		$_POST['subscription'] = $sub->public_id;
		$_POST['confirm']      = '1';
		$_REQUEST['_wpnonce']  = 'valid-nonce:' . $nonce_action;
	}

	public function test_cancel_needs_the_nonce_of_this_subscription(): void {
		$sub = $this->subscription();
		$this->post( $sub, SubscriptionsPage::CANCEL_ACTION . '_00000000-0000-4000-8000-000000000000' );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		try {
			$this->page->handle_cancel();
			$this->fail( 'Accepted.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->only_subscription()->status );
	}

	public function test_cancel_needs_the_capability(): void {
		$sub = $this->subscription();
		$this->post( $sub, SubscriptionsPage::CANCEL_ACTION . '_' . $sub->public_id );
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$this->page->handle_cancel();
			$this->fail( 'Accepted.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->only_subscription()->status );
	}

	public function test_manager_cancels_with_audit(): void {
		$sub = $this->subscription();
		$this->post( $sub, SubscriptionsPage::CANCEL_ACTION . '_' . $sub->public_id );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		try {
			$this->page->handle_cancel();
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_notice=cancelled', $e->getMessage() );
		}
		$cancelled = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Cancelled, $cancelled->status );
		$this->assertSame( 'admin', $cancelled->cancel_reason );
		$this->assertSame( 'subscription.cancelled', $this->audit->rows['audit_log'][0]['action'] );
	}

	public function test_list_escapes_and_hides_cancel_without_capability(): void {
		$this->subscription();
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( 'Cancel monthly donation', $html );

		\DczWpState::$user_caps[ Capabilities::MANAGE_DONATIONS ] = true;
		ob_start();
		$this->page->render();
		$this->assertStringContainsString( 'Cancel monthly donation', (string) ob_get_clean() );
	}

	public function test_list_needs_the_view_capability(): void {
		$this->expectException( \DczWpDieException::class );
		$this->page->render();
	}
}
