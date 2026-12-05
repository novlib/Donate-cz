<?php
/**
 * Header with tabs and loading of the admin app.
 *
 * Threat model rows (spec 23.1): privilege escalation (tabs only for screens
 * the user may open; WordPress still checks the capability of each page),
 * XSS (escaped output, only a hex color in the inline CSS).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\AdminShell;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\WpTestCase;

final class AdminShellTest extends WpTestCase {

	private string $root = '';

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/dcz-shell-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( $this->root . 'assets/app', 0777, true );
	}

	protected function tearDown(): void {
		foreach ( array( 'admin.js', 'admin.asset.php' ) as $file ) {
			if ( is_file( $this->root . 'assets/app/' . $file ) ) {
				unlink( $this->root . 'assets/app/' . $file );
			}
		}
		rmdir( $this->root . 'assets/app' );
		rmdir( $this->root . 'assets' );
		rmdir( $this->root );
		$_GET = array();
		unset( $GLOBALS['pagenow'] );
		parent::tearDown();
	}

	private function build(): void {
		file_put_contents( $this->root . 'assets/app/admin.js', '/* app */' );
		file_put_contents( $this->root . 'assets/app/admin.asset.php', "<?php\nreturn array( 'dependencies' => array( 'react', 'wp-i18n' ), 'version' => 'abc' );\n" );
	}

	private static function inline_css(): string {
		return implode( '', \DczWpState::$inline_styles[ AdminShell::STYLE ] ?? array() );
	}

	private function header( Mode $mode = Mode::Live ): string {
		ob_start();
		( new AdminShell( $mode, $this->root ) )->render_header();
		return (string) ob_get_clean();
	}

	public function test_tabs_follow_capabilities_and_mark_the_current_screen(): void {
		$_GET['page']           = 'donate-cz';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header();
		foreach ( array( 'Dashboard', 'Donations', 'Donors', 'Receipts' ) as $label ) {
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
		foreach ( array( 'Campaigns', 'Bank transfers', 'Reports', 'Settings', 'Tools' ) as $label ) {
			$this->assertStringNotContainsString( '>' . $label . '</a>', $html, $label . ' needs another capability.' );
		}
		$this->assertStringContainsString( 'page=donate-cz" aria-current="page">Dashboard', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-current' ) );
		$this->assertStringContainsString( '<nav class="dcz-tabs" aria-label="Donate CZ sections">', $html );
		$this->assertStringNotContainsString( 'Test mode', $html );

		$this->assertStringContainsString( 'Test mode', $this->header( Mode::Test ) );
	}

	public function test_donations_tab_has_sub_tabs(): void {
		$_GET['page']           = 'donate-cz-subscriptions';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header();
		$this->assertStringContainsString( 'page=donate-cz-donations" aria-current="page">Donations', $html );
		$this->assertStringContainsString( 'class="dcz-subtabs"', $html );
		$this->assertStringContainsString( 'page=donate-cz-subscriptions" aria-current="page">Monthly donations', $html );
		$this->assertStringContainsString( '>One-time donations and payments</a>', $html );
	}

	public function test_settings_screens_share_the_settings_tab(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS  => true,
			Capabilities::MANAGE_SETTINGS => true,
		);
		foreach ( array( 'donate-cz-settings', 'donate-cz-gateways', 'donate-cz-emails', 'donate-cz-appearance', 'donate-cz-protection' ) as $page ) {
			$_GET['page'] = $page;
			$this->assertSame( 'settings', AdminShell::active_tab( AdminShell::current_page() ), $page );
		}
	}

	public function test_campaign_list_and_other_screens(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS => true,
			'edit_dcz_campaigns'         => true,
		);
		$GLOBALS['pagenow']     = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the campaign list screen.
		$_GET                   = array( 'post_type' => 'dcz_campaign' );
		$this->assertStringContainsString( 'post_type=dcz_campaign" aria-current="page">Campaigns', $this->header() );

		foreach ( array( array( 'page' => 'other-plugin' ), array( 'post_type' => 'post' ), array(), array( 'page' => array( 'donate-cz' ) ) ) as $get ) {
			$_GET = $get;
			$this->assertSame( '', $this->header(), (string) wp_json_encode( $get ) );
		}
	}

	public function test_assets_only_on_plugin_screens_and_the_app_only_when_built(): void {
		$shell = new AdminShell( Mode::Live, $this->root );

		$_GET = array( 'page' => 'other-plugin' );
		$shell->enqueue( 'toplevel_page_other' );
		$this->assertSame( array(), \DczWpState::$enqueued );

		$_GET = array( 'page' => 'donate-cz-donations' );
		$shell->enqueue( 'donate-cz_page_donate-cz-donations' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE ), \DczWpState::$enqueued );
		$this->assertSame( '.dcz-ui{--dcz-accent:#2271b1}', self::inline_css() );

		\DczWpState::$enqueued      = array();
		\DczWpState::$inline_styles = array();
		$_GET                       = array( 'page' => 'donate-cz' );
		$shell->enqueue( 'toplevel_page_donate-cz' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE ), \DczWpState::$enqueued, 'Not built: no script.' );

		$this->build();
		\DczWpState::$enqueued                    = array();
		\DczWpState::$inline_styles               = array();
		\DczWpState::$user_options['admin_color'] = 'ectoplasm';
		$shell->enqueue( 'toplevel_page_donate-cz' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE, 'script:' . AdminShell::SCRIPT ), \DczWpState::$enqueued );
		$this->assertMatchesRegularExpression( '/^\.dcz-ui\{--dcz-accent:#[0-9a-f]{6}\}$/', self::inline_css() );
		$this->assertStringNotContainsString( '#a3b745', self::inline_css() );
	}

	public function test_app_root_and_missing_build_message(): void {
		$shell = new AdminShell( Mode::Live, $this->root );
		ob_start();
		$shell->render_app( 'dashboard', 'Dashboard <script>' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="dcz-admin-app" data-screen="dashboard">', $html );
		$this->assertStringContainsString( '<h1 class="screen-reader-text">Dashboard &lt;script&gt;</h1>', $html );
		$this->assertStringContainsString( 'npm run build:admin', $html );

		$this->build();
		ob_start();
		$shell->render_app( 'dashboard', 'Dashboard' );
		$this->assertStringNotContainsString( 'npm run build:admin', (string) ob_get_clean() );
	}
}
