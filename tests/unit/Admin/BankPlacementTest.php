<?php
/**
 * "Fio – Bank transfer" lives in Settings → Payments (OPEN-QUESTIONS 181).
 *
 * Threat model row (spec 23.1): privilege escalation. The page keeps its
 * own capability (dcz_manage_donations) and links are shown only to users
 * who may open them.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\Admin;
use DonateCZ\Admin\AdminShell;
use DonateCZ\Admin\BankPage;
use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\WpTestCase;

final class BankPlacementTest extends WpTestCase {

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	private static function views( string $current ): string {
		ob_start();
		GatewaysPage::render_views( $current );
		return (string) ob_get_clean();
	}

	private static function header(): string {
		ob_start();
		( new AdminShell( Mode::Live, sys_get_temp_dir() . '/' ) )->render_header();
		return (string) ob_get_clean();
	}

	public function test_not_in_the_side_menu_nor_the_top_tabs(): void {
		$items = array(
			array( 'Dashboard', Capabilities::VIEW_DONATIONS, Admin::MENU_SLUG ),
			array( 'Bank transfers', Capabilities::MANAGE_DONATIONS, BankPage::SLUG ),
			array( 'Settings', Capabilities::MANAGE_SETTINGS, Admin::SETTINGS_SLUG ),
		);
		$slugs = array_column( Admin::without_hidden( $items ), 2 );
		$this->assertSame( array( Admin::MENU_SLUG, Admin::SETTINGS_SLUG ), $slugs );
		$this->assertArrayNotHasKey( 'bank', AdminShell::tabs() );
		$this->assertContains( BankPage::SLUG, AdminShell::tabs()['settings']['pages'] );
		$this->assertSame( 'admin.php?page=donate-cz-bank', substr( BankPage::url(), -strlen( 'admin.php?page=donate-cz-bank' ) ), 'The old address still opens the page.' );
	}

	public function test_hidden_pages_leave_the_menu_only_after_the_access_check(): void {
		$admin = ( new \ReflectionClass( Admin::class ) )->newInstanceWithoutConstructor();
		$items = array(
			array( 'Campaigns', 'edit_posts', 'edit.php?post_type=dcz_campaign' ),
			array( 'Dashboard', Capabilities::VIEW_DONATIONS, Admin::MENU_SLUG ),
			array( 'Fio', Capabilities::MANAGE_DONATIONS, BankPage::SLUG ),
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The menu global of the test.
		$GLOBALS['submenu'] = array( Admin::MENU_SLUG => $items );

		// admin_menu runs before wp-admin/menu.php checks access: the item must stay.
		$admin->dashboard_first();
		$this->assertSame( array( Admin::MENU_SLUG, 'edit.php?post_type=dcz_campaign', BankPage::SLUG ), array_column( $GLOBALS['submenu'][ Admin::MENU_SLUG ], 2 ) );

		$admin->hide_pages();
		$this->assertSame( array( Admin::MENU_SLUG, 'edit.php?post_type=dcz_campaign' ), array_column( $GLOBALS['submenu'][ Admin::MENU_SLUG ], 2 ) );
		unset( $GLOBALS['submenu'] );
	}

	public function test_administrator_sees_it_under_settings_payments(): void {
		$_GET['page']           = BankPage::SLUG;
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::MANAGE_SETTINGS  => true,
		);
		$header                 = self::header();
		$this->assertMatchesRegularExpression( '#href="[^"]*page=donate-cz-settings"[^>]*aria-current="page">Settings<#', $header );
		$this->assertMatchesRegularExpression( '#href="[^"]*page=donate-cz-gateways"[^>]*aria-current="page">Payments<#', $header, 'Payments is the current sub-tab.' );
		$this->assertStringNotContainsString( 'Bank transfers', $header );

		$views = self::views( BankPage::SLUG );
		$this->assertStringContainsString( '>Gateways and payment methods</a>', $views );
		$this->assertMatchesRegularExpression( '#page=donate-cz-bank"[^>]*aria-current="page">Fio – Bank transfer<#u', $views );
		$this->assertMatchesRegularExpression( '#page=donate-cz-gateways"[^>]*aria-current="page">#', self::views( GatewaysPage::SLUG ) );
	}

	public function test_donation_manager_keeps_access_without_settings_links(): void {
		$_GET['page']           = BankPage::SLUG;
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_DONATIONS => true,
		);
		$header                 = self::header();
		$this->assertStringNotContainsString( 'dcz-subtabs', $header, 'No Settings sub-tabs the manager cannot open.' );
		$this->assertStringNotContainsString( 'page=donate-cz-settings', $header );
		$this->assertSame( '', self::views( BankPage::SLUG ), 'One view only: no navigation.' );
	}
}
