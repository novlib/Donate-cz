<?php
/**
 * "Create pages" button (OPEN-QUESTIONS 127).
 *
 * Threat model rows (spec 23.1): CSRF and privilege checks on admin
 * actions (nonce, MANAGE_SETTINGS and publish_pages).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\PageSetup;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class PageSetupTest extends WpTestCase {

	private Settings $settings;
	private PageSetup $setup;

	protected function setUp(): void {
		parent::setUp();
		$this->settings         = ( new DonationFlow() )->settings;
		$this->setup            = new PageSetup( $this->settings );
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_SETTINGS => true,
			'publish_pages'               => true,
		);
	}

	private function notice(): string {
		ob_start();
		$this->setup->notice();
		return (string) ob_get_clean();
	}

	public function test_nothing_is_created_without_the_button(): void {
		$this->assertSame( array( 'thank_you_page', 'portal_page' ), $this->setup->missing() );
		$this->assertSame( array(), \DczWpState::$posts );
		$html = $this->notice();
		$this->assertStringContainsString( 'value="' . PageSetup::ACTION . '"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->assertSame( '', $this->notice(), 'Only for users who may publish pages.' );
	}

	public function test_button_creates_only_missing_pages_and_selects_them(): void {
		\DczWpState::add_post( 50, 'page', 'publish', 'Díky', '[donate_thankyou]' );
		$this->settings->update( array( 'thank_you_page' => 50 ) );

		$_REQUEST['_wpnonce'] = \DczWpState::$valid_nonce . ':' . PageSetup::ACTION;
		try {
			$this->setup->handle_create();
			$this->fail( 'Redirect expected.' );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_pages=created', $e->getMessage() );
		}
		$this->assertSame( 50, (int) $this->settings->get( 'thank_you_page' ) );
		$portal = get_post( (int) $this->settings->get( 'portal_page' ) );
		$this->assertNotNull( $portal );
		$this->assertSame( 'page', $portal->post_type );
		$this->assertSame( 'publish', $portal->post_status );
		$this->assertStringContainsString( '[donate_portal]', $portal->post_content );
		$this->assertCount( 2, \DczWpState::$posts );
		$this->assertSame( array(), $this->setup->missing() );
		$this->assertStringNotContainsString( PageSetup::ACTION, $this->notice() );

		// A trashed page counts as missing again.
		\DczWpState::add_post( 50, 'page', 'trash', 'Díky', '' );
		$this->assertSame( array( 'thank_you_page' ), $this->setup->missing() );
	}

	public function test_button_needs_a_nonce_and_the_capabilities(): void {
		$_REQUEST['_wpnonce'] = 'forged';
		try {
			$this->setup->handle_create();
			$this->fail( 'Nonce expected.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_REQUEST['_wpnonce']   = \DczWpState::$valid_nonce . ':' . PageSetup::ACTION;
		\DczWpState::$user_caps = array( 'publish_pages' => true );
		try {
			$this->setup->handle_create();
			$this->fail( 'Capability expected.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( array(), \DczWpState::$posts );
	}

	public function test_notice_can_be_hidden(): void {
		$_REQUEST['_wpnonce'] = \DczWpState::$valid_nonce . ':' . PageSetup::DISMISS;
		try {
			$this->setup->handle_dismiss();
		} catch ( \DczRedirectException $e ) {
			unset( $e );
		}
		$this->assertSame( '', $this->notice() );
		$this->assertSame( array(), \DczWpState::$posts );
	}
}
